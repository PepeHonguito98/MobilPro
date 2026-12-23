<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\Marca;
use App\Models\RecuentoStockItem;
use App\Models\User;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\Dinero;
use App\Support\Demo\FotosDemo;
use App\Support\Esquema\CodigosCaja;
use App\Support\Esquema\P01Complemento;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Proveedores\CostosProveedor;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Listado de inventario: búsqueda, filtros, orden, totales y datos de cada fila.
 * Solo lee. Precios y costos se envían únicamente a quien los puede ver.
 */
final class ListadoInventario
{
    /** Columnas por las que se puede ordenar (marca y modelo salen del catálogo, ver ordenar()). */
    public const ORDENES = [
        'marca' => 'marca',
        'modelo' => 'modelo',
        'precio' => 'precio_venta',
        'stock' => 'stock',
        'caja' => 'codigo_caja', // solo con la migración de códigos de caja (ver InventarioController)
    ];

    /**
     * Artículos de la página pedida y, para quien ve costos, los totales de todo lo filtrado.
     *
     * @param  array<string, mixed>  $filtros  ya validados por InventarioController::index()
     * @return array{articulos: LengthAwarePaginator, totales: array<string, mixed>|null}
     */
    public static function para(array $filtros, ?User $usuario): array
    {
        $verPrecios = DatosEconomicos::mostrarPrecios($usuario);
        $verCostos = DatosEconomicos::mostrarCostos($usuario);
        $editaValores = (bool) $usuario?->can('inventario.valores');
        $conCategoria = P01Complemento::migrada();
        $conCajas = CodigosCaja::migrada();

        $consulta = self::consulta($filtros);
        // Socio y Programador: suma de costos y de precios de venta (× stock) de todo lo filtrado, y la ganancia esperada.
        $totales = $verCostos ? self::totales(clone $consulta) : null;
        $articulos = $consulta
            ->paginate($filtros['por_pagina'])
            ->withQueryString();
        // Costo actual (último del historial) de los artículos de esta página, solo para quien puede verlo.
        $costos = $verCostos ? CostosProveedor::actuales($articulos->getCollection()->pluck('id')->all()) : [];
        $costosProveedor = $verCostos ? CostosProveedor::porProveedor($articulos->getCollection()->pluck('id')->all()) : [];
        // Recuento de stock abierto: id => contado (verde) o no (rojo); los de categorías sin recuento no figuran.
        $recuento = Recuentos::estados($articulos->getCollection()->pluck('id')->all());
        // Quién y cuándo contó cada uno («✓ 18/12 14:30 · Juan»).
        $recuentoInfo = Recuentos::info($articulos->getCollection()->pluck('id')->all());
        // Moneda en la que se edita el costo (la del proveedor preferido en divisa, o pesos) y su valor.
        $valores = $editaValores ? ValoresArticulo::edicion($articulos->getCollection()->pluck('id')->all()) : [];
        $fotos = FotosArticulo::deArticulos($articulos->getCollection()->pluck('id')->all());
        // Stock, precio y costo por proveedor (desplegable de precios y ficha). Vacío sin la migración.
        $porProveedor = PreciosProveedor::de($articulos->getCollection(), $verPrecios, $verCostos ? $costosProveedor : null);
        $articulos = $articulos
            ->through(function (ArticuloInventario $a) use ($porProveedor, $fotos, $filtros, $verPrecios, $verCostos, $costos, $costosProveedor, $recuento, $recuentoInfo, $conCategoria, $conCajas, $valores) {
                $nombre = NombreArticulo::para($a, $filtros['buscar']);

                return [
                    'id' => $a->id,
                    // Caja del estante donde está (null sin código o sin la migración).
                    'codigo_caja' => $conCajas ? $a->codigo_caja : null,
                    'marca' => $a->marcaCatalogo?->nombre ?? (string) $a->marca,
                    'modelo' => (string) $a->modelo, // texto original (solo informativo)
                    'nombre' => $nombre,
                    // Mismo orden que los modelos del nombre (el buscado primero).
                    'codigos_tecnicos' => CodigosTecnicos::de($a, array_column($nombre['compatibles'], 'id')),
                    'precio' => $verPrecios ? (float) $a->precio_venta : null,
                    // Solo con «inventario.costos»: sin la capacidad las claves no se envían.
                    ...($verCostos ? ValoresArticulo::ganancia($a->getRawOriginal('precio_venta'), $costos[$a->id] ?? null) : []),
                    ...(isset($valores[$a->id]) ? ['costo_moneda' => $valores[$a->id]['costo_moneda'], 'costo_valor' => $valores[$a->id]['costo_valor'],
                        'costo_proveedor' => $valores[$a->id]['costo_proveedor'], 'costo_aviso' => $valores[$a->id]['aviso']] : []),
                    'stock' => $a->stock,
                    'recuento' => isset($recuento[$a->id]) ? ($recuento[$a->id] ? 'contado' : 'pendiente') : null,
                    'recuento_info' => $recuentoInfo[$a->id] ?? null,
                    'stock_minimo' => $a->stock_minimo,
                    'en_camino' => $a->en_camino,
                    'estado' => self::estadoDe($a),
                    'proveedor' => $nombre['proveedor'],
                    'por_proveedor' => $porProveedor[$a->id] ?? [],
                    'calidad' => $a->calidad,
                    'categoria' => $conCategoria ? ($a->categoria ?? 'modulo') : null,
                    'con_marco' => (bool) $a->con_marco,
                    'color' => $a->color,
                    // Ficha del artículo (ventana que se abre al tocar el nombre). Solo lectura.
                    'detalle' => self::detalleDe($a, array_column($nombre['compatibles'], 'id'), $verCostos ? ($costosProveedor[$a->id] ?? []) : null),
                    // Fotos cargadas del artículo, la principal primero (vacío = sin fotos).
                    'fotos' => $fotos[$a->id] ?? [],
                    // Etapa 14: foto ilustrativa, solo en la demo (null en la base real).
                    'foto' => FotosDemo::para('modulo', $a->marcaCatalogo?->nombre ?? (string) $a->marca, $a->id),
                ];
            });

        return ['articulos' => $articulos, 'totales' => $totales];
    }

