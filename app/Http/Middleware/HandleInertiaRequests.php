<?php

namespace App\Http\Middleware;

use App\Support\Ajustes\Apariencia;
use App\Support\Ajustes\LocalCerrado;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\CopiaReal;
use App\Support\Demo\Entorno;
use App\Support\Novedades\Novedades;
use App\Support\Ordenes\Cronometro;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Preferencias\ModoVista;
use App\Support\Preferencias\SonidoNotificaciones;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'layouts.inertia';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {

        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            // Token CSRF vigente en cada respuesta (el <meta> de la primera carga puede quedar viejo): «Cerrar sesión».
            'csrf_token' => fn () => $request->hasSession() ? $request->session()->token() : null,
            'auth' => [
                'user' => $user,
            ],
            // Etapa 13: identidad visual, modo simulación y permisos del usuario.
            'apariencia' => fn () => Apariencia::paraFrontend(),
            'simulacion' => fn () => [
                // "activa": este pedido trabaja sobre la base demo o la de prueba. "solicitada": es la elegida
                // (Ajustes y Preferencias muestran siempre los datos reales). "copia": fecha de la base PRUEBA.
                'activa' => Entorno::dePrueba(),
                'solicitada' => Entorno::de($user) !== Entorno::PRODUCCION,
                'copia' => Entorno::de($user) === Entorno::PRUEBA ? CopiaReal::fechaTexto() : null,
            ],
            // Entorno de trabajo elegido (PRODUCCIÓN, DEMO o PRUEBA) y si la persona puede cambiarlo (Programador).
            'entorno' => fn () => ['clave' => Entorno::de($user), 'puede_cambiar' => Entorno::puedeCambiar($user)],
            // Local cerrado: estado para socios y programadores (null para el resto).
            'local' => fn () => LocalCerrado::paraFrontend($user),
            // MODO AVATAR: facultad del Programador (encendido = su preferencia; activo = además la base está actualizada).
            'avatar' => fn () => ['puede' => ModoAvatar::puede($user), 'encendido' => ModoAvatar::encendido($user), 'activo' => ModoAvatar::activo($user)],
            // Simulador de personas, retirado de la interfaz (config/simulacion.php).
            'simulador' => (bool) config('simulacion.personas'),
            // Chat flotante de Clini: apagado de entrada; cada persona lo enciende desde la página Clini.
            'clini_chat' => fn () => (bool) ($user?->can('clini.usar') && (((array) $user->preferencias)['clini_chat'] ?? false)),
            // Etapa 16A: capacidades efectivas (rol + permisos individuales) y rol. Sirven
            // solo para mostrar u ocultar; Laravel vuelve a controlar cada acción.
            // Con una vista de trabajo elegida se muestra solo lo de ese rol; los permisos no cambian.
            'capacidades' => fn () => $user ? VistaPreviaRol::visibles($user) : [],
            'rol' => fn () => $user && ($r = VistaPreviaRol::de($user) ?? Permisos::rol($user)) ? ['clave' => $r, 'nombre' => Permisos::ROLES[$r][0]] : null,
            // Selector de vista: roles que puede elegir y el que está usando (null sin rol: no se dibuja).
            'vista_rol' => fn () => $user ? VistaPreviaRol::paraFrontend($user) : null,
            // Etapa 17D: reloj del negocio (zona y hora del servidor para corregir el reloj del
            // equipo) y cronómetro que la persona tiene corriendo, si tiene uno.
            'reloj' => fn () => ['zona' => CuentaCorriente::ZONA, 'servidor' => now()->getTimestampMs()],
            // Versión del programa (config/version.php), al pie del menú del usuario.
            'version' => ['numero' => config('version.numero'), 'etapa' => config('version.etapa')],
            'cronometro' => fn () => $user && Permisos::tiene($user, 'ordenes.trabajar') && ($t = Cronometro::activo($user))
                ? ['orden_id' => $t->orden_id, 'numero' => $t->orden?->numero, 'desde' => $t->inicio->toIso8601String()] : null,
            // Etapa 20: modo simple o avanzado elegido por el usuario (solo presentación).
            'modo' => fn () => ModoVista::de($user),
            // Sonido de las notificaciones elegido por el usuario.
            'sonido' => fn () => SonidoNotificaciones::de($user),
            // Novedades que la persona todavía no vio, para la página que abrió (modal con capturas).
            'novedades' => fn () => Novedades::pendientes($user, $request->route()?->getName()),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'user' => [
                'user' => [
                    'name' => $user?->name,
                    'email' => $user?->email,
                ],
            ],
        ];
    }
}
