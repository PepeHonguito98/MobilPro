<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\Auditoria;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\P01Complemento;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Importador del catálogo de herramientas (hoja HERRAMIENTAS del Excel de módulos).
 *
 * Los archivos de origen (storage/app/importaciones/herramientas) NUNCA se modifican: se leen
 * y las correcciones del usuario viven en un borrador aparte, uno por base de datos
 * (_borrador/<base>.json). Así la demo y la real no se mezclan y se puede probar sin riesgo.
 *
 * Reglas:
 * - Vista previa y confirmación manual: nada se guarda en la base hasta confirmar().
 * - Solo CREA artículos nuevos. No actualiza ni duplica los existentes; un artículo con el
 *   mismo nombre se informa como duplicado y por defecto se omite.
 * - NO toca el stock: los artículos se crean con 0 unidades y sin movimiento. La
 *   «disponibilidad» del Excel queda solo como texto en la descripción.
 * - Un artículo ya importado desde esta lista (misma fila de origen) no se vuelve a crear.
 * - Los precios son importes exactos (texto decimal), nunca float.
 */
final class ImportadorHerramientas
{
    public const ORIGEN = 'HERRAMIENTAS';

    /** Categorías de inventario «libres» donde pueden entrar las herramientas. */
    public const CATEGORIA_INICIAL = 'otro';

    public const EXTENSIONES = ['jpg', 'jpeg', 'png', 'webp'];

    public const MAX_FOTO_BYTES = 4 * 1024 * 1024;

    private static ?string $carpeta = null;

    private static ?string $carpetaFotos = null;

    /** Para las pruebas: carpetas de origen y de fotos definitivas distintas de las reales. */
    public static function usarCarpetas(?string $origen, ?string $fotos = null): void
    {
        self::$carpeta = $origen;
        self::$carpetaFotos = $fotos;
    }

    public static function carpeta(): string
    {
        return self::$carpeta ?? storage_path('app/importaciones/herramientas');
    }

    private static function carpetaFotos(): string
    {
        return self::$carpetaFotos ?? storage_path('app/private/inventario-fotos');
    }

    /** Nombre de la base en uso, apto para nombre de archivo (la demo y la real no comparten borrador). */
    private static function base(): string
    {
        return Str::slug((string) DB::connection()->getDatabaseName(), '_') ?: 'base';
    }

    private static function archivoBorrador(): string
    {
        return self::carpeta().'/_borrador/'.self::base().'.json';
    }

    private static function carpetaBorrador(): string
    {
        return self::carpeta().'/_borrador/'.self::base().'_fotos';
    }

    public static function disponible(): bool
    {
        return File::exists(self::carpeta().'/productos_herramientas.json');
    }

    // ------------------------------------------------------------------ origen

    /**
     * Lee y valida los archivos de origen.
     *
     * @return list<array{id: string, fila: ?int, nombre: string, precio_original: string, precio: ?string, unidad: ?string, disponibilidad: string, imagen: ?string, distancia: ?int, observacion: ?string, imagen_valida: bool}>
     */
    public static function origen(): array
    {
        $ruta = self::carpeta().'/productos_herramientas.json';
        if (! File::exists($ruta)) {
            throw new RuntimeException('No se encontró productos_herramientas.json en la carpeta de importación.');
        }
        $filas = json_decode(File::get($ruta), true);
        if (! is_array($filas) || $filas === []) {
            throw new RuntimeException('productos_herramientas.json está vacío o no es válido.');
        }

        $manifiesto = [];
        if (File::exists(self::carpeta().'/manifest.json')) {
            foreach ((json_decode(File::get(self::carpeta().'/manifest.json'), true)['imagenes'] ?? []) as $m) {
                $manifiesto[$m['archivo'] ?? ''] = $m;
            }
        }

        $vistos = [];
        $items = [];
        foreach ($filas as $f) {
            $id = (string) ($f['id_origen'] ?? '');
            if (! preg_match('/^[A-Z]+-FILA-\d+$/', $id) || isset($vistos[$id])) {
                throw new RuntimeException("Identificador de origen inválido o repetido: «{$id}».");
            }
            $vistos[$id] = true;

            $imagen = $f['imagen'] ?? null;
            $valida = false;
            if (is_string($imagen) && $imagen !== '') {
                $archivo = self::rutaImagenOrigen($imagen);
                $valida = $archivo !== null && File::exists($archivo)
                    && (! isset($manifiesto[$imagen]['sha256']) || hash_file('sha256', $archivo) === $manifiesto[$imagen]['sha256']);
            }

            $items[] = [
                'id' => $id,
                'fila' => isset($f['fila_excel']) ? (int) $f['fila_excel'] : null,
                'nombre' => self::limpiarNombre((string) ($f['nombre'] ?? '')),
                'precio_original' => (string) ($f['precio_original'] ?? ''),
                'precio' => isset($f['precio_importable']) ? Dinero::desdeEntrada((string) $f['precio_importable']) : null,
                'unidad' => $f['unidad_precio'] ?? null,
                'disponibilidad' => (string) ($f['disponibilidad_original'] ?? ''),
                'imagen' => $valida ? $imagen : null,
                'distancia' => $valida && isset($manifiesto[$imagen]['distancia_filas']) ? (int) $manifiesto[$imagen]['distancia_filas'] : null,
                'observacion' => $f['observacion'] ?? null,
                'imagen_valida' => $valida || $imagen === null || $imagen === '',
            ];
        }

        return $items;
    }

