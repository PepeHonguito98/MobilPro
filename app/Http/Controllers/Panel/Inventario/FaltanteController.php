<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Models\Faltante;
use App\Support\Demo\Entorno;
use App\Support\Esquema\GarantiasProveedor as GarantiasEsquema;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Inventario\Faltantes;
use App\Support\Inventario\GarantiasProveedor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Faltantes para pedir a cada proveedor. Ve y anota quien ve el inventario; pedir, recibir y descartar, «faltantes.gestionar». */
#[Middleware('auth')]
#[Middleware('verified')]
class FaltanteController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Inventario/Faltantes', [
            'disponible' => MejorasOrdenes::migrada(),
            ...(MejorasOrdenes::migrada() ? Faltantes::paraMostrar() : ['abiertos' => [], 'cerrados' => [], 'sugeridos' => [], 'proveedores' => []]),
            'demo' => Entorno::dePrueba(),
            // D2: repuestos para devolver al proveedor por garantía.
            'garantias' => GarantiasProveedor::paraMostrar(),
            'garantias_disponible' => GarantiasEsquema::migrada(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'articulo_inventario_id' => ['nullable', 'integer', 'exists:articulos_inventario,id'],
            'descripcion' => ['nullable', 'required_without:articulo_inventario_id', 'string', 'min:2', 'max:200'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:10000'],
            'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id'],
            'nota' => ['nullable', 'string', 'max:500'],
        ], ['descripcion.required_without' => 'Elegí un artículo o escribí qué falta.']);
        Faltantes::agregar($d, $request->user());

        return back()->with('success', 'Faltante agregado a la lista.');
    }

    public function update(Request $request, Faltante $faltante): RedirectResponse
    {
        Faltantes::editar($faltante, $request->validate([
            'cantidad' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
            'proveedor_id' => ['sometimes', 'nullable', 'integer', 'exists:proveedores,id'],
            'nota' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]));

        return back();
    }

    public function marcar(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'estado' => ['required', Rule::in(array_keys(Faltante::ESTADOS))],
        ]);
        $n = Faltantes::marcar($d['ids'], $d['estado'], $request->user());

        return back()->with('success', ($n === 1 ? '1 faltante' : "{$n} faltantes").': '.Faltante::ESTADOS[$d['estado']].'.');
    }

    public function destroy(Request $request, Faltante $faltante): RedirectResponse
    {
        Faltantes::eliminar($faltante, $request->user());

        return back()->with('success', 'Faltante eliminado de la lista.');
    }
}
