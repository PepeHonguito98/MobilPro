<?php

namespace App\Http\Controllers;

use App\Models\CliniCarga;
use App\Models\RetiroCaja;
use App\Support\Clientes\AvisosIngreso;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\Entorno;
use App\Support\Esquema\AvisosIngreso as AvisosIngresoEsquema;
use App\Support\Esquema\Clini;
use App\Support\Esquema\EtapaBCaja;
use App\Support\Panel\PanelInicio;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Página de inicio del panel. Etapa 17C: un panel distinto según el rol (admin, socio,
 * vendedor, técnico y asistente), armado en PanelInicio con solo lo que el rol puede ver.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class PanelController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Panel/Inicio', [
            // Ej.: "Martes 1 de diciembre de 2026"
            'fecha' => Str::ucfirst(now(CuentaCorriente::ZONA)->translatedFormat('l j \d\e F \d\e Y')),
            'panel' => PanelInicio::para($request->user()),
            'demo' => Entorno::dePrueba(),
            // K1: entró lo que un cliente esperaba y falta avisarle (null sin permiso o sin la migración).
            'avisos_ingreso' => $request->user()->can('clientes.ver') && AvisosIngresoEsquema::migrada() ? AvisosIngreso::paraAvisar() : null,
            'puede_anotar_aviso' => $request->user()->can('clientes.editar') && AvisosIngresoEsquema::migrada(),
            // Retiros de caja a nombre del usuario sin rendir: aviso para cargar lo que compró.
            'retiros_por_rendir' => EtapaBCaja::migrada() ? RetiroCaja::query()->where('user_id', $request->user()->id)
                ->whereNull('rendido_at')->whereNull('anulado_at')->count() : 0,
            // Cargas de stock que leyó Clini para esta persona y todavía no confirmó.
            'clini_sin_confirmar' => $request->user()->can('clini.usar') && Clini::migrada()
                ? CliniCarga::query()->where('user_id', $request->user()->id)->where('estado', 'borrador')->orderByDesc('id')->pluck('id') : [],
        ]);
    }
}
