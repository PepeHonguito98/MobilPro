<?php

namespace App\Http\Controllers;

use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\ModoDemo;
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
            'demo' => ModoDemo::activo(),
        ]);
    }
}
