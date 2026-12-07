<?php

namespace App\Http\Controllers\Panel\Operaciones;

use App\Http\Controllers\Controller;
use App\Support\Demo\ModoDemo;
use App\Support\Estadisticas\Periodo;
use App\Support\Estadisticas\Rendimiento;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Rendimiento del negocio (/panel/rendimiento, etapa 17E): panel general con series
 * reales (día, semana o mes), comparación con el período anterior de igual duración y
 * tablas de técnicos y vendedores. Para quien tiene «analisis.ver» (socio y admin).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class RendimientoController extends Controller
{
    public function index(Request $request): Response
    {
        [$desde, $hasta] = Periodo::desdeRequest($request);
        $agrupar = array_key_exists((string) $request->query('agrupar'), Rendimiento::AGRUPAR) ? (string) $request->query('agrupar')
            : ($desde->diffInDays($hasta) > 62 ? 'mes' : 'dia');
        [$antDesde, $antHasta] = Rendimiento::anterior($desde, $hasta);

        return Inertia::render('Rendimiento/Index', [
            'filtros' => ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d'), 'agrupar' => $agrupar],
            'anterior' => ['desde' => $antDesde->format('Y-m-d'), 'hasta' => $antHasta->format('Y-m-d'), 'totales' => Rendimiento::general($antDesde, $antHasta, $agrupar)['totales']],
            'actual' => Rendimiento::general($desde, $hasta, $agrupar),
            'tecnicos' => Rendimiento::tecnicos($desde, $hasta),
            'vendedores' => Rendimiento::vendedores($desde, $hasta),
            'agrupaciones' => Rendimiento::AGRUPAR,
            'demo' => ModoDemo::activo(),
        ]);
    }
}
