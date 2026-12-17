<?php

namespace App\Http\Controllers\Panel\Operaciones;

use App\Http\Controllers\Controller;
use App\Support\Actividad\CentroOperaciones;
use App\Support\Actividad\Presencia;
use App\Support\Chat\ChatInterno;
use App\Support\Demo\Entorno;
use App\Support\Notificaciones\Notificaciones;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Auth;

/**
 * Latido de presencia (etapa 14). Lo manda cada pestaña abierta del panel; responde
 * con los contadores del botón «Centro de operaciones» del encabezado.
 */
#[Middleware('auth')]
class PresenciaController extends Controller
{
    public function latido(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'pestana' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,40}$/'],
            'ruta' => ['nullable', 'string', 'max:300'],
            'inactivo_ms' => ['nullable', 'integer', 'min:0'],
        ]);
        $usuario = $request->user();
        $vigente = Presencia::latido($usuario, $request->session()->getId(), $datos, Entorno::dePrueba());

        if (! $vigente) {
            // Nadie usó MobilPro durante el tiempo de vida de la sesión: se cierra como
            // se cerraba antes de existir el latido.
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => 'La sesión se cerró por inactividad.', 'sesion_vencida' => true], 401);
        }

        // Etapa 16A: el latido es de todos; los contadores del centro de operaciones, solo
        // para quien puede ver la actividad.
        $contadores = $usuario->can('actividad.ver')
            ? CentroOperaciones::contadores($usuario)
            : ['alertas_sin_leer' => 0, 'ultimo_id' => 0, 'conectados' => 0, 'demo' => Entorno::dePrueba()];

        // Tarea 23: la campanita es de todos los que ven órdenes.
        $contadores['notificaciones_sin_leer'] = Notificaciones::sinLeer($usuario);
        $contadores['notificacion_sonora'] = Notificaciones::ultimaSonora($usuario);
        $contadores['respuesta_sonora'] = Notificaciones::ultimaRespuesta($usuario);
        $contadores['chat_sin_leer'] = ChatInterno::sinLeer($usuario);

        return response()->json($contadores)->header('Cache-Control', 'no-store');
    }

    public function salir(Request $request): JsonResponse
    {
        $datos = $request->validate(['pestana' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{8,40}$/']]);
        Presencia::cerrarPestana($request->user(), $datos['pestana']);

        return response()->json(['ok' => true]);
    }
}
