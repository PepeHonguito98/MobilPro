<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Support\Demo\ModoDemo;
use App\Support\Estadisticas\Periodo;
use App\Support\Finanzas\Indicadores;
use App\Support\Finanzas\Rentabilidad;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/** Situación económica y rentabilidad (plan maestro económico, etapa 6). Solo lectura; exige «finanzas.costos». */
#[Middleware('auth')]
#[Middleware('verified')]
class RentabilidadController extends Controller
{
    public function index(Request $request): Response
    {
        [$desde, $hasta] = Periodo::desdeRequest($request);
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $d = $desde->format('Y-m-d');
        $h = $hasta->format('Y-m-d');

        return Inertia::render('Finanzas/Rentabilidad', [
            'filtros' => ['desde' => $d, 'hasta' => $h],
            'panel' => Rentabilidad::panel($d, $h),
            'rentabilidad' => Rentabilidad::resumen($ini, $fin),
            'demo' => ModoDemo::activo(),
        ]);
    }
}