    /**
     * Consulta filtrada y ordenada del listado, sin paginar: la usan la tabla y la exportación,
     * así las dos muestran exactamente los mismos artículos.
     *
     * @param  array<string, mixed>  $filtros  ya validados por InventarioController::filtrosDesde()
     */
    public static function consulta(array $filtros): Builder
    {
        $conCategoria = P01Complemento::migrada();
        $conCajas = CodigosCaja::migrada();

        return ArticuloInventario::query()
            ->select(['id', 'marca_id', 'marca', 'modelo', 'codigo', 'descripcion', 'precio_venta', 'stock', 'stock_minimo', 'en_camino', 'con_marco', 'color', 'calidad',
                ...($conCategoria ? ['categoria'] : []), ...($conCajas ? ['codigo_caja'] : [])])
            // Datos para el nombre y los códigos técnicos, sin consultas N+1.
            ->with([
                'marcaCatalogo:id,nombre',
                'dispositivos' => fn ($q) => $q->select('dispositivos.id', 'dispositivos.modelo', 'dispositivos.marca_id'),
                'dispositivos.marca:id,nombre',
                'dispositivos.codigos' => fn ($q) => $q->select('id', 'dispositivo_id', 'codigo', 'tipo'),
                // Todos los proveedores (el nombre usa solo el preferido; la ficha los muestra a todos).
                'proveedores' => fn ($q) => $q->select('proveedores.id', 'proveedores.nombre'),
            ])
            // Buscador: marca del catálogo, modelo comercial o código técnico de cualquier
            // compatibilidad, color, calidad y (para los pendientes) el texto original.
            // Sin distinguir mayúsculas.
            ->when($filtros['buscar'] !== '', function ($q) use ($filtros, $conCajas) {
                $texto = Normalizador::contiene($filtros['buscar']);
                $q->where(fn ($q) => $q
                    // Código de caja («sam-001» o «SAM-001/OM»).
                    ->when($conCajas, fn ($q) => $q->orWhereRaw(Normalizador::columna('codigo_caja').' LIKE ? ESCAPE \'!\'', [$texto]))
                    ->orWhereHas('marcaCatalogo', fn ($m) => $m->whereRaw(Normalizador::columna('nombre').' LIKE ? ESCAPE \'!\'', [$texto]))
                    ->orWhereRaw(Normalizador::columna('marca').' LIKE ? ESCAPE \'!\'', [$texto])
                    ->orWhereRaw(Normalizador::columna('modelo').' LIKE ? ESCAPE \'!\'', [$texto])
                    ->orWhereRaw(Normalizador::columna('color').' LIKE ? ESCAPE \'!\'', [$texto])
                    ->orWhereRaw(Normalizador::columna('calidad').' LIKE ? ESCAPE \'!\'', [$texto])
                    ->orWhereHas('dispositivos', fn ($d) => $d->buscar($filtros['buscar']))
                    // Marca + modelo comercial juntos ("samsung a20"), en el catálogo o en el texto original.
                    ->orWhereHas('dispositivos', fn ($d) => $d->whereHas('marca', fn ($m) => $m
                        ->whereRaw(Normalizador::columna("marcas.nombre || ' ' || dispositivos.modelo")." LIKE ? ESCAPE '!'", [$texto])))
                    ->orWhereRaw(Normalizador::columna("COALESCE(marca, '') || ' ' || COALESCE(modelo, '')")." LIKE ? ESCAPE '!'", [$texto]));
            })
            ->when($filtros['compatibilidad'] === 'sin', fn ($q) => $q->doesntHave('dispositivos'))
            ->when($filtros['categoria'] !== '', fn ($q) => $q->where('categoria', $filtros['categoria']))
            ->when($conCategoria && $filtros['categoria'] === '', fn ($q) => $q
                ->whereIn('categoria', ArticuloInventario::CLASIFICACIONES[$filtros['clasificacion']]['categorias']))
            // Marca: la del artículo o la de cualquiera de sus compatibles (un módulo puede servir a varias marcas).
            ->when($filtros['marca'] !== '', fn ($q) => $q->where(fn ($q) => $q
                ->whereHas('marcaCatalogo', fn ($m) => $m->where('nombre', $filtros['marca']))
                ->orWhereHas('dispositivos.marca', fn ($m) => $m->where('nombre', $filtros['marca']))
                // Artículo todavía sin marca del catálogo: su texto original.
                ->orWhere(fn ($q) => $q->whereNull('marca_id')->where('marca', $filtros['marca']))))
            // Los inactivos (ej. un producto repetido que se unió a otro) solo se ven con su filtro.
            // Proveedor: los artículos que lo tienen cargado, sea o no el preferido.
            ->when(($filtros['proveedor'] ?? '') !== '', fn ($q) => $q->whereHas('proveedores', fn ($p) => $p->where('proveedores.id', (int) $filtros['proveedor'])))
            ->where('activo', $filtros['estado'] !== 'inactivo')
            // Reglas de stock (mismas que estadoDe()).
            ->when(($filtros['recuento'] ?? '') !== '', fn ($q) => self::filtrarRecuento($q, $filtros['recuento']))
            ->when($filtros['estado'] === 'sin_stock', fn ($q) => $q->where('stock', 0))
            ->when($filtros['estado'] === 'bajo', fn ($q) => $q->where('stock', '>', 0)->whereColumn('stock', '<=', 'stock_minimo'))
            ->when($filtros['estado'] === 'disponible', fn ($q) => $q->whereColumn('stock', '>', 'stock_minimo'))
            // Con búsqueda: primero por modelo comercial, después por código técnico (ver relevancia()).
            ->when($filtros['buscar'] !== '', fn ($q) => self::relevancia($q, $filtros['buscar']))
            ->tap(fn ($q) => self::ordenar($q, $filtros['orden'], $filtros['dir']))
            ->orderBy('id'); // orden estable entre páginas
    }

