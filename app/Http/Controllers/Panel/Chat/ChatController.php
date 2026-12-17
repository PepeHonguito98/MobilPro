<?php

namespace App\Http\Controllers\Panel\Chat;

use App\Http\Controllers\Controller;
use App\Models\ChatMensaje;
use App\Models\OrdenReparacion;
use App\Support\Chat\ChatInterno;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * P01 v2 — chat interno: global (mensajes, avisos y notas de todas las órdenes) y por orden.
 */
class ChatController extends Controller
{
    public function index(Request $request): Response
    {
        ChatInterno::marcarVisto($request->user());

        return Inertia::render('Chat/Index', [
            'mensajes' => ChatInterno::global($request->user()),
            'disponible' => ChatInterno::disponible(),
            'puede_avisar' => ChatInterno::puedeAvisar($request->user()),
        ]);
    }

    public function mensajes(Request $request): JsonResponse
    {
        // La pantalla del chat consulta solo mientras está a la vista: lo que llega ahí queda leído.
        ChatInterno::marcarVisto($request->user());

        return response()->json(['mensajes' => ChatInterno::global($request->user())]);
    }

    public function enviar(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'texto' => ['required', 'string', 'max:2000'],
            'tipo' => ['nullable', Rule::in(ChatMensaje::TIPOS)],
        ], ['texto.required' => 'Escribí el mensaje.']);
        ChatInterno::enviarGlobal($request->user(), $datos['texto'], $datos['tipo'] ?? 'mensaje');

        return response()->json(['mensajes' => ChatInterno::global($request->user())]);
    }

    public function orden(Request $request, OrdenReparacion $orden): JsonResponse
    {
        return response()->json(['mensajes' => ChatInterno::deOrden($orden, $request->user())]);
    }

    public function enviarEnOrden(Request $request, OrdenReparacion $orden): JsonResponse
    {
        $datos = $request->validate(['texto' => ['required', 'string', 'max:2000']], ['texto.required' => 'Escribí el mensaje.']);
        ChatInterno::enviarEnOrden($orden, $request->user(), $datos['texto']);

        return response()->json(['mensajes' => ChatInterno::deOrden($orden, $request->user())]);
    }
}
