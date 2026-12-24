<?php

namespace App\Http\Controllers\Panel\Clientes;

use App\Http\Controllers\Controller;
use App\Http\Requests\MovimientoRequest;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Caja;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;

/**
 * Movimientos de cuenta corriente, desde la ficha del cliente. Solo se registran
 * (no hay edición ni borrado): los errores se corrigen con una reversión o un ajuste.
 * Las rutas usan scopeBindings(): un movimiento de otro cliente da 404.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ClienteMovimientoController extends Controller
{
    public function store(MovimientoRequest $request, Cliente $cliente): RedirectResponse
    {
        // Etapa 16A: el control de "cuentas.ajustar" está en MovimientoRequest::authorize().
        $datos = $request->validated();
        // Etapa 17A: un pago o una devolución de dinero quedan también en la caja, con su medio.
        // Créditos, cargos y ajustes no mueven dinero.
        $movimiento = DB::transaction(function () use ($cliente, $datos, $request) {
            $movimiento = CuentaCorriente::registrar($cliente, $datos, $request->user());
            if (in_array($movimiento->tipo, ['pago', 'devolucion'], true)) {
                Caja::registrar([
                    'tipo' => $movimiento->tipo === 'pago' ? 'cobro_cuenta' : 'devolucion_cuenta',
                    'importe' => $movimiento->getRawOriginal('importe'), 'medio' => $datos['medio'] ?? null,
                    'cuenta_financiera_id' => isset($datos['cuenta_financiera_id']) ? (int) $datos['cuenta_financiera_id'] : null, 'concepto' => $movimiento->concepto,
                    'observaciones' => $movimiento->observaciones, 'fecha' => $movimiento->fecha, 'origen' => $cliente,
                    'referencia' => $movimiento, 'cliente_movimiento_id' => $movimiento->id,
                ], $request->user());
            }

            return $movimiento;
        });

        return back()->with('success', ClienteMovimiento::textoTipo($movimiento->tipo).' registrado: '.Dinero::formatear($movimiento->getRawOriginal('importe')).'.');
    }

    public function revertir(Request $request, Cliente $cliente, ClienteMovimiento $movimiento): RedirectResponse
    {
        $datos = $request->validate(
            ['motivo' => ['required', 'string', 'min:5', 'max:2000']],
            ['motivo.required' => 'Explicá por qué se revierte el movimiento.'],
            ['motivo' => 'motivo'],
        );
        CuentaCorriente::revertir($cliente, $movimiento, trim($datos['motivo']), $request->user());

        return back()->with('success', "Movimiento #{$movimiento->id} revertido. El original queda en el historial.");
    }
}
