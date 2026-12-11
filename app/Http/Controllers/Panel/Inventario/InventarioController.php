<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Models\Marca;
use App\Support\Catalogo\Normalizador;
use App\Support\Demo\FotosDemo;
use App\Support\Esquema\P01Complemento;
use App\Support\Inventario\ClasificacionInventario;
use App\Support\Inventario\CodigosTecnicos;
use App\Support\Inventario\ColumnasInventario;
use App\Support\Inventario\NombreArticulo;
use App\Support\Inventario\PaginacionInventario;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Listado de inventario (/panel/inventario).
 *
 * Toda la lógica (búsqueda, filtros, orden, paginación y estado del stock)
 * vive aquí, en Laravel. React solo muestra lo que recibe.
 * Los filtros llegan como parámetros de la URL, por ejemplo:
 *   /panel/inventario?buscar=a10&marca=Samsung&estado=bajo&orden=precio&dir=desc&por_pagina=25
 *
 * Marca y modelos salen de las RELACIONES con el catálogo (etapa 8):
 * - filtro de marca: artículos de esa marca (marca_id) o con algún compatible de esa marca;
 * - orden "marca": nombre de la marca del catálogo; orden "modelo": modelo principal;
 * - búsqueda: marca del catálogo, modelo comercial o código técnico de CUALQUIER
 *   compatible (si se busca un modelo secundario, el artículo aparece igual).
 *
 * Cada fila trae:
 * - nombre: armado con la marca y el modelo comercial del catálogo (NombreArticulo);
 * - codigos_tecnicos: columna "Modelos técnicos" (CodigosTecnicos);
 * - calidad / marco / color / proveedor como columnas opcionales.
 * Las columnas visibles de cada usuario llegan en `columnas` (ColumnasInventario).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class InventarioController extends Controller
{
    /** Columnas por las que se puede ordenar (marca y modelo salen del catálogo, ver ordenar()). */
    private const ORDENES = [
        'marca' => 'marca',
        'modelo' => 'modelo',
        'precio' => 'precio_venta',
        'stock' => 'stock',
    ];

    public function index(Request $request): Response
    {
        // Etapa 16B: sin "inventario.precios" no se envía el precio ni se ordena por él.
        $verPrecios = DatosEconomicos::mostrarPrecios($request->user());
        $conCategoria = P01Complemento::migrada();
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            'marca' => (string) $request->query('marca', ''),
            'estado' => (string) $request->query('estado', ''),
            // Complemento P01: módulos, hojas de glass, baterías, subplacas o tapas ('' = todas).
            'categoria' => $conCategoria && array_key_exists((string) $request->query('categoria'), ArticuloInventario::CATEGORIAS) ? (string) $request->query('categoria') : '',
            // Clasificación comercial (Repuestos, Insumos, Accesorios, Otros); «repuestos» por defecto.
            'clasificacion' => '',
            // 'sin' = artículos que todavía no tienen compatibilidades (pendientes de revisión).
            'compatibilidad' => $request->query('compatibilidad') === 'sin' ? 'sin' : '',
            'orden' => array_key_exists((string) $request->query('orden'), self::ORDENES) && ($verPrecios || $request->query('orden') !== 'precio') ? $request->query('orden') : 'marca',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            // 50 por defecto; si el usuario eligió otra cantidad, la suya (PaginacionInventario).
            'por_pagina' => PaginacionInventario::resolver($request->user(), $request->query('por_pagina')),
        ];
        $filtros['clasificacion'] = ClasificacionInventario::resolver($request->query('clasificacion'), $filtros['categoria']);

        $articulos = ArticuloInventario::query()
            ->select(['id', 'marca_id', 'marca', 'modelo', 'codigo', 'descripcion', 'precio_venta', 'stock', 'stock_minimo', 'en_camino', 'con_marco', 'color', 'calidad',
                ...($conCategoria ? ['categoria'] : [])])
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
            ->when($filtros['buscar'] !== '', function ($q) use ($filtros) {
                $texto = Normalizador::contiene($filtros['buscar']);
                $q->where(fn ($q) => $q
                    ->whereHas('marcaCatalogo', fn ($m) => $m->whereRaw('LOWER(nombre) LIKE ? ESCAPE \'!\'', [$texto]))
                    ->orWhereRaw('LOWER(marca) LIKE ? ESCAPE \'!\'', [$texto])
                    ->orWhereRaw('LOWER(modelo) LIKE ? ESCAPE \'!\'', [$texto])
                    ->orWhereRaw('LOWER(color) LIKE ? ESCAPE \'!\'', [$texto])
                    ->orWhereRaw('LOWER(calidad) LIKE ? ESCAPE \'!\'', [$texto])
                    ->orWhereHas('dispositivos', fn ($d) => $d->buscar($filtros['buscar']))
                    // Marca + modelo comercial juntos ("samsung a20"), en el catálogo o en el texto original.
                    ->orWhereHas('dispositivos', fn ($d) => $d->whereHas('marca', fn ($m) => $m
                        ->whereRaw("LOWER(marcas.nombre || ' ' || dispositivos.modelo) LIKE ? ESCAPE '!'", [$texto])))
                    ->orWhereRaw("LOWER(COALESCE(marca, '') || ' ' || COALESCE(modelo, '')) LIKE ? ESCAPE '!'", [$texto]));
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
            // Reglas de stock (mismas que estadoDe()).
            ->when($filtros['estado'] === 'sin_stock', fn ($q) => $q->where('stock', 0))
            ->when($filtros['estado'] === 'bajo', fn ($q) => $q->where('stock', '>', 0)->whereColumn('stock', '<=', 'stock_minimo'))
            ->when($filtros['estado'] === 'disponible', fn ($q) => $q->whereColumn('stock', '>', 'stock_minimo'))
            // Con búsqueda: primero por modelo comercial, después por código técnico (ver relevancia()).
            ->when($filtros['buscar'] !== '', fn ($q) => $this->relevancia($q, $filtros['buscar']))
            ->tap(fn ($q) => $this->ordenar($q, $filtros['orden'], $filtros['dir']))
            ->orderBy('id') // orden estable entre páginas
            ->paginate($filtros['por_pagina'])
            ->withQueryString()
            ->through(function (ArticuloInventario $a) use ($filtros, $verPrecios, $conCategoria) {
                $nombre = NombreArticulo::para($a, $filtros['buscar']);

                return [
                    'id' => $a->id,
                    'marca' => $a->marcaCatalogo?->nombre ?? (string) $a->marca,
                    'modelo' => (string) $a->modelo, // texto original (solo informativo)
                    'nombre' => $nombre,
                    // Mismo orden que los modelos del nombre (el buscado primero).
                    'codigos_tecnicos' => CodigosTecnicos::de($a, array_column($nombre['compatibles'], 'id')),
                    'precio' => $verPrecios ? (float) $a->precio_venta : null,
                    'stock' => $a->stock,
                    'stock_minimo' => $a->stock_minimo,
                    'en_camino' => $a->en_camino,
                    'estado' => $this->estadoDe($a),
                    'proveedor' => $nombre['proveedor'],
                    'calidad' => $a->calidad,
                    'categoria' => $conCategoria ? ($a->categoria ?? 'modulo') : null,
                    'con_marco' => (bool) $a->con_marco,
                    'color' => $a->color,
                    // Ficha del artículo (ventana que se abre al tocar el nombre). Solo lectura.
                    'detalle' => $this->detalleDe($a, array_column($nombre['compatibles'], 'id')),
                    // Etapa 14: foto ilustrativa, solo en la demo (null en la base real).
                    'foto' => FotosDemo::para('modulo', $a->marcaCatalogo?->nombre ?? (string) $a->marca, $a->id),
                ];
            });

        return Inertia::render('Inventario/Index', [
            'articulos' => $articulos,
            // Marcas del catálogo que tienen artículos o compatibles en el inventario.
            'marcas' => Marca::query()
                ->where(fn ($q) => $q->whereHas('articulos')->orWhereHas('dispositivos', fn ($d) => $d->has('articulos')))
                ->pluck('nombre')
                ->merge(ArticuloInventario::whereNull('marca_id')->whereNotNull('marca')->distinct()->pluck('marca'))
                ->unique()->sort()->values(),
            'filtros' => $filtros,
            // Complemento P01: null sin la migración (no se muestra el filtro).
            // Subcategorías de la clasificación elegida (solo Repuestos tiene varias).
            'categorias' => $conCategoria
                ? array_intersect_key(ArticuloInventario::CATEGORIAS, array_flip(ArticuloInventario::CLASIFICACIONES[$filtros['clasificacion']]['categorias']))
                : null,
            // Barra Repuestos · Equipos · Insumos · Accesorios · Otros, con cantidades.
            'clasificaciones' => ClasificacionInventario::resumen(),
            // Menú "Columnas visibles": todas las disponibles y las que eligió este usuario.
            'columnas' => (fn (array $c) => $verPrecios ? $c : DatosEconomicos::sinColumna($c, 'precio'))([
                'disponibles' => collect(ColumnasInventario::COLUMNAS)
                    ->map(fn ($titulo, $clave) => ['clave' => $clave, 'titulo' => $titulo])->values(),
                'obligatoria' => ColumnasInventario::OBLIGATORIA,
                'visibles' => ColumnasInventario::de($request->user()),
            ]),
            'ver_precios' => $verPrecios,
        ]);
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
    private function relevancia($q, string $buscar): void
    {
        $like = Normalizador::contiene(trim($buscar));
        $compatibles = 'SELECT 1 FROM articulo_dispositivo ad JOIN dispositivos d ON d.id = ad.dispositivo_id';
        $deEste = 'ad.articulo_inventario_id = articulos_inventario.id';

        $q->orderByRaw(
            "CASE
                WHEN EXISTS ({$compatibles} WHERE {$deEste} AND LOWER(d.modelo) LIKE ? ESCAPE '!') THEN 0
                WHEN EXISTS ({$compatibles} JOIN marcas m ON m.id = d.marca_id WHERE {$deEste} AND LOWER(m.nombre || ' ' || d.modelo) LIKE ? ESCAPE '!')
                    OR LOWER(COALESCE(articulos_inventario.modelo, '')) LIKE ? ESCAPE '!'
                    OR LOWER(COALESCE(articulos_inventario.marca, '') || ' ' || COALESCE(articulos_inventario.modelo, '')) LIKE ? ESCAPE '!' THEN 1
                WHEN EXISTS ({$compatibles} JOIN dispositivo_codigos c ON c.dispositivo_id = d.id WHERE {$deEste} AND LOWER(c.codigo) LIKE ? ESCAPE '!') THEN 2
                ELSE 3
            END",
            [$like, $like, $like, $like, $like],
        );
    }

    /**
     * Orden por marca (nombre en `marcas`) o modelo (modelo comercial del principal);
     * el texto original desempata y ordena los artículos que todavía no tienen relaciones.
     */
    private function ordenar($q, string $orden, string $dir): void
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
            default => $q->orderBy(self::ORDENES[$orden], $dir),
        };
    }

    /**
     * Datos de la ficha de consulta rápida: solo lo que ya está cargado, sin consultas extra
     * ni datos inventados. Compatibles en el mismo orden que el nombre, con sus códigos técnicos.
     *
     * @param  list<int>  $orden  ids de dispositivos en el orden del nombre
     */
    private function detalleDe(ArticuloInventario $a, array $orden): array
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
                    'nombre' => $p->nombre,
                    'preferido' => (bool) $p->pivot->preferido,
                    'referencia' => $p->pivot->referencia,
                    'observaciones' => $p->pivot->observaciones,
                ])->values()->all(),
        ];
    }

    /** Sin stock: 0 · Stock bajo: 1..mínimo · Disponible: más que el mínimo. */
    private function estadoDe(ArticuloInventario $a): string
    {
        if ($a->stock === 0) {
            return 'sin_stock';
        }

        return $a->stock <= $a->stock_minimo ? 'bajo' : 'disponible';
    }
}
