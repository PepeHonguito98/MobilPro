<?php

namespace App\Http\Controllers\Panel\Ajustes;

use App\Http\Controllers\Controller;
use App\Support\Preferencias\ModoVista;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;

/** Etapa 20: cambia el modo simple / avanzado del usuario (solo presentación, nunca permisos). */
#[Middleware('auth')]
#[Middleware('verified')]
class ModoVistaController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $modo = $request->validate(['modo' => ['required', 'string', Rule::in(array_keys(ModoVista::MODOS))]])['modo'];
        ModoVista::guardar($request->user(), $modo);

        return back();
    }
}