    /**
     * Totales del listado filtrado (todas las páginas), por stock: Σ costo × stock, Σ precio × stock y la diferencia.
     * Los artículos sin costo no suman costo ni precio a la ganancia esperada (se informan aparte).
     *
     * @return array{costo: string, venta: string, ganancia: string, venta_total: string, sin_costo: int, unidades: int}
     */
    public static function totales(Builder $consulta): array
    {
        $filas = $consulta->setEagerLoads([])->reorder()->get(['id', 'precio_venta', 'stock']);
        $costos = CostosProveedor::actuales($filas->pluck('id')->all());
        $t = ['costo' => '0.00', 'venta' => '0.00', 'venta_total' => '0.00', 'sin_costo' => 0, 'unidades' => 0];
        foreach ($filas as $a) {
            $stock = max(0, (int) $a->stock);
            $venta = Dinero::multiplicar((string) $stock, Dinero::normalizar($a->getRawOriginal('precio_venta')));
            $t['venta_total'] = Dinero::sumar($t['venta_total'], $venta);
            $t['unidades'] += $stock;
            if (! isset($costos[$a->id])) {
                $t['sin_costo']++;

                continue;
            }
            $t['costo'] = Dinero::sumar($t['costo'], Dinero::multiplicar((string) $stock, $costos[$a->id]));
            $t['venta'] = Dinero::sumar($t['venta'], $venta);
        }

        return $t + ['ganancia' => Dinero::restar($t['venta'], $t['costo'])];
    }

