<?php

namespace App\Http\Middleware;

use App\Support\Ajustes\LocalCerrado;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Con el «local cerrado» (Preferencias) solo entran socios y programadores. Se revisa en cada pedido, así que alcanza
 * a quien ya tenía la sesión abierta: ve el cartel y, al abrir el local, sigue sin volver a ingresar.
 */
class LocalAbierto
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();
        if ($usuario === null || $request->routeIs('local.cerrado', 'logout.store') || ! LocalCerrado::activo() || LocalCerrado::puedePasar($usuario)) {
            return $next($request);
        }
        if ($request->header('X-Inertia')) {
            return Inertia::location(route('local.cerrado'));
        }
        if ($request->expectsJson()) {
            return response()->json(['message' => 'El local está cerrado: por ahora no se puede usar el sistema.', 'local_cerrado' => true], 423);
        }

        return redirect()->route('local.cerrado', status: 303);
    }
}
