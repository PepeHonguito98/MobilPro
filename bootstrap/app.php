<?php

use App\Http\Middleware\AplicarModoSimulacion;
use App\Http\Middleware\CuentaActiva;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SincronizarContabilidad;
use App\Http\Middleware\Subscribed;
use App\Support\Actividad\RegistroActividad;
use App\Support\Demo\EscrituraBloqueada;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            // Etapa 16A: antes que todo lo demás, una cuenta desactivada sale.
            CuentaActiva::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            AplicarModoSimulacion::class,
            // Etapa 21.5: asientos automáticos después de cada operación confirmada (dentro
            // del modo simulación, para asentar en la base que corresponde).
            SincronizarContabilidad::class,
        ]);
        // Etapa 13: el cambio a la base demo tiene que ocurrir ANTES de resolver los
        // modelos de la ruta ({orden}, {cliente}…); si no, se buscarían en la base real.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: AplicarModoSimulacion::class,
        );
        $middleware->preventRequestForgery(except: [
            'stripe/*',
        ]);
        // La contraseña de desbloqueo de un equipo se guarda tal cual se escribió (sin recortar espacios).
        $middleware->trimStrings(except: ['credencial_valor']);
        $middleware->alias([
            'subscribed' => Subscribed::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Rechazo previsto del entorno DEMO (ya se le avisa a la persona), no un error.
        $exceptions->dontReport(EscrituraBloqueada::class);
        // Credenciales de equipos y contraseñas: nunca se guardan en la sesión como "old input".
        $exceptions->dontFlash(['credencial_valor', 'password', 'password_confirmation', 'current_password']);
        // Etapa 14: un error inesperado en el panel aparece en el centro de eventos (sin
        // detalles técnicos; esos quedan en el log, que se sigue escribiendo igual).
        $exceptions->report(function (Throwable $e) {
            $request = request();
            if ($request->is('panel', 'panel/*') && ! $request->is('panel/presencia*', 'panel/operaciones/novedades')) {
                RegistroActividad::error(Str::limit((string) ($request->route()?->getName() ?? $request->path()), 60, ''));
            }
        });
        // 419 = token CSRF vencido (la protección CSRF sigue activa). Solo ese código y solo para
        // páginas (las peticiones JSON, como la presencia, reciben su 419 de siempre):
        // - sin sesión: pantalla «Tu sesión terminó» (con Inertia, recarga completa hacia ella);
        // - con sesión (página desactualizada): Inertia vuelve atrás con un aviso; un formulario
        //   común (p. ej. «Cerrar sesión» con un token viejo) va a la misma pantalla, con opciones.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419 || $request->expectsJson() || $request->routeIs('sesion.vencida')) {
                return null;
            }
            if ($request->header('X-Inertia') && $request->user()) {
                return back()->with('error', 'La página había quedado desactualizada. Probá de nuevo.');
            }

            return $request->header('X-Inertia') ? Inertia::location(route('sesion.vencida')) : redirect()->route('sesion.vencida');
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