    /**
     * Prioridad de la búsqueda (antes del orden elegido, que se mantiene dentro de cada grupo):
     *   0. modelo comercial de algún compatible ("A20" → Galaxy A20), sea principal o secundario;
     *   1. marca + modelo comercial de algún compatible ("samsung a20"), o el texto original
     *      del artículo (modelo, o marca + modelo) en los que todavía no tienen relaciones;
     *   2. código técnico de algún compatible ("SM-A205" contiene "a20");
     *   3. el resto (marca sola del artículo, color, calidad).
     * Solo ordena: qué artículos aparecen lo decide el filtro de búsqueda de index().
     */
    private static function relevancia($q, string $buscar): void
    {
        $like = Normalizador::contiene(trim($buscar));
        $compatibles = 'SELECT 1 FROM articulo_dispositivo ad JOIN dispositivos d ON d.id = ad.dispositivo_id';
        $deEste = 'ad.articulo_inventario_id = articulos_inventario.id';
        // Columnas sin acentos (Normalizador::columna), para el mismo criterio que el filtro.
        $modelo = Normalizador::columna('d.modelo');
        $marcaModelo = Normalizador::columna("m.nombre || ' ' || d.modelo");
        $propio = Normalizador::columna("COALESCE(articulos_inventario.modelo, '')");
        $propioConMarca = Normalizador::columna("COALESCE(articulos_inventario.marca, '') || ' ' || COALESCE(articulos_inventario.modelo, '')");
        $codigo = Normalizador::columna('c.codigo');

        $q->orderByRaw(
            "CASE
                WHEN EXISTS ({$compatibles} WHERE {$deEste} AND {$modelo} LIKE ? ESCAPE '!') THEN 0
                WHEN EXISTS ({$compatibles} JOIN marcas m ON m.id = d.marca_id WHERE {$deEste} AND {$marcaModelo} LIKE ? ESCAPE '!')
                    OR {$propio} LIKE ? ESCAPE '!'
                    OR {$propioConMarca} LIKE ? ESCAPE '!' THEN 1
                WHEN EXISTS ({$compatibles} JOIN dispositivo_codigos c ON c.dispositivo_id = d.id WHERE {$deEste} AND {$codigo} LIKE ? ESCAPE '!') THEN 2
                ELSE 3
            END",
            [$like, $like, $like, $like, $like],
        );
    }

