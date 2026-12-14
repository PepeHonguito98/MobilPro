<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\TransferenciaConfirmacion;
use App\Support\Finanzas\Transferencias;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/**
 * Transferencias que «llegan más tarde»: confirmar que llegaron o informar que no (revierte el pago).
 * Confirmar lo hace quien cobra ese tipo de operación (ventas.cobrar u ordenes.cobrar, según el origen); informar
 * que no llegó exige además cuentas.anular en la ruta, porque revierte un pago de la cuenta corriente.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class TransferenciaController extends Controller
{
    public function confirmar(Request $request, TransferenciaConfirmacion $transferencia): RedirectResponse
    {
        abort_unless(Transferencias::puedeConfirmar($transferencia, $request->user()), 403);
        Transferencias::confirmar($transferencia, $request->user());

        return back()->with('success', 'Transferencia confirmada: llegó a la cuenta.');
    }

    public function noLlego(Request $request, TransferenciaConfirmacion $transferencia): RedirectResponse
    {
        abort_unless(Transferencias::puedeConfirmar($transferencia, $request->user()), 403);
        $datos = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:255']], [
            'motivo.required' => 'Explicá qué pasó con la transferencia.', 'motivo.min' => 'Explicá qué pasó con la transferencia (mínimo 5 caracteres).',
        ]);
        Transferencias::noLlego($transferencia, $datos['motivo'], $request->user());

        return back()->with('success', 'Se revirtió el pago: la transferencia no llegó y el saldo vuelve a estar pendiente.');
    }
}
