<?php

namespace App\Http\Middleware;

use App\Support\Finanzas\Contabilidad;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Etapa 21.5: los asientos automáticos se generan después de una operación CONFIRMADA
 * (un pedido del panel que escribe y terminó sin errores), no al abrir Informes o
 * Contabilidad: las pantallas de consulta no modifican datos.
 *
 * La sincronización recorre las operaciones y crea solo los asientos que faltan (incluidas
 * transferencias, devoluciones, anulaciones y reversiones, que el conteo rápido de
 * pendientes no detecta).
 *
 * Corre dentro del alcance del modo simulación (va después de AplicarModoSimulacion), así
 * que lo hecho en la demo se asienta en la demo y lo real en la real. Es idempotente
 * (origen_clave único, con candado por base) y nunca hace fallar la operación del usuario:
 * si la sincronización falla, se informa en el log y queda pendiente para el botón
 * «Sincronizar» o el comando contabilidad:sincronizar.
 */
class SincronizarContabilidad
{
    public function handle(Request $request, Closure $next): Response
    {
        $respuesta = $next($request);

        if (self::corresponde($request, $respuesta)) {
            try {
                Contabilidad::sincronizarConCandado();
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $respuesta;
    }

    private static function corresponde(Request $request, Response $respuesta): bool
    {
        // Solo los módulos que mueven dinero (ventas, órdenes, caja, gastos, proveedores,
        // cuentas corrientes, contabilidad y el simulador, que opera con los mismos servicios).
        if ($request->isMethodSafe() || ! $request->is(
            'panel/ventas*', 'panel/ordenes*', 'panel/finanzas*', 'panel/contabilidad*', 'panel/proveedores*', 'panel/clientes*', 'panel/simulacion*', 'panel/avatar*',
            'panel/caja-del-dia*', 'panel/transferencias*', 'panel/orden-costos*',
        )) {
            return false;
        }
        if ($respuesta->getStatusCode() >= 400) {
            return false;
        }
        // Un «volver con errores» de validación no confirmó nada.
        $errores = $request->hasSession() ? $request->session()->get('errors') : null;

        return $errores === null || (method_exists($errores, 'any') && ! $errores->any());
    }
}
