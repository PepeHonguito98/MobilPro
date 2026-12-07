<?php

namespace App\Http\Controllers\Panel\Ajustes;

use App\Http\Controllers\Controller;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Simulacion\Simulador;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Preferencias del usuario (/panel/ajustes/preferencias): por ahora, el modo simulación.
 * Es por usuario: solo quien lo activa trabaja sobre la base de demostración.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class PreferenciasController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Ajustes/Preferencias', [
            'modo_simulacion' => [
                'activa' => $request->user()->enSimulacion(),
                'disponible' => ModoDemo::disponible(),
            ],
            'escenarios' => collect(Simulador::ESCENARIOS)->map(fn ($e, $clave) => ['valor' => $clave, 'texto' => $e['texto'], 'descripcion' => $e['descripcion']])->values(),
        ]);
    }

    public function simulacion(Request $request): RedirectResponse
    {
        $activa = $request->validate(['activa' => ['required', 'boolean']])['activa'];
        if ($activa && ! ModoDemo::disponible()) {
            return back()->withErrors(['activa' => 'La base de demostración no está preparada. Ejecutá: php artisan demo:preparar']);
        }
        if ($activa) {
            // Usuarios y tipos de trabajo al día en la demo (solo agrega o actualiza).
            PreparadorDemo::sincronizar();
        }
        $usuario = $request->user();
        $usuario->forceFill(['preferencias' => array_merge((array) $usuario->preferencias, ['simulacion' => (bool) $activa])])->save();

        return back()->with('success', $activa
            ? 'Modo simulación activado: el panel muestra la base de demostración. Tus datos reales no se tocan.'
            : 'Modo simulación desactivado: volviste a los datos reales.');
    }
}
