<?php

namespace App\Http\Controllers\Panel\Estadisticas;

use App\Http\Controllers\Controller;
use App\Models\TipoTrabajo;
use App\Support\Demo\Entorno;
use App\Support\Estadisticas\EstadisticasPersonas;
use App\Support\Estadisticas\Periodo;
use App\Support\Estadisticas\Rendimiento;
use App\Support\Permisos\Permisos;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Estadísticas del equipo: compara lo que hizo cada empleado. La ve todo usuario con rol (decisión del propietario); los
 * importes, solo quien tiene «analisis.ver» (se quitan en el servidor).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class EquipoController extends Controller
{
    public function index(Request $request): Response
    {
        $u = $request->user();
        abort_if(Permisos::rol($u) === null, 403, 'Las estadísticas del equipo son para quienes trabajan en el local.');
        [$desde, $hasta] = Periodo::desdeRequest($request);
        $agrupar = array_key_exists((string) $request->query('agrupar'), Rendimiento::AGRUPAR) ? (string) $request->query('agrupar')
            : ($desde->diffInDays($hasta) > 62 ? 'mes' : ($desde->diffInDays($hasta) > 20 ? 'semana' : 'dia'));
        $importes = $u->can('analisis.ver');
        [$antD, $antH] = Rendimiento::anterior($desde, $hasta);

        return Inertia::render('Estadisticas/Equipo', [
            'filtros' => ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d'), 'agrupar' => $agrupar],
            'anterior' => ['desde' => $antD->format('d/m/Y'), 'hasta' => $antH->format('d/m/Y')],
            'agrupaciones' => Rendimiento::AGRUPAR,
            'indicadores' => collect(EstadisticasPersonas::INDICADORES)->reject(fn ($i) => $i[2] && ! $importes)
                ->map(fn ($i) => ['nombre' => $i[0], 'grupo' => $i[1], 'importe' => $i[2]])->all(),
            'importes' => $importes,
            'yo' => $u->id,
            'tipos_trabajo' => TipoTrabajo::query()->where('activo', true)->orderBy('orden')->pluck('nombre')->all(),
            'datos' => EstadisticasPersonas::equipo($desde, $hasta, $agrupar, $u, $importes),
            'demo' => Entorno::dePrueba(),
        ]);
    }
}
