<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Support\Catalogo\Normalizador;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Etapa 8 — pasa los modelos escritos como texto en los artículos (nombre original y
 * "Compatibles: …" de la descripción) a RELACIONES con el catálogo.
 *
 * Insumos (versionados en database/data/etapa-8/, revisables):
 * - dispositivos-nuevos.csv  modelos comerciales oficiales que el catálogo no tenía;
 * - equivalencias.csv        textos del inventario que corresponden a UN dispositivo concreto
 *                            (ej. Samsung "A33" = Galaxy A33 5G, que solo existe en 5G).
 * - migracion/propuesta-compatibilidades.csv (storage): modelos, calidad, marco y color
 *   extraídos de cada nombre original.
 *
 * Reglas:
 * - Solo se aplica lo que lleva a UN dispositivo (clave exacta, código técnico,
 *   equivalencia verificada). Lo ambiguo o inexistente queda PENDIENTE, con candidatos.
 * - Modelo principal = el primer modelo del nombre que es de la marca del artículo.
 * - Nunca toca precio, stock, mínimo, en camino, descripción, proveedores ni costos,
 *   ni el texto original (marca/modelo). Solo escribe: marcas/dispositivos nuevos,
 *   articulos.marca_id, calidad/con_marco/color (solo si estaban vacíos),
 *   articulo_dispositivo y `activo` de los dispositivos (regla automática).
 */
class MigradorCompatibilidades
{
    public const CARPETA_DATOS = 'database/data/etapa-8';

    /** Lee un CSV ";" con encabezado de database/data/etapa-8 (u otra carpeta relativa al proyecto). */
    public static function leerDatos(string $archivo, string $carpeta = self::CARPETA_DATOS): array
    {
        $ruta = base_path($carpeta.'/'.$archivo);
        $flujo = fopen($ruta, 'r');
        $columnas = fgetcsv($flujo, null, ';', '"', '');
        $filas = [];
        while (($f = fgetcsv($flujo, null, ';', '"', '')) !== false) {
            if ($f !== [null]) {
                $filas[] = array_combine($columnas, $f);
            }
        }
        fclose($flujo);

        return $filas;
    }

    /**
     * Crea las marcas y los dispositivos aprobados que todavía no existen (por clave, sin duplicar).
     *
     * @return array{marcas: list<int>, dispositivos: list<int>, ya_existian: list<string>}
     */
    public static function crearDispositivosNuevos(array $filas): array
    {
        $creados = ['marcas' => [], 'dispositivos' => [], 'ya_existian' => []];
        foreach ($filas as $f) {
            $nombreMarca = Marca::normalizar($f['marca']);
            $marca = Marca::where('nombre', $nombreMarca)->first();
            if ($marca === null) {
                $marca = Marca::create(['nombre' => $nombreMarca]);
                $creados['marcas'][] = $marca->id;
            }
            $modelo = Dispositivo::normalizarModelo($f['modelo']);
            $clave = Normalizador::clave($marca->nombre, $modelo);
            if (Dispositivo::deMarcaYClave($marca->id, $clave) || Dispositivo::deMarcaYModelo($marca->id, $modelo)) {
                $creados['ya_existian'][] = "{$marca->nombre} {$modelo}";

                continue;
            }
            $d = new Dispositivo(['marca_id' => $marca->id, 'modelo' => $modelo, 'clave' => $clave,
                'observaciones' => 'Etapa 8: '.$f['motivo']]);
            $d->forceFill(['fuente' => 'curado', 'fuente_ref' => 'etapa-8/dispositivos-nuevos.csv'])->save();
            $creados['dispositivos'][] = $d->id;
        }

        return $creados;
    }

    /**
     * Equivalencias con su dispositivo destino ya resuelto (por id, o por marca+modelo si es nuevo).
     * Falla si alguna no lleva a exactamente un dispositivo, o si el id no coincide con el nombre.
     */
    public static function equivalencias(array $filas): array
    {
        $normal = fn ($t) => mb_strtolower(preg_replace('/\s+/u', ' ', trim($t)));
        $resultado = [];
        foreach ($filas as $f) {
            $q = DB::table('dispositivos')->join('marcas', 'marcas.id', '=', 'dispositivos.marca_id')
                ->select('dispositivos.id', 'marcas.nombre as marca', 'dispositivos.modelo');
            $candidatos = $f['dispositivo_id'] !== ''
                ? $q->where('dispositivos.id', (int) $f['dispositivo_id'])->get()
                : $q->where('marcas.nombre', $f['marca_destino'])->whereRaw('LOWER(dispositivos.modelo) = ?', [$normal($f['modelo_destino'])])->get();
            $d = $candidatos->first();
            if ($candidatos->count() !== 1 || $d->marca !== $f['marca_destino'] || $normal($d->modelo) !== $normal($f['modelo_destino'])) {
                throw new RuntimeException("Equivalencia inválida: {$f['marca_inventario']} \"{$f['texto']}\" → {$f['marca_destino']} {$f['modelo_destino']}");
            }
            $resultado[] = [
                'marca_inventario' => $f['marca_inventario'], 'texto' => $f['texto'],
                'articulo_id' => $f['articulo_id'] !== '' ? (int) $f['articulo_id'] : null,
                'dispositivo' => ['id' => (int) $d->id, 'marca' => $d->marca, 'modelo' => $d->modelo],
                'motivo' => $f['motivo'],
            ];
        }

        return $resultado;
    }

