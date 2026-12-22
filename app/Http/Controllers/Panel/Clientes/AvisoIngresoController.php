<?php

namespace App\Http\Controllers\Panel\Clientes;

use App\Http\Controllers\Controller;
use App\Models\AvisoIngreso;
use App\Models\Cliente;
use App\Support\Clientes\AvisosIngreso;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;

/** K1: «Avisarle cuando haya nuevo ingreso», desde la ficha del cliente o el Inicio. */
#[Middleware('auth')]
#[Middleware('verified')]
class AvisoIngresoController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'cliente_id' => ['required', 'integer', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            'tipo' => ['required', Rule::in(array_keys(AvisoIngreso::TIPOS))],
            'articulo_inventario_id' => ['nullable', 'integer', 'exists:articulos_inventario,id'],
            'dispositivo_id' => ['nullable', 'integer', 'exists:dispositivos,id'],
            'nota' => ['nullable', 'string', 'max:300'],
        ], ['cliente_id.required' => 'Elegí el cliente.', 'cliente_id.exists' => 'Elegí un cliente activo.']);
        $cliente = Cliente::query()->findOrFail($d['cliente_id']);
        AvisosIngreso::anotar($cliente, $d, $request->user());

        return back()->with('success', "Anotado: se avisa cuando entre lo que espera {$cliente->nombreCompleto()}.");
    }

    public function avisado(Request $request, AvisoIngreso $aviso): RedirectResponse
    {
        AvisosIngreso::marcarAvisado($aviso, $request->user());

        return back()->with('success', 'Marcado como avisado.');
    }

    public function cancelar(Request $request, AvisoIngreso $aviso): RedirectResponse
    {
        AvisosIngreso::cancelar($aviso, $request->user());

        return back()->with('success', 'Aviso de ingreso cancelado.');
    }
}
