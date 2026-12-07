<?php

namespace App\Http\Controllers\Panel\Dispositivos;

use App\Http\Controllers\Controller;
use App\Support\Dispositivos\PreferenciasDispositivos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;

/**
 * Guarda la vista (compacta / extendida) y las columnas de la tabla extendida de
 * /panel/dispositivos para el usuario actual (menú del engranaje).
 *
 * Solo cambia users.preferencias: no toca dispositivos ni ningún otro dato.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class PreferenciasDispositivosController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        PreferenciasDispositivos::desdePedido($request);

        // Vuelve a la pantalla tal como estaba (mismos filtros y página).
        return back();
    }
}
