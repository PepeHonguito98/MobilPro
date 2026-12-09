<?php

namespace App\Http\Controllers\Panel\Ordenes;

use App\Http\Controllers\Controller;
use App\Models\OrdenMensajeCliente;
use App\Models\OrdenReparacion;
use App\Support\Ordenes\MensajesCliente;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/** P01 v3 — Mensaje al cliente: guardar (preparado) y marcar como enviado. Reglas en MensajesCliente. */
#[Middleware('auth')]
#[Middleware('verified')]
class MensajeClienteController extends Controller
{
    public function guardar(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate([
            'contenido' => ['required', 'array'],
            'contenido.equipo' => ['nullable', 'string', 'max:2000'],
            'contenido.falla' => ['nullable', 'string', 'max:2000'],
            'contenido.diagnostico' => ['nullable', 'string', 'max:2000'],
            'contenido.trabajo' => ['required', 'string', 'max:2000'],
            'contenido.precio' => ['nullable', 'string', 'max:2000'],
            'contenido.adicional' => ['nullable', 'string', 'max:2000'],
            'texto' => ['required', 'string', 'max:4000'],
            'mensaje_id' => ['nullable', 'integer'],
        ], [
            'contenido.trabajo.required' => 'Escribí el trabajo a realizar.',
            'texto.required' => 'El mensaje está vacío.',
        ]);
        // El guardado queda primero en orden.mensajes_cliente (más nuevo primero).
        MensajesCliente::guardar($orden, $d['contenido'], trim($d['texto']), isset($d['mensaje_id']) ? (int) $d['mensaje_id'] : null, $request->user());

        return back()->with('success', 'Mensaje al cliente guardado.');
    }

    public function enviado(Request $request, OrdenReparacion $orden, OrdenMensajeCliente $mensaje): RedirectResponse
    {
        MensajesCliente::marcarEnviado($orden, $mensaje, $request->user());

        return back()->with('success', 'Mensaje marcado como enviado.');
    }
}
