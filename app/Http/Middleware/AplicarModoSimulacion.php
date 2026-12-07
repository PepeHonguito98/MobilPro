<?php

namespace App\Http\Middleware;

use App\Support\Demo\ModoDemo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Modo simulación (etapa 13): si el usuario lo activó en Preferencias, sus pedidos del
 * panel trabajan sobre la base de demostración. El usuario se carga ANTES de cambiar
 * de conexión (desde la base real) y queda en memoria para el resto del pedido.
 *
 * No cambian de base: Ajustes y Preferencias (para poder apagar el modo), Usuarios
 * (etapa 16A: las cuentas son siempre las reales), el perfil,
 * la contraseña, el login y todo lo que no sea /panel.
 */
class AplicarModoSimulacion
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('panel', 'panel/*') || $request->is('panel/ajustes', 'panel/ajustes/*', 'panel/marca/*', 'panel/usuarios', 'panel/usuarios/*')) {
            return $next($request);
        }
        $usuario = $request->user();
        if (! $usuario?->enSimulacion() || ! ModoDemo::disponible()) {
            return $next($request);
        }

        $anterior = DB::getDefaultConnection();
        $cola = config('queue.default');
        ModoDemo::entrar();
        try {
            return $next($request);
        } finally {
            // Al terminar el pedido se vuelve a la conexión real (importa en procesos
            // que atienden varios pedidos y en los tests). Etapa R0: también la cola.
            DB::setDefaultConnection($anterior);
            config(['queue.default' => $cola]);
        }
    }
}