    /**
     * Orden por marca (nombre en `marcas`) o modelo (modelo comercial del principal);
     * el texto original desempata y ordena los artículos que todavía no tienen relaciones.
     */
    private static function ordenar($q, string $orden, string $dir): void
    {
        match ($orden) {
            'marca' => $q->orderBy(Marca::select('nombre')->whereColumn('marcas.id', 'articulos_inventario.marca_id'), $dir)
                ->orderBy('marca', $dir),
            // Los que todavía no tienen modelo principal van al final, en los dos sentidos.
            'modelo' => $q->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM articulo_dispositivo ap WHERE ap.articulo_inventario_id = articulos_inventario.id AND ap.principal = ?) THEN 0 ELSE 1 END', [true])
                ->orderBy(DB::table('articulo_dispositivo')
                    ->join('dispositivos', 'dispositivos.id', '=', 'articulo_dispositivo.dispositivo_id')
                    ->select('dispositivos.modelo')
                    ->whereColumn('articulo_dispositivo.articulo_inventario_id', 'articulos_inventario.id')
                    ->where('articulo_dispositivo.principal', true)
                    ->limit(1), $dir)->orderBy('modelo', $dir),
            // Los que no tienen código van al final, en los dos sentidos.
            'caja' => $q->orderByRaw('CASE WHEN codigo_caja IS NULL THEN 1 ELSE 0 END')->orderBy('codigo_caja', $dir),
            default => $q->orderBy(self::ORDENES[$orden], $dir),
        };
    }

    /**
     * Datos de la ficha de consulta rápida: solo lo que ya está cargado, sin consultas extra
     * ni datos inventados. Compatibles en el mismo orden que el nombre, con sus códigos técnicos.
     *
     * @param  list<int>  $orden  ids de dispositivos en el orden del nombre
     * @param  array<int, array{moneda: string, precio: string, pesos: ?string}>|null  $costos  por proveedor (null = sin «inventario.costos»: no se envían)
     */
    private static function detalleDe(ArticuloInventario $a, array $orden, ?array $costos): array
    {
        $posicion = array_flip($orden);

        return [
            'codigo' => $a->codigo,
            'descripcion' => $a->descripcion,
            'compatibles' => $a->dispositivos
                ->sortBy(fn ($d) => $posicion[$d->id] ?? PHP_INT_MAX)
                ->map(fn ($d) => [
                    'id' => $d->id,
                    'marca' => $d->marca?->nombre,
                    'modelo' => $d->modelo,
                    'principal' => (bool) $d->pivot->principal,
                    // Solo códigos técnicos (nunca codenames), como la columna "Modelos técnicos".
                    'codigos' => $d->codigos
                        ->filter(fn ($c) => ($c->tipo ?? CodigosTecnicos::TIPO) === CodigosTecnicos::TIPO)
                        ->pluck('codigo')->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
                ])->values()->all(),
            'proveedores' => $a->proveedores
                ->sortByDesc(fn ($p) => (bool) $p->pivot->preferido)
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'nombre' => $p->nombre,
                    'preferido' => (bool) $p->pivot->preferido,
                    'referencia' => $p->pivot->referencia,
                    'observaciones' => $p->pivot->observaciones,
                    ...($costos !== null ? ['costo' => $costos[$p->id] ?? null] : []),
                ])->values()->all(),
        ];
    }

    /** Sin stock: 0 · Stock bajo: 1..mínimo · Disponible: más que el mínimo. */
    public static function estadoDe(ArticuloInventario $a): string
    {
        if ($a->stock === 0) {
            return 'sin_stock';
        }

        return $a->stock <= $a->stock_minimo ? 'bajo' : 'disponible';
    }

    /** Recuento abierto: 'pendiente' = sin contar (los que cubre algún recuento) o 'contado'. Sin recuento abierto, nada. */
    private static function filtrarRecuento(Builder $q, string $cual): void
    {
        $abiertos = Recuentos::abiertos();
        if ($abiertos === []) {
            $q->whereRaw('1 = 0');

            return;
        }
        $contados = RecuentoStockItem::query()->select('articulo_inventario_id')->whereIn('recuento_id', collect($abiertos)->map->id->values());
        if ($cual === 'contado') {
            $q->whereIn('id', $contados);

            return;
        }
        $q->whereNotIn('id', $contados)
            ->when(! isset($abiertos[Recuentos::GENERAL]), fn ($q) => $q->whereIn('categoria', array_keys($abiertos)));
    }
}
