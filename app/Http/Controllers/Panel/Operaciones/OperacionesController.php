<?php

namespace App\Http\Controllers\Panel\Operaciones;

use App\Http\Controllers\Controller;
use App\Models\Actividad;
use App\Support\Actividad\CentroOperaciones;
use App\Support\Actividad\Presencia;
use App\Support\Demo\ModoDemo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Centro de operaciones (etapa 14): usuarios conectados, actividad en vivo y alertas.
 * La página se actualiza sola con /novedades (sin recargar); el historial se consulta
 * con /historial.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class OperacionesController extends Controller
{
    public function index(Request $request): Response
    {
        $usuario = $request->user();

        return Inertia::render('Operaciones/Index', [
            'eventos' => CentroOperaciones::eventos($usuario, [], null, null, 40),
            'presencia' => Presencia::lista($usuario),
            'actores' => CentroOperaciones::actoresSimulacion(),
            'contadores' => CentroOperaciones::contadores($usuario),
            'demo' => ModoDemo::activo(),
            'niveles' => collect(Actividad::NIVELES)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            'modulos' => collect(Actividad::MODULOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            'latido_ms' => Presencia::LATIDO_MS,
        ]);
    }

    public function novedades(Request $request): JsonResponse
    {
        $datos = $request->validate(['desde' => ['nullable', 'integer', 'min:0']]);
        $usuario = $request->user();

        return response()->json([
            'eventos' => CentroOperaciones::eventos($usuario, [], (int) ($datos['desde'] ?? 0), null, 50),
            'presencia' => Presencia::lista($usuario),
            'actores' => CentroOperaciones::actoresSimulacion(),
            'contadores' => CentroOperaciones::contadores($usuario),
        ])->header('Cache-Control', 'no-store');
    }

    public function historial(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'antes' => ['nullable', 'integer', 'min:1'],
            'nivel' => ['nullable', 'string', 'max:20'],
            'modulo' => ['nullable', 'string', 'max:20'],
            'origen' => ['nullable', 'in:simulador,personas'],
            'alertas' => ['nullable', 'boolean'],
            'no_leidas' => ['nullable', 'boolean'],
            'desde' => ['nullable', 'date_format:Y-m-d'],
            'hasta' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $eventos = CentroOperaciones::eventos($request->user(), $datos, null, isset($datos['antes']) ? (int) $datos['antes'] : null, 40);

        return response()->json(['eventos' => $eventos, 'hay_mas' => count($eventos) === 40])->header('Cache-Control', 'no-store');
    }

    public function leidas(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'ids' => ['nullable', 'array', 'max:500'],
            'ids.*' => ['integer', 'min:1'],
            'todas' => ['nullable', 'boolean'],
        ]);
        $usuario = $request->user();
        $marcadas = CentroOperaciones::marcarLeidas($usuario, ! empty($datos['todas']) ? null : ($datos['ids'] ?? []));

        return response()->json(['marcadas' => $marcadas, 'contadores' => CentroOperaciones::contadores($usuario)]);
    }
}
