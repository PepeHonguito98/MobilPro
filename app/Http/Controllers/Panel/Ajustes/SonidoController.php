<?php

namespace App\Http\Controllers\Panel\Ajustes;

use App\Http\Controllers\Controller;
use App\Support\Preferencias\SonidoNotificaciones;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/** Sonido de las notificaciones del propio usuario (no cambia cuáles recibe). */
#[Middleware('auth')]
#[Middleware('verified')]
class SonidoController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $datos = $request->validate([
            'activo' => ['required', 'boolean'],
            'volumen' => ['required', 'integer', 'min:0', 'max:100'],
        ]);
        SonidoNotificaciones::guardar($request->user(), (bool) $datos['activo'], (int) $datos['volumen']);

        return back();
    }
}
