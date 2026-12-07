<?php

namespace App\Http\Middleware;

use App\Support\Ajustes\Apariencia;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\ModoDemo;
use App\Support\Ordenes\Cronometro;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Preferencias\ModoVista;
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
        $subscribed = $user ? $user->subscribed('default') : false;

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
                // "activa": este pedido trabaja sobre la base demo. "solicitada": el usuario la
                // activó (en Ajustes y Preferencias se ven siempre los datos reales).
                'activa' => ModoDemo::activo(),
                'solicitada' => (bool) $user?->enSimulacion(),
            ],
            // Etapa 16A: capacidades efectivas (rol + permisos individuales) y rol. Sirven
            // solo para mostrar u ocultar; Laravel vuelve a controlar cada acción.
            // Vista previa de roles (solo el programador): se muestran las capacidades y el rol elegidos.
            'capacidades' => fn () => $user ? (($previa = VistaPreviaRol::de($user)) !== null ? VistaPreviaRol::capacidadesDe($previa)
                : ($user->esSuperadmin() ? array_keys(Permisos::CAPACIDADES) : Permisos::capacidades($user))) : [],
            'rol' => fn () => $user && ($r = VistaPreviaRol::de($user) ?? Permisos::rol($user)) ? ['clave' => $r, 'nombre' => Permisos::ROLES[$r][0]] : null,
            // Panel flotante del programador: null para cualquier otro usuario (el botón ni se dibuja).
            'programador' => fn () => $user && Permisos::esSuperadmin($user) ? [
                'roles' => VistaPreviaRol::opciones(),
                'vista_previa' => ($p = VistaPreviaRol::de($user)) !== null ? ['clave' => $p, 'nombre' => Permisos::ROLES[$p][0]] : null,
            ] : null,
            // Etapa 17D: reloj del negocio (zona y hora del servidor para corregir el reloj del
            // equipo) y cronómetro que la persona tiene corriendo, si tiene uno.
            'reloj' => fn () => ['zona' => CuentaCorriente::ZONA, 'servidor' => now()->getTimestampMs()],
            'cronometro' => fn () => $user && Permisos::tiene($user, 'ordenes.trabajar') && ($t = Cronometro::activo($user))
                ? ['orden_id' => $t->orden_id, 'numero' => $t->orden?->numero, 'desde' => $t->inicio->toIso8601String()] : null,
            // Etapa 20: modo simple o avanzado elegido por el usuario (solo presentación).
            'modo' => fn () => ModoVista::de($user),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'user' => [
                'user' => [
                    'name' => $user?->name,
                    'email' => $user?->email,
                ],
                'subscribed' => $subscribed,
                'plan' => $subscribed ? ($user->subscribedToPrice(config('services.stripe.price_ai_yearly'), 'default')
                    ? 'ai_yearly'
                    : 'ai_monthly'
                ) : null,
            ],
        ];
    }
}
