<?php

namespace App\Http\Controllers\Panel\Inventario;

use App\Http\Controllers\Controller;
use App\Models\GarantiaProveedor;
use App\Support\Inventario\GarantiasProveedor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;

/** D2: repuestos que se devuelven al proveedor por garantía (se ven en Faltantes). */
#[Middleware('auth')]
#[Middleware('verified')]
class GarantiaProveedorController extends Controller
{
    /** Desde el inventario: el repuesto sale del stock. */
    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'articulo_inventario_id' => ['required', 'integer', 'exists:articulos_inventario,id'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:10000'],
            'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id'],
            'motivo' => ['required', 'string', 'min:3', 'max:300'],
        ], ['articulo_inventario_id.required' => 'Elegí el repuesto del inventario.', 'motivo.required' => 'Contá qué falla tiene.']);
        GarantiasProveedor::desdeInventario($d, $request->user());

        return back()->with('success', 'Repuesto apartado para devolver al proveedor: salió del stock.');
    }

    /** Respuesta del proveedor: repone, nota de crédito o rechaza. */
    public function resolver(Request $request, GarantiaProveedor $garantia): RedirectResponse
    {
        $d = $request->validate([
            'resultado' => ['required', Rule::in(['repuesto', 'nota_credito', 'rechazado'])],
            'resolucion' => ['nullable', 'string', 'max:300'],
            'importe' => ['nullable', 'string', 'max:20'],
        ]);
        GarantiasProveedor::resolver($garantia, $d, $request->user());

        return back()->with('success', match ($d['resultado']) {
            'repuesto' => 'El proveedor lo repuso: volvió al stock.',
            'nota_credito' => 'Nota de crédito registrada: bajó la deuda con el proveedor.',
            default => 'Garantía rechazada: queda como pérdida.',
        });
    }
}
