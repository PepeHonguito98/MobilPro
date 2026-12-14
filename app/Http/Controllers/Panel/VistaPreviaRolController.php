<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Elige la vista de trabajo (selector flotante): el rol propio o uno de nivel igual o inferior.
 * Un rol superior, o no tener rol, responde 403 aunque se arme la petición a mano. Solo escribe
 * en la sesión: es visual y no cambia roles ni permisos.
 */
class VistaPreviaRolController extends Controller
{
    /**
     * Preferencias → botones flotantes: elige cuáles ver. Solo interfaz. Si no queda ninguno con el que
     * volver a la vista propia, se la restablece para no dejar a la persona atrapada en otra vista.
     */
    public function botones(Request $request): RedirectResponse
    {
        $usuario = $request->user();
        abort_if(Permisos::rol($usuario) === null, 403);
        $datos = $request->validate(['boton_programador' => ['sometimes', 'boolean'], 'selector_roles' => ['sometimes', 'boolean']]);
        $usuario->forceFill(['preferencias' => array_merge((array) $usuario->preferencias, $datos)])->save();

        $botones = VistaPreviaRol::botones($usuario);
        if (! $botones['programador'] && ! $botones['selector']) {
            $request->session()->forget(VistaPreviaRol::CLAVE);
        }

        return back();
    }

    public function update(Request $request): RedirectResponse
    {
        $propio = Permisos::rol($request->user());
        abort_if($propio === null, 403);
        $datos = $request->validate(['rol' => ['nullable', 'string', Rule::in(array_keys(Permisos::ROLES))]]);
        $rol = $datos['rol'] ?? $propio;
        abort_unless(in_array($rol, VistaPreviaRol::elegibles($request->user()), true), 403);

        if ($rol === $propio) {
            $request->session()->forget(VistaPreviaRol::CLAVE);

            return back();
        }
        $request->session()->put(VistaPreviaRol::CLAVE, $rol);

        return self::mostrariaPantalla($rol, url()->previous()) ? back() : redirect()->route('panel');
    }

    /** ¿La pantalla actual es de las que ve ese rol? Si no, se lo lleva al inicio (sigue pudiendo abrirla por su dirección). */
    private static function mostrariaPantalla(string $rol, string $url): bool
    {
        try {
            $ruta = Route::getRoutes()->match(Request::create($url));
        } catch (HttpException) {
            return false;
        }
        if ($ruta->getName() === 'panel.reseteo.index') {
            return false; // su permiso lo controla el controlador, no la ruta
        }

        return collect($ruta->gatherMiddleware())
            ->filter(fn ($m) => is_string($m) && str_starts_with($m, 'can:'))
            ->map(fn (string $m) => explode(',', substr($m, 4))[0])
            ->every(fn (string $c) => ! isset(Permisos::CAPACIDADES[$c]) || VistaPreviaRol::permite($rol, $c));
    }
}
