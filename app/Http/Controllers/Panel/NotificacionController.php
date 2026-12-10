<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Notificaciones\Notificaciones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Notificaciones internas (tarea 23): campanita del encabezado e historial. Las reglas
 * (destinatarios, quién ve qué) están en App\Support\Notificaciones\Notificaciones.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class NotificacionController extends Controller
{
    public function index(Request $request): Response
    {
        $usuario = $request->user();
        $veTodas = Notificaciones::veTodas($usuario);
        $todas = $veTodas && $request->query('alcance') === 'todas';

        return Inertia::render('Notificaciones/Index', [
            'notificaciones' => Notificaciones::historial($usuario, $todas),
            'sin_leer' => Notificaciones::sinLeer($usuario),
            'alcance' => $todas ? 'todas' : 'mias',
            've_todas' => Notificaciones::ofreceTodas($usuario),
        ]);
    }

    public function recientes(Request $request): JsonResponse
    {
        $usuario = $request->user();

        return response()->json([
            'notificaciones' => Notificaciones::recientes($usuario),
            'sin_leer' => Notificaciones::sinLeer($usuario),
        ])->header('Cache-Control', 'no-store');
    }

    public function leida(Request $request, int $notificacion): JsonResponse
    {
        Notificaciones::marcar($request->user(), $notificacion);

        return $this->pendientes($request->user());
    }

    public function leidas(Request $request): JsonResponse
    {
        Notificaciones::marcarTodas($request->user());

        return $this->pendientes($request->user());
    }

    private function pendientes(User $usuario): JsonResponse
    {
        return response()->json(['sin_leer' => Notificaciones::sinLeer($usuario)]);
    }
}
