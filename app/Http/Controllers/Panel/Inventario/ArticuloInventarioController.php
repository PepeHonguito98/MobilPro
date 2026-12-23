<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Http\Requests\ArticuloInventarioRequest;
use App\Models\ArticuloInventario;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Support\Demo\FotosDemo;
use App\Support\Esquema\ArticuloFotos;
use App\Support\Esquema\CodigosCaja;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\StockProveedores;
use App\Support\Inventario\AltaArticulo;
use App\Support\Inventario\Cajas\AsignadorCodigos;
use App\Support\Inventario\Cajas\CodigoCaja;
use App\Support\Inventario\EliminarArticulo;
use App\Support\Inventario\FotosArticulo;
use App\Support\Inventario\NombreArticulo;
use App\Support\Inventario\ResumenCambios;
use App\Support\Inventario\RetornoInventario;
use App\Support\Inventario\StockPorProveedorFicha;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Alta y edición de artículos de inventario, con sus compatibilidades
 * (dispositivos) y proveedores (coste en USDT por proveedor).
 *
 * Marca y modelos se eligen del CATÁLOGO (etapa 8): marca_id, un modelo principal
 * de esa marca y los compatibles adicionales (de cualquier marca). El texto original
 * (`marca`/`modelo`) de los artículos migrados se muestra pero no se edita.
 *
 * Flujo de "volver": el listado manda su URL actual (filtros, búsqueda, página)
 * en el parámetro "volver". El formulario la reenvía al guardar y, al terminar,
 * se redirige ahí con un cartel de éxito que describe el cambio aplicado.
 * La URL se valida con RetornoInventario::seguro() (solo el listado de inventario).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ArticuloInventarioController extends Controller
{
    /** Formulario vacío para un artículo nuevo. */
    public function create(Request $request): Response
    {
        return Inertia::render('Inventario/Form', [
            'articulo' => null,
            'volver' => RetornoInventario::seguro($request->query('volver')),
            ...$this->opciones(),
        ]);
    }

    /** Crea el artículo y sus relaciones en una transacción; vuelve al listado de origen. */
    public function store(ArticuloInventarioRequest $request): RedirectResponse
    {
        // Fotos opcionales, elegidas antes de guardar.
        $fotos = ArticuloFotos::migrada() ? ($request->validate(FotosArticulo::reglas(false), FotosArticulo::mensajes())['fotos'] ?? []) : [];
        $articulo = DB::transaction(function () use ($request, $fotos) {
            $articulo = ArticuloInventario::create($this->datosArticulo($request));
            $this->guardarRelaciones($articulo, $request);
            AsignadorCodigos::asignarSiCorresponde($articulo);
            FotosArticulo::agregar($articulo, $fotos, $request->user());

            return $articulo;
        });

        return redirect(RetornoInventario::seguro($request->input('volver')))
            ->with('success', '«'.$this->nombre($articulo).'» creado.');
    }

    /** Formulario con los datos actuales del artículo. */
    public function edit(Request $request, ArticuloInventario $articulo): Response
    {
        $articulo->load(['marcaCatalogo', 'dispositivos.marca', 'proveedores']);
        $principal = $articulo->dispositivos->first(fn ($d) => (bool) $d->pivot->principal);
        $opcion = fn ($d) => ['id' => $d->id, 'marca' => $d->marca->nombre, 'modelo' => $d->modelo];

        return Inertia::render('Inventario/Form', [
            'foto' => FotosDemo::para('modulo', $articulo->marcaCatalogo?->nombre ?? (string) $articulo->marca, $articulo->id),
            'fotos' => FotosArticulo::deArticulos([$articulo->id])[$articulo->id] ?? [],
            'articulo' => [
                'id' => $articulo->id,
                'marca' => $articulo->marcaCatalogo ? ['id' => $articulo->marcaCatalogo->id, 'nombre' => $articulo->marcaCatalogo->nombre] : null,
                'principal' => $principal ? $opcion($principal) : null,
                // Texto con el que se cargó originalmente (solo los artículos migrados; no se edita).
                'texto_original' => trim($articulo->marca.' '.$articulo->modelo) ?: null,
                'descripcion' => $articulo->descripcion,
                'precio_venta' => (float) $articulo->precio_venta,
                'stock' => $articulo->stock,
                // Unidades de cada proveedor (el total es la suma); null sin la migración.
                'stock_proveedores' => StockPorProveedorFicha::renglones($articulo),
                'stock_minimo' => $articulo->stock_minimo,
                'en_camino' => $articulo->en_camino,
                'activo' => $articulo->activo,
                'con_marco' => $articulo->con_marco,
                'color' => $articulo->color,
                'calidad' => $articulo->calidad,
                'categoria' => $articulo->categoria ?? 'modulo',
                // Código de caja y base sugerida (prefijo y número del modelo); null sin la migración.
                'codigo_caja' => CodigosCaja::migrada() ? $articulo->codigo_caja : null,
                'caja_base' => CodigosCaja::migrada() ? AsignadorCodigos::base($articulo) : null,
                // Nombre propio de insumos, accesorios y otros (texto del artículo).
                'nombre' => ArticuloInventario::esLibre($articulo->categoria) ? (string) $articulo->modelo : null,
                // Compatibles adicionales (sin el principal), ordenados por marca y modelo (A2, A10, A13…).
                'dispositivos' => $articulo->dispositivos
                    ->reject(fn ($d) => (bool) $d->pivot->principal)
                    ->sortBy(fn ($d) => $d->marca->nombre.' '.$d->modelo, SORT_NATURAL | SORT_FLAG_CASE)
                    ->map($opcion)
                    ->values(),
                // Datos de la tabla intermedia articulo_proveedor (pivot).
                'proveedores' => $articulo->proveedores->map(fn ($p) => [
                    'proveedor_id' => $p->id,
                    'coste_usdt' => $p->pivot->coste_usdt !== null ? (float) $p->pivot->coste_usdt : null,
                    'referencia' => $p->pivot->referencia,
                    'observaciones' => $p->pivot->observaciones,
                    'preferido' => (bool) $p->pivot->preferido,
                ])->values(),
            ],
            'volver' => RetornoInventario::seguro($request->query('volver')),
            ...$this->opciones(),
        ]);
    }

    /**
     * Guarda los cambios y vuelve al listado de donde vino el usuario,
     * con un mensaje que dice qué se cambió (ver ResumenCambios).
     */
    public function update(ArticuloInventarioRequest $request, ArticuloInventario $articulo): RedirectResponse
    {
        // Valores anteriores, para poder mostrar "antes → después".
        $antes = $articulo->only(array_keys(ResumenCambios::ETIQUETAS));

        // Stock por proveedor (desde la ficha): el total sale de la suma de los renglones, no del campo «stock».
        $porProveedor = StockProveedores::migrada() && $request->has('stock_proveedores') ? $request->validated('stock_proveedores', []) : null;

        $stockAntes = (int) $articulo->stock;

        [$cambios, $dispositivos, $proveedores] = DB::transaction(function () use ($request, $articulo, $porProveedor, $stockAntes) {
            $datos = $this->datosArticulo($request);
            if ($porProveedor !== null) {
                unset($datos['stock']);
            }
            $articulo->update($datos);
            // getChanges() = solo los campos que realmente cambiaron (sin updated_at).
            $cambios = collect($articulo->getChanges())->except('updated_at')->all();
            $relaciones = $this->guardarRelaciones($articulo, $request);
            // Después de los proveedores: un proveedor recién agregado ya cuenta como del artículo.
            if ($porProveedor !== null && StockPorProveedorFicha::ajustar($articulo, $porProveedor, $request->user())) {
                $total = (int) ArticuloInventario::query()->whereKey($articulo->id)->value('stock');
                // Pasar unidades de un proveedor a otro no cambia el total: entonces no se informa como cambio de stock.
                if ($total !== $stockAntes) {
                    $cambios['stock'] = $total;
                }
            }
            AsignadorCodigos::asignarSiCorresponde($articulo);

            return [$cambios, ...$relaciones];
        });

        $mensaje = ResumenCambios::mensaje($this->nombre($articulo), $antes, $cambios, $dispositivos, $proveedores);

        return redirect(RetornoInventario::seguro($request->input('volver')))
            ->with('success', $mensaje);
    }

    /** Qué pasaría al eliminarlo (se borra o queda de baja), para la confirmación. */
    public function antesDeEliminar(ArticuloInventario $articulo): JsonResponse
    {
        return response()->json(EliminarArticulo::simular($articulo));
    }

    public function destroy(Request $request, ArticuloInventario $articulo): RedirectResponse
    {
        $mensaje = EliminarArticulo::eliminar($articulo, $request->user());

        return redirect(RetornoInventario::seguro($request->input('volver')))->with('success', $mensaje);
    }

    /** Solo los campos del artículo (sin relaciones ni "volver"). */
    private function datosArticulo(ArticuloInventarioRequest $request): array
    {
        return AltaArticulo::datos($request);
    }

    /** Nombre visible armado con el catálogo (el mismo del listado). */
    private function nombre(ArticuloInventario $articulo): string
    {
        $articulo->load(['marcaCatalogo', 'dispositivos.marca', 'dispositivos.codigos', 'proveedores']);

        return NombreArticulo::para($articulo)['texto'];
    }

    /**
     * Reemplaza compatibilidades y proveedores por los del formulario.
     * Devuelven qué hicieron (attached / detached / updated), que se usa para el mensaje de éxito.
     * guardarCompatibilidades() también mantiene la regla de dispositivos activos.
     *
     * @return array{0: array, 1: array} [resultado dispositivos, resultado proveedores]
     */
    private function guardarRelaciones(ArticuloInventario $articulo, ArticuloInventarioRequest $request): array
    {
        $principal = $request->validated('dispositivo_principal_id');
        $dispositivos = $articulo->guardarCompatibilidades(
            $principal !== null ? (int) $principal : null,
            $request->validated('dispositivos', []),
        );

        $proveedores = $articulo->proveedores()->sync(
            collect($request->validated('proveedores', []))
                ->mapWithKeys(fn ($p) => [$p['proveedor_id'] => [
                    'coste_usdt' => $p['coste_usdt'] ?? null,
                    'referencia' => $p['referencia'] ?? null,
                    'observaciones' => $p['observaciones'] ?? null,
                    'preferido' => (bool) ($p['preferido'] ?? false),
                ]])
                ->all()
        );

        return [$dispositivos, $proveedores];
    }

    /** Datos para los selects del formulario. */
    private function opciones(): array
    {
        return [
            // Marcas del catálogo: el selector filtra mientras se escribe (son pocas).
            'marcas' => Marca::orderBy('nombre')->get(['id', 'nombre']),
            'proveedores' => Proveedor::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre']),
            'calidades' => ArticuloInventario::CALIDADES,
            // Sin la migración no se ofrece la sección de fotos.
            'max_fotos' => ArticuloFotos::migrada() ? FotosArticulo::MAXIMO : null,
            // Complemento P01: sin la migración no se ofrece el selector.
            'categorias' => P01Complemento::migrada() ? ArticuloInventario::CATEGORIAS : null,
            'categorias_libres' => ArticuloInventario::CATEGORIAS_LIBRES,
            // Códigos de caja: null sin la migración (no se muestra el campo). Letras del sufijo para «Usar sugerido».
            'cajas' => CodigosCaja::migrada() ? ['letras_calidad' => CodigoCaja::LETRAS_CALIDAD, 'letra_marco' => CodigoCaja::LETRA_MARCO] : null,
        ];
    }
}