    /** Ruta absoluta de una imagen de origen, solo dentro de «imagenes/» y con extensión de imagen. */
    private static function rutaImagenOrigen(string $relativa): ?string
    {
        if (! preg_match('#^imagenes/[A-Za-z0-9_.-]+\.('.implode('|', self::EXTENSIONES).')$#i', $relativa)) {
            return null;
        }

        return self::carpeta().'/'.$relativa;
    }

    public static function limpiarNombre(string $nombre): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $nombre));
    }

    // --------------------------------------------------------------- borrador

    /** @return array{items: array<string, array<string, mixed>>, importados: array<string, int>} */
    private static function leerBorrador(): array
    {
        $ruta = self::archivoBorrador();
        $datos = File::exists($ruta) ? json_decode(File::get($ruta), true) : null;

        return [
            'items' => is_array($datos['items'] ?? null) ? $datos['items'] : [],
            'importados' => is_array($datos['importados'] ?? null) ? $datos['importados'] : [],
        ];
    }

    /** @param array{items: array<string, array<string, mixed>>, importados: array<string, int>} $borrador */
    private static function guardarBorrador(array $borrador): void
    {
        File::ensureDirectoryExists(dirname(self::archivoBorrador()));
        File::put(self::archivoBorrador(), json_encode($borrador, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), true);
    }

    private static function itemOrigen(string $id): array
    {
        foreach (self::origen() as $i) {
            if ($i['id'] === $id) {
                return $i;
            }
        }
        throw new RuntimeException('Ese artículo no está en la lista de origen.');
    }

    /**
     * Corrige un artículo del borrador. Solo cambia lo que llega.
     *
     * @param  array{nombre?: ?string, precio?: ?string, decision?: ?string}  $datos
     */
    public static function corregir(string $id, array $datos): void
    {
        self::itemOrigen($id);
        $borrador = self::leerBorrador();
        $item = $borrador['items'][$id] ?? [];

        if (array_key_exists('nombre', $datos)) {
            $nombre = self::limpiarNombre((string) $datos['nombre']);
            if ($nombre === '' || mb_strlen($nombre) > 120) {
                throw new RuntimeException('El nombre es obligatorio y admite hasta 120 caracteres.');
            }
            $item['nombre'] = $nombre;
        }
        if (array_key_exists('precio', $datos)) {
            $precio = Dinero::desdeEntrada($datos['precio']);
            if ($precio === null || ! Dinero::esPositivo($precio)) {
                throw new RuntimeException('El precio tiene que ser un importe mayor a cero.');
            }
            $item['precio'] = $precio;
        }
        if (array_key_exists('decision', $datos)) {
            if (! in_array($datos['decision'], ['crear', 'omitir', null], true)) {
                throw new RuntimeException('Decisión inválida.');
            }
            $item['decision'] = $datos['decision'];
        }

        $borrador['items'][$id] = $item;
        self::guardarBorrador($borrador);
    }

    public static function subirFoto(string $id, UploadedFile $archivo): void
    {
        self::itemOrigen($id);
        $extension = strtolower($archivo->getClientOriginalExtension());
        if (! in_array($extension, self::EXTENSIONES, true) || $archivo->getSize() > self::MAX_FOTO_BYTES
            || @getimagesize($archivo->getRealPath()) === false) {
            throw new RuntimeException('La foto tiene que ser una imagen JPG, PNG o WEBP de hasta 4 MB.');
        }

        self::borrarFotoSubida($id);
        $nombre = Str::lower($id).'.'.($extension === 'jpeg' ? 'jpg' : $extension);
        File::ensureDirectoryExists(self::carpetaBorrador());
        File::copy($archivo->getRealPath(), self::carpetaBorrador().'/'.$nombre);

        $borrador = self::leerBorrador();
        $borrador['items'][$id]['foto'] = 'subida';
        self::guardarBorrador($borrador);
    }

    /** «Quitar» deja el artículo sin foto; «restaurar» vuelve a la del origen. */
    public static function quitarFoto(string $id): void
    {
        self::itemOrigen($id);
        self::borrarFotoSubida($id);
        $borrador = self::leerBorrador();
        $borrador['items'][$id]['foto'] = 'ninguna';
        self::guardarBorrador($borrador);
    }

    public static function restaurarFoto(string $id): void
    {
        self::itemOrigen($id);
        self::borrarFotoSubida($id);
        $borrador = self::leerBorrador();
        unset($borrador['items'][$id]['foto']);
        self::guardarBorrador($borrador);
    }

    private static function borrarFotoSubida(string $id): void
    {
        foreach (self::EXTENSIONES as $e) {
            File::delete(self::carpetaBorrador().'/'.Str::lower($id).'.'.$e);
        }
    }

    /** Descarta las correcciones del borrador (no deshace lo ya importado). */
    public static function restablecer(): void
    {
        $borrador = self::leerBorrador();
        $borrador['items'] = [];
        self::guardarBorrador($borrador);
        File::deleteDirectory(self::carpetaBorrador());
    }

    /** Ruta absoluta de la foto vigente de un artículo del borrador, o null. */
    public static function rutaFoto(string $id): ?string
    {
        $item = self::itemOrigen($id);
        $estado = self::leerBorrador()['items'][$id]['foto'] ?? null;
        if ($estado === 'ninguna') {
            return null;
        }
        if ($estado === 'subida') {
            foreach (self::EXTENSIONES as $e) {
                $ruta = self::carpetaBorrador().'/'.Str::lower($id).'.'.$e;
                if (File::exists($ruta)) {
                    return $ruta;
                }
            }

            return null;
        }

        return $item['imagen'] !== null ? self::rutaImagenOrigen($item['imagen']) : null;
    }

    // ---------------------------------------------------------- vista previa

    /**
     * Estado completo para la vista previa: cada artículo con sus correcciones, fotos,
     * duplicados y problemas, y si se creará, omitirá o está pendiente de decisión.
     *
     * @return array{items: list<array<string, mixed>>, resumen: array<string, int>, puede_confirmar: bool, bloqueos: list<string>}
     */
    public static function vistaPrevia(): array
    {
        $origen = self::origen();
        $borrador = self::leerBorrador();
        $existentes = self::existentes();
        $fotosVistas = [];
        $items = [];

        foreach ($origen as $o) {
            $b = $borrador['items'][$o['id']] ?? [];
            $nombre = $b['nombre'] ?? $o['nombre'];
            $precio = $b['precio'] ?? $o['precio'];
            $rutaFoto = self::rutaFoto($o['id']);
            $fotoOrigen = ($b['foto'] ?? null) === 'subida' ? 'subida' : ($rutaFoto !== null ? 'lote' : null);
            $hash = $rutaFoto !== null && File::exists($rutaFoto) ? hash_file('sha256', $rutaFoto) : null;
            if ($hash !== null) {
                $fotosVistas[$hash][] = $o['id'];
            }

            $items[] = [
                'id' => $o['id'],
                'fila' => $o['fila'],
                'nombre' => $nombre,
                'nombre_origen' => $o['nombre'],
                'precio' => $precio,
                'precio_origen' => $o['precio_original'],
                'precio_modificado' => $precio !== null && $precio !== $o['precio'],
                'unidad' => $o['unidad'],
                'disponibilidad' => $o['disponibilidad'],
                'observacion' => $o['observacion'],
                'foto' => $rutaFoto !== null ? ['origen' => $fotoOrigen, 'distancia' => $fotoOrigen === 'lote' ? $o['distancia'] : null, 'hash' => $hash] : null,
                'foto_quitada' => ($b['foto'] ?? null) === 'ninguna',
                'decision' => $b['decision'] ?? null,
                'importado_id' => $borrador['importados'][$o['id']] ?? null,
                'duplicados' => self::duplicadosDe($nombre, $existentes),
                'problemas' => [],
                'avisos' => [],
                'accion' => 'crear',
            ];
        }

        // Duplicados dentro de la propia lista y fotos repetidas.
        $claves = array_map(fn ($i) => self::claveNombre($i['nombre']), $items);
        foreach ($items as $n => &$i) {
            foreach ($items as $m => $otro) {
                if ($m !== $n && $claves[$n] !== '' && $claves[$n] === $claves[$m]) {
                    $i['avisos'][] = 'Mismo nombre que «'.$otro['nombre'].'» (fila '.$otro['fila'].') de esta lista.';
                    $i['repetido_en_lista'] = true;
                }
            }
            if ($i['foto'] !== null && count($fotosVistas[$i['foto']['hash']] ?? []) > 1) {
                $i['avisos'][] = 'La misma fotografía está asociada a otros artículos de la lista.';
            }
            if ($i['foto'] === null) {
                $i['avisos'][] = $i['foto_quitada'] ? 'Sin fotografía (la quitaste).' : 'Falta la fotografía: subila desde acá o importá sin foto.';
            }
            if (($i['foto']['distancia'] ?? 0) > 0) {
                $i['avisos'][] = 'Foto asociada por cercanía ('.$i['foto']['distancia'].' fila/s de distancia en el Excel): verificá que sea la correcta.';
            }
        }
        unset($i);

        // Decisión efectiva.
        foreach ($items as &$i) {
            $i['accion'] = self::accion($i);
            if ($i['accion'] === 'crear') {
                if ($i['precio'] === null || ! Dinero::esPositivo($i['precio'])) {
                    $i['problemas'][] = 'Falta un precio válido.';
                }
                if ($i['nombre'] === '') {
                    $i['problemas'][] = 'Falta el nombre.';
                }
            }
        }
        unset($i);

        // Dos artículos a crear con el mismo nombre: uno hay que omitirlo.
        $aCrear = [];
        foreach ($items as $i) {
            if ($i['accion'] === 'crear') {
                $aCrear[self::claveNombre($i['nombre'])][] = $i['id'];
            }
        }
        foreach ($items as &$i) {
            if ($i['accion'] === 'crear' && count($aCrear[self::claveNombre($i['nombre'])] ?? []) > 1) {
                $i['problemas'][] = 'Hay otro artículo a crear con el mismo nombre: omití uno o cambiá el nombre.';
            }
        }
        unset($i);

        $resumen = [
            'total' => count($items),
            'crear' => count(array_filter($items, fn ($i) => $i['accion'] === 'crear')),
            'omitir' => count(array_filter($items, fn ($i) => $i['accion'] === 'omitir')),
            'pendientes' => count(array_filter($items, fn ($i) => $i['accion'] === 'pendiente')),
            'con_duplicados' => count(array_filter($items, fn ($i) => $i['duplicados'] !== [])),
            'sin_foto' => count(array_filter($items, fn ($i) => $i['accion'] === 'crear' && $i['foto'] === null)),
            'con_problemas' => count(array_filter($items, fn ($i) => $i['problemas'] !== [])),
            'ya_importados' => count(array_filter($items, fn ($i) => $i['importado_id'] !== null)),
        ];

        $bloqueos = [];
        if ($resumen['pendientes'] > 0) {
            $bloqueos[] = "Hay {$resumen['pendientes']} artículo/s con posible duplicado sin decidir.";
        }
        if ($resumen['con_problemas'] > 0) {
            $bloqueos[] = "Hay {$resumen['con_problemas']} artículo/s con datos por corregir.";
        }
        if ($resumen['crear'] === 0) {
            $bloqueos[] = 'No hay artículos para crear.';
        }
        if (! P01Complemento::migrada()) {
            $bloqueos[] = 'Esta base no tiene las categorías de inventario (complemento de P01): no se puede importar acá.';
        }

        return ['items' => $items, 'resumen' => $resumen, 'puede_confirmar' => $bloqueos === [], 'bloqueos' => $bloqueos];
    }

    /** crear / omitir / pendiente, según lo decidido y lo detectado. @param array<string, mixed> $i */
    private static function accion(array $i): string
    {
        if ($i['importado_id'] !== null) {
            return 'omitir';
        }
        if ($i['decision'] !== null) {
            return $i['decision'];
        }
        $tipos = array_column($i['duplicados'], 'tipo');
        if (in_array('exacto', $tipos, true)) {
            return 'omitir';
        }

        return $tipos === [] ? 'crear' : 'pendiente';
    }

    // ------------------------------------------------------------ duplicados

    /** @return list<array{id: int, nombre: string, categoria: string, precio: string, activo: bool, texto: string}> */
    private static function existentes(): array
    {
        return ArticuloInventario::query()
            ->get(['id', 'categoria', 'marca', 'modelo', 'precio_venta', 'activo'])
            ->map(fn (ArticuloInventario $a) => [
                'id' => $a->id,
                'nombre' => trim(($a->marca ? $a->marca.' ' : '').$a->modelo),
                'categoria' => ArticuloInventario::CATEGORIA_SINGULAR[$a->categoria ?? 'modulo'] ?? 'Módulo',
                'precio' => Dinero::normalizar($a->getRawOriginal('precio_venta')),
                'activo' => (bool) $a->activo,
                'texto' => trim($a->marca.' '.$a->modelo),
            ])
            ->filter(fn ($a) => $a['texto'] !== '')
            ->values()
            ->all();
    }

    /**
     * Artículos del inventario que parecen ser el mismo producto.
     *
     * @param  list<array<string, mixed>>  $existentes
     * @return list<array{id: int, nombre: string, categoria: string, precio: string, activo: bool, tipo: string}>
     */
    private static function duplicadosDe(string $nombre, array $existentes): array
    {
        $clave = self::claveNombre($nombre);
        if ($clave === '') {
            return [];
        }
        $salida = [];
        foreach ($existentes as $e) {
            $tipo = self::parecido($nombre, $e['texto']);
            if ($tipo !== null) {
                $salida[] = ['id' => $e['id'], 'nombre' => $e['nombre'], 'categoria' => $e['categoria'], 'precio' => $e['precio'], 'activo' => $e['activo'], 'tipo' => $tipo];
            }
        }

        return $salida;
    }

    /** Nombre sin tildes, mayúsculas, signos ni espacios: «Tijera  de-acero» == «TIJERA DE ACERO». */
    public static function claveNombre(string $nombre): string
    {
        return preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($nombre))) ?? '';
    }

    /** @return list<string> */
    private static function palabras(string $nombre): array
    {
        $texto = trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($nombre))));

        return $texto === '' ? [] : array_values(array_unique(explode(' ', $texto)));
    }

    /**
     * «exacto» (mismo nombre), «similar» (casi el mismo) o null.
     * Los números cuentan: «cable 0,01» y «cable 0,02», o «138ºC» y «183ºC», NO son parecidos.
     */
    public static function parecido(string $a, string $b): ?string
    {
        $ka = self::claveNombre($a);
        $kb = self::claveNombre($b);
        if ($ka === '' || $kb === '') {
            return null;
        }
        if ($ka === $kb) {
            return 'exacto';
        }
        $pa = self::palabras($a);
        $pb = self::palabras($b);
        $numeros = fn (array $p) => array_values(array_filter($p, fn ($x) => preg_match('/\d/', $x) === 1));
        $na = $numeros($pa);
        $nb = $numeros($pb);
        sort($na);
        sort($nb);
        if ($na !== $nb) {
            return null;
        }
        $comunes = count(array_intersect($pa, $pb));
        $union = count(array_unique([...$pa, ...$pb]));
        if ($union > 0 && $comunes / $union >= 0.6) {
            return 'similar';
        }

        return null;
    }

    // ------------------------------------------------------------ confirmar

    /**
     * Crea los artículos decididos. Todo o nada, con la tabla bloqueada contra una segunda
     * confirmación simultánea. Vuelve a calcular la vista previa dentro de la transacción: si
     * entre tanto apareció un duplicado o quedó algo sin resolver, no crea nada.
     *
     * @return array{creados: list<array{id: int, nombre: string, precio: string}>, omitidos: int}
     */
    public static function confirmar(?User $actor, string $categoria = self::CATEGORIA_INICIAL): array
    {
        if (! P01Complemento::migrada() || ! ArticuloInventario::esLibre($categoria)) {
            throw new RuntimeException('Categoría de inventario no disponible en esta base.');
        }

        $fotos = [];
        $resultado = DB::transaction(function () use ($actor, $categoria, &$fotos) {
            // Serializa confirmaciones concurrentes sobre la misma base (no-op en SQLite).
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::select('select pg_advisory_xact_lock(?)', [hexdec(substr(md5('importador-herramientas'), 0, 8))]);
            }

            $previa = self::vistaPrevia();
            if (! $previa['puede_confirmar']) {
                throw new RuntimeException(implode(' ', $previa['bloqueos']));
            }

            $borrador = self::leerBorrador();
            $creados = [];
            foreach ($previa['items'] as $i) {
                if ($i['accion'] !== 'crear') {
                    continue;
                }
                $articulo = ArticuloInventario::query()->create([
                    'categoria' => $categoria,
                    'modelo' => $i['nombre'],
                    'precio_venta' => $i['precio'],
                    'stock' => 0,
                    'stock_minimo' => 0,
                    'en_camino' => 0,
                    'activo' => true,
                    'descripcion' => self::descripcion($i),
                ]);

                if (($ruta = self::rutaFoto($i['id'])) !== null && File::exists($ruta)) {
                    $fotos[] = [$articulo->id, $ruta];
                }
                $borrador['importados'][$i['id']] = $articulo->id;
                $creados[] = ['id' => $articulo->id, 'nombre' => $i['nombre'], 'precio' => $i['precio']];

                if ($actor !== null) {
                    Auditoria::registrar('inventario.importar', $articulo, null, [
                        'nombre' => $i['nombre'], 'precio_venta' => $i['precio'], 'categoria' => $categoria,
                        'origen' => self::ORIGEN.' · '.$i['id'], 'stock' => 0,
                    ], 'Importación de herramientas', $actor);
                }
            }

            return [$borrador, ['creados' => $creados, 'omitidos' => $previa['resumen']['total'] - count($creados)]];
        });

        // Fuera de la transacción: si falló, no queda ni foto huérfana ni artículo marcado como importado.
        [$borrador, $informe] = $resultado;
        foreach ($fotos as [$articuloId, $ruta]) {
            self::guardarFotoArticulo($articuloId, $ruta);
        }
        self::guardarBorrador($borrador);

        return $informe;
    }

    /** @param array<string, mixed> $i */
    private static function descripcion(array $i): string
    {
        $texto = 'Importado de la lista HERRAMIENTAS (fila '.($i['fila'] ?? '?').'). Precio original: '.$i['precio_origen'].'.';
        if ($i['disponibilidad'] !== '') {
            $texto .= ' Disponibilidad en la lista original: '.$i['disponibilidad'].' (dato informativo, no es stock).';
        }

        return $texto;
    }

    // ------------------------------------------------------ foto del artículo

    private static function guardarFotoArticulo(int $articuloId, string $origen): void
    {
        $extension = strtolower(pathinfo($origen, PATHINFO_EXTENSION));
        $carpeta = self::carpetaFotos().'/'.self::base();
        File::ensureDirectoryExists($carpeta);
        File::copy($origen, $carpeta.'/'.$articuloId.'.'.$extension);
    }

    /** Foto de un artículo importado (guardada por id y base), o null. */
    public static function fotoDeArticulo(int $articuloId): ?string
    {
        foreach (self::EXTENSIONES as $e) {
            $ruta = self::carpetaFotos().'/'.self::base().'/'.$articuloId.'.'.$e;
            if (File::exists($ruta)) {
                return $ruta;
            }
        }

        return null;
    }
}
