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
 * Entorno de trabajo (antes «modo simulación»): si el Programador eligió DEMO o PRUEBA en
 * Preferencias, para su cuenta o para todo el sistema, los pedidos del panel trabajan sobre esa
 * base. El usuario se carga ANTES de cambiar de conexión (desde la base real) y queda en memoria.
 *
 * - Ajustes, Usuarios y las preferencias personales son siempre los reales: en DEMO y PRUEBA se
 *   consultan, pero lo que cambia la configuración real se rechaza.
 * - Una pestaña que muestra un entorno no puede operar en el otro (se recarga).
 * - Si la base elegida no está disponible o no se puede verificar, NO se pasa a la real.
 */
class AplicarModoSimulacion
{
    /** Configuración real: en DEMO y PRUEBA es de solo lectura… */
    private const CONFIGURACION = ['panel/ajustes', 'panel/ajustes/*', 'panel/usuarios', 'panel/usuarios/*'];

    /** …salvo esto: el selector de entorno y los catálogos que cada base tiene propios. */
    private const CONFIGURACION_PERMITIDA = ['panel/ajustes/simulacion', 'panel/ajustes/simulacion/*', 'panel/ajustes/medios-pago', 'panel/ajustes/medios-pago/*',
        'panel/ajustes/tipos-equipo', 'panel/ajustes/tipos-equipo/*', 'panel/ajustes/fallas/*'];

    /** Datos de la cuenta: son siempre los reales, así que en DEMO y PRUEBA no se cambian. */
    private const CUENTA = ['settings/*'];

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
        if ($entorno === Entorno::PRODUCCION) {
            return $next($request);
        }
        if (! $request->isMethodSafe()
            && $request->is(...self::CONFIGURACION, ...self::CUENTA)
            && ! $request->is(...self::CONFIGURACION_PERMITIDA)) {
            return EscrituraBloqueada::respuesta($request);
        }
        if (! $panel || $request->is('panel/preferencias/*', 'panel/ajustes/simulacion', 'panel/ajustes/simulacion/*', 'panel/marca/*')) {
            return $next($request);
        }
        if ($request->is(...self::CONFIGURACION)) {
            // Ajustes muestra los catálogos de la base elegida: sin ella no se muestran los reales en su lugar.
            if ($request->is('panel/ajustes', 'panel/ajustes/*') && ! $request->is('panel/ajustes/preferencias') && ! Entorno::verificada($entorno)) {
                return self::baseNoDisponible($request, $entorno);
            }

            return BarreraReal::durante(fn () => $next($request));
        }
        if (! Entorno::verificada($entorno)) {
            return self::baseNoDisponible($request, $entorno);
        }
        if (! $request->isMethodSafe()) {
            Entorno::asegurarCuenta($usuario, $entorno);
        }

        $anterior = DB::getDefaultConnection();
        $cola = config('queue.default');
        ModoDemo::entrar($entorno);
        try {
            return BarreraReal::durante(fn () => $next($request));
        } finally {
            // Al terminar el pedido se vuelve a la conexión real (importa en procesos
            // que atienden varios pedidos y en los tests). Etapa R0: también la cola.
            ModoDemo::fijarConexion($anterior);
            config(['queue.default' => $cola]);
        }
    }

    private static function pestanaDesactualizada(Request $request): Response
    {
        $mensaje = 'La base de datos cambió y no se guardó nada.';
        if (! $request->header('X-Inertia')) {
            return response()->json(['message' => $mensaje.' Recargá la pantalla.'], 409);
        }
        $request->session()->flash('error', $mensaje.' Revisá en qué base estás.');

        // Al inicio y no a la misma dirección: el mismo número puede ser otro registro en la otra base.
        return Inertia::location(route('panel'));
    }

    private static function baseNoDisponible(Request $request, string $entorno): Response
    {
        $nombre = Entorno::ENTORNOS[$entorno];
        $elige = Entorno::puedeCambiar($request->user());
        $mensaje = "La base {$nombre} no está disponible. No se mostró ni se guardó nada: "
            .($elige ? 'elegí otra acá.' : 'avisale al Programador.');
        $inertia = $request->header('X-Inertia');

        if ($request->expectsJson() && ! $inertia) {
            return response()->json(['message' => $mensaje], 503);
        }
        if ($elige) {
            return redirect()->route('panel.ajustes.preferencias', status: 303)->with('error', $mensaje);
        }

        // El personal no puede cambiar de base: pantalla propia (con Inertia, recarga completa hacia ella).
        return $inertia ? Inertia::location(route('panel')) : response()->view('auth.base-no-disponible', ['mensaje' => $mensaje], 503);
    }
}
