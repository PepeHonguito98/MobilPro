<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LogoutController extends Controller
{
    /**
     * Cierra la sesión: sale del usuario, invalida la sesión (termina también la vista previa de
     * roles, que vive en ella) y genera un token CSRF nuevo. Vuelve al login con un aviso.
     * «cambiar=1» (Cambiar de usuario) solo cambia el texto: siempre hay que validar la otra cuenta.
     */
    public function store(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', $request->boolean('cambiar')
            ? 'Sesión cerrada. Ingresá con la otra cuenta.'
            : 'Cerraste sesión. Podés volver a ingresar con tu cuenta o con otra.');
    }
}
