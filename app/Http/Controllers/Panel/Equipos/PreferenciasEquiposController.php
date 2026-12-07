<?php

namespace App\Http\Controllers\Panel\Equipos;

use App\Http\Controllers\Controller;
use App\Support\Equipos\PreferenciasEquipos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/**
 * Guarda la vista (compacta / extendida) y las columnas de la tabla extendida de
 * /panel/equipos para el usuario actual. Solo cambia users.preferencias.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class PreferenciasEquiposController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        PreferenciasEquipos::desdePedido($request);

        return back();
    }
}
