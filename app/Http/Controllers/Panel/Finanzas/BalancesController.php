<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\Entorno;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Estadisticas\Periodo;
use App\Support\Finanzas\Balances;
use App\Support\Finanzas\SeleccionCuentas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/** Balances, cierre de ejercicio y flujo proyectado (plan maestro económico, etapa 5). */
#[Middleware('auth')]
#[Middleware('verified')]
class BalancesController extends Controller
{
    public function index(Request $request): Response
    {
        $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
        $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('hasta')) ? (string) $request->query('hasta') : $hoy;
        $cierre = Balances::ultimoCierre();
        // Tendencia del saldo y saldo por cuenta, de las cuentas marcadas (este mes por defecto). Usa t_desde y t_hasta:
        // "hasta" ya es la fecha de la situación patrimonial.
        [$desde, $hastaTendencia] = Periodo::desdeRequest(Request::create('', 'GET', ['desde' => $request->query('t_desde'), 'hasta' => $request->query('t_hasta')]));
        $cuentas = SeleccionCuentas::opciones($request->user());

        return Inertia::render('Finanzas/Balances', [
            'hasta' => $hasta,
            'hoy' => $hoy,
            'situacion' => Balances::situacion($hasta),
            'flujo' => Balances::flujoProyectado(),
            'tendencia' => Etapa1Tesoreria::migrada()
                ? Balances::tendencia($desde, $hastaTendencia, SeleccionCuentas::filtro($request->user()), $cuentas, now(CuentaCorriente::ZONA)) : null,
            'seleccion' => $cuentas,
            'filtros_tendencia' => ['desde' => $desde->format('Y-m-d'), 'hasta' => $hastaTendencia->format('Y-m-d')],
            'ultimo_cierre' => $cierre ? ['numero' => $cierre->numero, 'fecha' => $cierre->fecha->format('d/m/Y')] : null,
            'demo' => Entorno::dePrueba(),
        ]);
    }

    public function cerrar(Request $request): RedirectResponse
    {
        $d = $request->validate(['fecha' => ['required', 'date_format:Y-m-d'], 'observaciones' => ['nullable', 'string', 'max:500'], 'confirmo' => ['accepted']],
            ['confirmo.accepted' => 'Confirmá que entendés que el cierre se registra como un asiento.']);
        Balances::cerrarEjercicio($d['fecha'], $request->user(), $d['observaciones'] ?? null);

        return back()->with('success', 'Ejercicio cerrado.');
    }
}