    /**
     * Plan por artículo: qué relaciones crear, cuál es la principal y qué queda pendiente.
     *
     * @param  list<array<string, string>>  $propuesta  filas de propuesta-compatibilidades.csv
     * @return array<int, array{marca_id: ?int, principal: ?int, relaciones: array<int, array>, pendientes: list<array>, atributos: array}>
     */
    public static function planificar(array $propuesta, RevisorCompatibilidades $revisor): array
    {
        $marcas = Marca::pluck('id', 'nombre');
        $plan = [];
        foreach ($propuesta as $f) {
            $id = (int) $f['articulo_id'];
            $nombreMarca = Normalizador::marcaDeInventario($f['marca']);
            $marcaId = $marcas[$nombreMarca] ?? null;
            $modelos = array_values(array_filter(array_map('trim', explode('|', $f['dispositivos_propuestos']))));

            $relaciones = [];
            $pendientes = [];
            $principal = null;
            $agregar = function (array $r, string $origen) use (&$relaciones, &$pendientes, &$principal, $marcaId, $marcas) {
                if (in_array($r['estado'], ['unico', 'codigo'], true)) {
                    $d = $r['dispositivos'][0];
                    $relaciones[$d['id']] ??= [
                        'dispositivo' => $d, 'origen' => $r['regla'] === 'equivalencia' ? 'equivalencia' : $origen,
                        'texto' => $r['texto'], 'motivo' => $r['motivo'],
                    ];
                    if ($principal === null && $origen === 'nombre' && ($marcas[$d['marca']] ?? null) === $marcaId) {
                        $principal = $d['id'];
                    }

                    return;
                }
                if ($r['estado'] === 'texto_descriptivo') {
                    return;
                }
                $pendientes[] = [
                    'texto' => $r['texto'], 'origen' => $origen, 'resultado' => $r['estado'],
                    'candidatos' => implode(', ', array_map(fn ($d) => "{$d['marca']} {$d['modelo']} (#{$d['id']})", $r['dispositivos'])),
                    'motivo' => $r['motivo'],
                ];
            };

            foreach ($revisor->revisarModelos($modelos, $f['marca'], $id) as $r) {
                $agregar($r, 'nombre');
            }
            // "Compatibles: …" de la descripción original (la descripción no se modifica).
            foreach (array_values(array_filter(array_map('trim', preg_split('/[;,]/', $f['compatibles_texto'])))) as $ref) {
                $r = $revisor->resolver($ref, $f['marca'], $modelos[0] ?? null, $id);
                // Palabras sueltas sin número ("GW", "FOCUS") no son modelos: se ignoran.
                if ($r['estado'] === 'insuficiente' && ! preg_match('/\d/', $r['texto'])) {
                    $r['estado'] = 'texto_descriptivo';
                }
                $agregar($r, 'descripcion');
            }

            $plan[$id] = [
                'marca_original' => $f['marca'],
                'nombre_original' => $f['modelo_original'],
                'marca_id' => $marcaId,
                'principal' => $principal,
                'relaciones' => $relaciones,
                'pendientes' => $pendientes,
                'atributos' => [
                    'calidad' => in_array($f['calidad'], ArticuloInventario::CALIDADES, true) ? $f['calidad'] : null,
                    'con_marco' => $f['con_marco'] === 'si',
                    'color' => ArticuloInventario::normalizarColor($f['color']),
                ],
            ];
        }

        return $plan;
    }

