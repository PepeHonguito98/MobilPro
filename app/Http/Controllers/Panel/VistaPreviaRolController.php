<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Activa o termina la vista previa de roles. Solo el superadministrador (programador); para
 * cualquier otro usuario responde 403 aunque arme la petición a mano. Solo escribe en la sesión.
 */
class VistaPreviaRolController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->user() && Permisos::esSuperadmin($request->user()), 403);
        $datos = $request->validate(['rol' => ['nullable', 'string', Rule::in(array_keys(Permisos::ROLES))]]);

        if (empty($datos['rol'])) {
            $request->session()->forget(VistaPreviaRol::CLAVE);

            return back()->with('success', 'Saliste de la vista previa de roles.');
        }
        $request->session()->put(VistaPreviaRol::CLAVE, $datos['rol']);

        // Al inicio del panel: la pantalla actual podría no estar permitida para ese rol.
        return redirect()->route('panel')->with('success', 'Vista previa como «'.Permisos::ROLES[$datos['rol']][0].'». Tus permisos reales no cambiaron.');
    }
}
