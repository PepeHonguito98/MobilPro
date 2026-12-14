<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Estadisticas\Periodo;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Informes;
use App\Support\Finanzas\LibroFinanciero;
use App\Support\Finanzas\SeleccionCuentas;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Informes financieros (etapa 19F): resultado (desde la contabilidad) separado del flujo de
 * efectivo (desde la caja), deudas, caja por medio, márgenes, evolución mensual y
 * comparación con el período anterior. Informes de gestión: no son estados contables
 * certificados ni reemplazan la liquidación de impuestos (19G).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class InformeController extends Controller
{
    public function index(Request $request): Response
    {
        [$desde, $hasta] = Periodo::desdeRequest($request);
        // Cuentas marcadas para los gráficos (SeleccionCuentas): flujo, tabla y libro las respetan.
        $filtro = SeleccionCuentas::filtro($request->user());

        return Inertia::render('Finanzas/Informes', [
            'filtros' => ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d')],
            'informe' => Informes::periodo($desde, $hasta, $filtro),
            'anterior' => Informes::comparacion($desde, $hasta, $filtro),
            'evolucion' => Informes::evolucion($hasta, 12),
            'tabla_flujo' => LibroFinanciero::tablaFlujo($desde, $hasta, $filtro, now(CuentaCorriente::ZONA)->startOfDay()),
            'libro' => LibroFinanciero::libro($desde, $hasta, $filtro),
            'seleccion' => SeleccionCuentas::opciones($request->user()),
            // Etapa 21.5: esta pantalla solo lee. Si faltan asientos automáticos, el resultado
            // sale incompleto y se avisa (se generan al confirmar operaciones o con «Sincronizar»).
            'sin_sincronizar' => Contabilidad::pendientesDeSincronizar(),
            'fallo_sincronizacion' => Contabilidad::ultimoFallo(), // etapa 21.5
        ]);
    }
}
