<?php

namespace App\Http\Middleware;

use App\Support\Demo\BarreraReal;
use App\Support\Demo\Entorno;
use App\Support\Demo\EscrituraBloqueada;
use App\Support\Demo\ModoDemo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Entorno de trabajo (antes «modo simulación»): si el Programador eligió DEMO en
 * Preferencias, sus pedidos del panel trabajan sobre la base de demostración. El usuario
 * se carga ANTES de cambiar de conexión (desde la base real) y queda en memoria.
 *
 * - Ajustes, Usuarios y las preferencias personales son siempre los reales: en DEMO se
 *   consultan, pero lo que cambia la configuración real se rechaza.
 * - Una pestaña que muestra un entorno no puede operar en el otro (se recarga).
 * - Si la base demo no está disponible o no se puede verificar, NO se pasa a la real.
 */
class AplicarModoSimulacion
{
    /** Configuración real: en DEMO es de solo lectura… */
    private const CONFIGURACION = ['panel/ajustes', 'panel/ajustes/*', 'panel/usuarios', 'panel/usuarios/*'];

    /** …salvo esto: el selector de entorno y los catálogos que cada base tiene propios. */
    private const CONFIGURACION_PERMITIDA = ['panel/ajustes/simulacion', 'panel/ajustes/medios-pago', 'panel/ajustes/medios-pago/*',
        'panel/ajustes/tipos-equipo', 'panel/ajustes/tipos-equipo/*', 'panel/ajustes/fallas/*'];

    /** Módulo heredado y datos de la cuenta: son siempre los reales, así que en DEMO no se cambian. */
    private const HEREDADO = ['dashboard', 'dashboard/*', 'budgets', 'budgets/*', 'budget/*', 'subscription', 'subscription/*', 'subcription-checkout/*', 'billing', 'settings/*'];

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();
        if ($usuario === null) {
            return $next($request);
        }
        // Simulador de personas retirado (config/simulacion.php): sus pantallas no existen.
        if ($request->is('panel/simulacion', 'panel/simulacion/*') && ! config('simulacion.personas')) {
            abort(404);
        }
        $entorno = Entorno::de($usuario);
        $panel = $request->is('panel', 'panel/*');

        $pestana = $request->header(Entorno::ENCABEZADO);
        if ($panel && $pestana !== null && $pestana !== $entorno && ! $request->is('panel/presencia/*')) {
            return self::pestanaDesactualizada($request);
        }
        if ($entorno !== Entorno::DEMO) {
            return $next($request);
        }
        if (! $request->isMethodSafe()
            && $request->is(...self::CONFIGURACION, ...self::HEREDADO)
            && ! $request->is(...self::CONFIGURACION_PERMITIDA)) {
            return EscrituraBloqueada::respuesta($request);
        }
        if (! $panel || $request->is('panel/preferencias/*', 'panel/ajustes/simulacion', 'panel/marca/*')) {
            return $next($request);
        }
        if ($request->is(...self::CONFIGURACION)) {
            // Ajustes muestra los catálogos de la demo: sin ella no se muestran los reales en su lugar.
            if ($request->is('panel/ajustes', 'panel/ajustes/*') && ! $request->is('panel/ajustes/preferencias') && ! Entorno::demoVerificada()) {
                return self::demoNoDisponible($request);
            }

            return BarreraReal::durante(fn () => $next($request));
        }
        if (! Entorno::demoVerificada()) {
            return self::demoNoDisponible($request);
        }

        $anterior = DB::getDefaultConnection();
        $cola = config('queue.default');
        ModoDemo::entrar();
        try {
            return BarreraReal::durante(fn () => $next($request));
        } finally {
            // Al terminar el pedido se vuelve a la conexión real (importa en procesos
            // que atienden varios pedidos y en los tests). Etapa R0: también la cola.
            DB::setDefaultConnection($anterior);
            config(['queue.default' => $cola]);
        }
    }

    private static function pestanaDesactualizada(Request $request): Response
    {
        $mensaje = 'El entorno cambió en otra pestaña o equipo y no se guardó nada.';
        if (! $request->header('X-Inertia')) {
            return response()->json(['message' => $mensaje.' Recargá la pantalla.'], 409);
        }
        $request->session()->flash('error', $mensaje.' Revisá en qué entorno estás.');

        // Al inicio y no a la misma dirección: el mismo número puede ser otro registro en la otra base.
        return Inertia::location(route('panel'));
    }

    private static function demoNoDisponible(Request $request): Response
    {
        $mensaje = 'La base DEMO no está disponible. No se mostró ni se guardó nada: volvé a PRODUCCIÓN desde acá o preparala con php artisan demo:preparar.';

        return $request->expectsJson() && ! $request->header('X-Inertia')
            ? response()->json(['message' => $mensaje], 503)
            : redirect()->route('panel.ajustes.preferencias', status: 303)->with('error', $mensaje);
    }
}
