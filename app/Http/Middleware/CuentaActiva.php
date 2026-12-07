<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Etapa 16A: una cuenta desactivada no puede seguir operando con una sesión anterior
 * (ni con la cookie "recordarme"). En el primer pedido se cierra su sesión y se la manda
 * al login con un aviso. Se revisa en cada pedido, así que no depende de haber borrado
 * las sesiones guardadas.
 */
class CuentaActiva
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();
        if ($usuario !== null && ! $usuario->estaActivo()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => 'Tu cuenta está desactivada.'], 401);
            }

            return redirect()->route('login')->with('error', 'Tu cuenta está desactivada. Consultá con el administrador.');
        }

        return $next($request);
    }
}