    /**
     * Aplica el plan. Devuelve el detalle para revertir y los totales.
     * Debe ejecutarse dentro de una transacción (lo hace el comando).
     */
    public static function aplicar(array $plan, int $loteId): array
    {
        $detalle = ['articulos' => [], 'relaciones' => 0, 'principales' => 0];
        foreach ($plan as $id => $p) {
            $a = ArticuloInventario::findOrFail($id);
            $antes = ['marca_id' => $a->marca_id, 'calidad' => $a->calidad, 'con_marco' => (bool) $a->con_marco, 'color' => $a->color];

            // Atributos del módulo: solo se completan si estaban vacíos (no se pisa nada cargado a mano).
            $cambios = array_filter([
                'marca_id' => $a->marca_id === null ? $p['marca_id'] : null,
                'calidad' => $a->calidad === null ? $p['atributos']['calidad'] : null,
                'color' => $a->color === null ? $p['atributos']['color'] : null,
            ], fn ($v) => $v !== null);
            if (! $a->con_marco && $p['atributos']['con_marco']) {
                $cambios['con_marco'] = true;
            }
            if ($cambios !== []) {
                DB::table('articulos_inventario')->where('id', $id)->update($cambios);
            }

            // Relaciones nuevas (las existentes se conservan tal cual).
            $existentes = DB::table('articulo_dispositivo')->where('articulo_inventario_id', $id)->pluck('dispositivo_id')->all();
            $hayPrincipal = DB::table('articulo_dispositivo')->where('articulo_inventario_id', $id)->where('principal', true)->exists();
            $nuevas = [];
            foreach ($p['relaciones'] as $dispositivoId => $r) {
                if (in_array($dispositivoId, $existentes, true)) {
                    continue;
                }
                $esPrincipal = ! $hayPrincipal && $dispositivoId === $p['principal'];
                $nuevas[] = [
                    'articulo_inventario_id' => $id, 'dispositivo_id' => $dispositivoId,
                    'principal' => $esPrincipal, 'origen' => $r['origen'], 'lote_id' => $loteId,
                    'created_at' => now(), 'updated_at' => now(),
                ];
                $detalle['principales'] += $esPrincipal ? 1 : 0;
            }
            if ($nuevas !== []) {
                DB::table('articulo_dispositivo')->insert($nuevas);
            }
            $detalle['relaciones'] += count($nuevas);
            $detalle['articulos'][$id] = ['antes' => $antes, 'cambios' => $cambios, 'dispositivos' => array_column($nuevas, 'dispositivo_id')];
        }

        return $detalle;
    }

    /**
     * Deshace un lote: quita SUS relaciones, devuelve los atributos anteriores, borra los
     * dispositivos/marcas que creó si ya no los usa nadie y recalcula `activo`.
     *
     * @return array{relaciones: int, articulos: int, dispositivos: int, marcas: int}
     */
    public static function revertir(int $loteId): array
    {
        $lote = DB::table('compatibilidad_lotes')->where('id', $loteId)->first();
        if ($lote === null || $lote->estado !== 'aplicado') {
            throw new RuntimeException("El lote {$loteId} no existe o no está aplicado.");
        }
        $detalle = json_decode($lote->detalle, true);

        $afectados = DB::table('articulo_dispositivo')->where('lote_id', $loteId)->pluck('dispositivo_id')->unique()->all();
        $relaciones = DB::table('articulo_dispositivo')->where('lote_id', $loteId)->delete();

        $articulos = 0;
        foreach ($detalle['articulos'] as $id => $a) {
            $restaurar = array_intersect_key($a['antes'], $a['cambios']);
            if ($restaurar !== []) {
                $articulos += DB::table('articulos_inventario')->where('id', $id)->update($restaurar);
            }
        }

        $dispositivos = DB::table('dispositivos')->whereIn('id', $detalle['dispositivos_creados'] ?? [])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('articulo_dispositivo')->whereColumn('articulo_dispositivo.dispositivo_id', 'dispositivos.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('dispositivo_codigos')->whereColumn('dispositivo_codigos.dispositivo_id', 'dispositivos.id'))
            ->delete();
        $marcas = DB::table('marcas')->whereIn('id', $detalle['marcas_creadas'] ?? [])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('dispositivos')->whereColumn('dispositivos.marca_id', 'marcas.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('articulos_inventario')->whereColumn('articulos_inventario.marca_id', 'marcas.id'))
            ->delete();

        Dispositivo::sincronizarActivos($afectados);
        DB::table('compatibilidad_lotes')->where('id', $loteId)->update(['estado' => 'revertido', 'revertido_at' => now(), 'updated_at' => now()]);

        return compact('relaciones', 'articulos', 'dispositivos', 'marcas');
    }

    /** Huella de lo que NO puede cambiar: dispositivos ya existentes (sin `activo`), códigos, proveedores. */
    public static function huellaProtegida(int $maxDispositivoId, int $maxMarcaId): array
    {
        $hash = fn ($filas) => hash('sha256', json_encode($filas));

        return [
            'inventario' => IntegridadInventario::huella(),
            'dispositivos' => $hash(DB::table('dispositivos')->where('id', '<=', $maxDispositivoId)->orderBy('id')
                ->get(['id', 'marca_id', 'modelo', 'clave', 'anio_lanzamiento', 'fuente', 'importacion_id'])),
            'codigos' => $hash(DB::table('dispositivo_codigos')->orderBy('id')->get(['id', 'dispositivo_id', 'codigo', 'tipo'])),
            'proveedores' => $hash(DB::table('proveedores')->orderBy('id')->get()),
            'articulo_proveedor' => $hash(DB::table('articulo_proveedor')->orderBy('articulo_inventario_id')->orderBy('proveedor_id')->get()),
            'marcas' => $hash(DB::table('marcas')->where('id', '<=', $maxMarcaId)->orderBy('id')->get(['id', 'nombre'])),
        ];
    }
}
