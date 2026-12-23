<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Support\Esquema\CodigosCaja;
use App\Support\Esquema\P01Complemento;
use App\Support\Inventario\ClasificacionInventario;
use App\Support\Inventario\CodigosTecnicos;
use App\Support\Inventario\ColumnasInventario;
use App\Support\Inventario\ExportacionInventario;
use App\Support\Inventario\ListadoInventario;
use App\Support\Inventario\NombreArticulo;
use App\Support\Inventario\PaginacionInventario;
use App\Support\Inventario\Planilla\Sincronizador;
use App\Support\Inventario\Recuentos;
use App\Support\Inventario\ValoresArticulo;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as Descarga;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Str;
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
    public function index(Request $request): Response
    {
        // Etapa 16B: sin "inventario.precios" no se envía el precio ni se ordena por él.
        $verPrecios = DatosEconomicos::mostrarPrecios($request->user());
        $verCostos = DatosEconomicos::mostrarCostos($request->user());
        // Modo edición (precio y costo con doble clic): «inventario.valores».
        $editaValores = (bool) $request->user()?->can('inventario.valores');
        $conCategoria = P01Complemento::migrada();
        $filtros = self::filtrosDesde($request, $verPrecios);

        ['articulos' => $articulos, 'totales' => $totales] = ListadoInventario::para($filtros, $request->user());

        $planilla = $request->user()?->can('inventario.editar') ? Sincronizador::resumen() : null;
        if ($planilla !== null && $planilla['encendida']) {
            defer(fn () => Sincronizador::reanudar()); // si se reinició la PC, la actualización automática vuelve a arrancar
        }

        return Inertia::render('Inventario/Index', [
            'articulos' => $articulos,
            // Marcas del catálogo que tienen artículos o compatibles en el inventario.
            'marcas' => Marca::query()
                ->where(fn ($q) => $q->whereHas('articulos')->orWhereHas('dispositivos', fn ($d) => $d->has('articulos')))
                ->pluck('nombre')
                ->merge(ArticuloInventario::whereNull('marca_id')->whereNotNull('marca')->distinct()->pluck('marca'))
                ->unique()->sort()->values(),
            'filtros' => $filtros,
            // Proveedores que tienen artículos cargados (filtro «Proveedor»).
            'proveedores' => Proveedor::query()->whereHas('articulos')->orderBy('nombre')->get(['id', 'nombre']),
            // Complemento P01: null sin la migración (no se muestra el filtro).
            // Subcategorías de la clasificación elegida (solo Repuestos tiene varias).
            'categorias' => $conCategoria
                ? array_intersect_key(ArticuloInventario::CATEGORIAS, array_flip(ArticuloInventario::CLASIFICACIONES[$filtros['clasificacion']]['categorias']))
                : null,
            // Barra Repuestos · Equipos · Insumos · Accesorios · Otros, con cantidades.
            'clasificaciones' => ClasificacionInventario::resumen(),
            // Menú "Columnas visibles": todas las disponibles y las que eligió este usuario.
            // Costo y ganancia: con «inventario.costos» siempre visibles (fijas); sin ella, bloqueadas en el menú y nunca visibles.
            'columnas' => (fn (array $c) => $verPrecios ? $c : DatosEconomicos::sinColumna($c, 'precio'))([
                'disponibles' => ColumnasInventario::disponibles($verCostos),
                'obligatoria' => ColumnasInventario::OBLIGATORIA,
                'visibles' => ColumnasInventario::visibles($request->user(), $verCostos),
            ]),
            'ver_precios' => $verPrecios,
            // Códigos de caja: columna, orden y etiquetas (sin la migración no se muestran).
            'cajas' => CodigosCaja::migrada() ? [
                'etiquetas' => $request->user()?->can('inventario.editar') ? route('panel.inventario.etiquetas') : null,
            ] : null,
            'puede_valores' => $editaValores && $verPrecios && $verCostos,
            // Contar stock en el Modo edición (vendedor, socio y Programador), con un recuento abierto.
            'puede_contar' => (bool) $request->user()?->can('inventario.contar'),
            'totales' => $totales,
            // Planillas de Google para clientes: enlaces y estado (null sin configurar, en la demo o sin «inventario.editar»).
            'planilla' => $planilla,
            // Recuentos de stock abiertos (banda arriba de la tabla). El nuevo es siempre general.
            'recuentos' => Recuentos::disponible() ? [
                'abiertos' => collect(Recuentos::abiertos())->map(fn ($r) => ['id' => $r->id, 'categoria' => $r->categoria,
                    'nombre' => Recuentos::nombre($r->categoria)] + Recuentos::resumen($r))->values(),
            ] : null,
        ]);
    }

    /**
     * Filtros del listado leídos de la URL y validados (los usan la tabla y la exportación).
     *
     * @return array<string, mixed>
     */
    private static function filtrosDesde(Request $request, bool $verPrecios): array
    {
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            'marca' => (string) $request->query('marca', ''),
            'estado' => (string) $request->query('estado', ''),
            // Recuento abierto: solo los sin contar (rojo) o los contados (verde); '' = todos.
            'recuento' => in_array($request->query('recuento'), ['pendiente', 'contado'], true) ? (string) $request->query('recuento') : '',
            // Complemento P01: módulos, hojas de glass, baterías, subplacas o tapas ('' = todas).
            'categoria' => P01Complemento::migrada() && array_key_exists((string) $request->query('categoria'), ArticuloInventario::CATEGORIAS) ? (string) $request->query('categoria') : '',
            // Clasificación comercial (Repuestos, Insumos, Accesorios, Otros); «repuestos» por defecto.
            'clasificacion' => '',
            // 'sin' = artículos que todavía no tienen compatibilidades (pendientes de revisión).
            // Proveedor (id) cargado en el artículo, preferido o no; '' = todos. Un id inexistente se ignora.
            'proveedor' => ctype_digit((string) $request->query('proveedor')) && Proveedor::whereKey((int) $request->query('proveedor'))->exists()
                ? (string) (int) $request->query('proveedor') : '',
            'compatibilidad' => $request->query('compatibilidad') === 'sin' ? 'sin' : '',
            'orden' => array_key_exists((string) $request->query('orden'), ListadoInventario::ORDENES) && ($verPrecios || $request->query('orden') !== 'precio')
                && (CodigosCaja::migrada() || $request->query('orden') !== 'caja') ? $request->query('orden') : 'marca',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
            // 50 por defecto; si el usuario eligió otra cantidad, la suya (PaginacionInventario).
            'por_pagina' => PaginacionInventario::resolver($request->user(), $request->query('por_pagina')),
        ];
        $filtros['clasificacion'] = ClasificacionInventario::resolver($request->query('clasificacion'), $filtros['categoria']);

        return $filtros;
    }

    /**
     * Imprimir (o guardar como PDF) o descargar en CSV todo lo filtrado, con las columnas visibles de quien lo pide.
     * Precios y costos salen con las mismas reglas que la tabla (DatosEconomicos).
     */
    public function exportar(Request $request): Response|Descarga|RedirectResponse
    {
        $formato = $request->query('formato') === 'csv' ? 'csv' : 'imprimir';
        $filtros = self::filtrosDesde($request, DatosEconomicos::mostrarPrecios($request->user()));
        $datos = ExportacionInventario::armar($filtros, $request->user());
        if ($datos === null) {
            return back()->with('error', 'Son más de '.ExportacionInventario::TOPE.' artículos: agregá algún filtro para exportar.');
        }
        $proveedor = $filtros['proveedor'] !== '' ? Proveedor::find((int) $filtros['proveedor'])?->nombre : null;
        $datos['aplicados'] = ExportacionInventario::filtrosAplicados($filtros, $proveedor);

        if ($formato === 'csv') {
            $nombre = 'inventario-'.$filtros['clasificacion'].($proveedor ? '-'.Str::slug($proveedor) : '').'-'.now()->format('Ymd').'.csv';

            return response(ExportacionInventario::csv($datos), 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$nombre.'"',
            ]);
        }

        return Inertia::render('Inventario/Imprimir', $datos + ['generado' => now()->format('d/m/Y H:i')]);
    }

    /** Modo edición: guarda el precio de venta o el costo de un artículo y devuelve sus valores actualizados. */
    public function valores(Request $request, ArticuloInventario $articulo): JsonResponse
    {
        $datos = $request->validate(['campo' => ['required', 'in:precio,costo'], 'valor' => ['required']], ['valor.required' => 'Escribí un valor.']);
        $datos['campo'] === 'precio'
            ? ValoresArticulo::precio($articulo, $datos['valor'], $request->user())
            : ValoresArticulo::costo($articulo, $datos['valor'], $request->user());

        return response()->json(ValoresArticulo::edicion([$articulo->id])[$articulo->id]);
    }

    /** Ficha del producto: elige el proveedor del que sale el costo. */
    public function proveedor(Request $request, ArticuloInventario $articulo): RedirectResponse
    {
        $datos = $request->validate(['proveedor_id' => ['required', 'integer']], ['proveedor_id.*' => 'Elegí un proveedor.']);
        $nombre = ValoresArticulo::elegirProveedor($articulo, (int) $datos['proveedor_id'], $request->user());

        return back()->with('success', "Proveedor elegido: {$nombre}.");
    }

    /** Agrega cualquier proveedor del registro al artículo, con su precio opcional. */
    public function agregarProveedor(Request $request, ArticuloInventario $articulo): RedirectResponse
    {
        $datos = $request->validate(['proveedor_id' => ['required', 'integer'], 'precio' => ['nullable', 'string', 'max:20']], ['proveedor_id.*' => 'Elegí un proveedor.']);
        $nombre = ValoresArticulo::agregarProveedor($articulo, (int) $datos['proveedor_id'], $datos['precio'] ?? null, $request->user());

        return back()->with('success', "Proveedor agregado: {$nombre}.");
    }

    /** Precio de venta del artículo con uno de sus proveedores («inventario.valores»). */
    public function precioProveedor(Request $request, ArticuloInventario $articulo): RedirectResponse
    {
        $datos = $request->validate(['proveedor_id' => ['required', 'integer'], 'precio' => ['required', 'string', 'max:20']],
            ['proveedor_id.*' => 'Elegí un proveedor.', 'precio.required' => 'Escribí el precio.']);
        ValoresArticulo::precioProveedor($articulo, (int) $datos['proveedor_id'], $datos['precio'], $request->user());

        return back()->with('success', 'Precio guardado.');
    }

    /** Pasa unidades de un proveedor a otro del mismo artículo (vacío = «Sin proveedor»), con motivo. */
    public function pasarStock(Request $request, ArticuloInventario $articulo): RedirectResponse
    {
        $datos = $request->validate([
            'de' => ['nullable', 'integer'], 'a' => ['nullable', 'integer'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:100000'], 'motivo' => ['required', 'string', 'max:200'],
        ], ['cantidad.*' => 'Indicá cuántas unidades pasan.', 'motivo.required' => 'Indicá el motivo.']);
        ValoresArticulo::pasarStock($articulo, $datos['de'] ?? null, $datos['a'] ?? null, (int) $datos['cantidad'], $datos['motivo'], $request->user());

        return back()->with('success', 'Stock pasado de proveedor.');
    }
}
