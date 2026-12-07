<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Registro público: CERRADO (etapa 16A). Las cuentas se crean desde Administración →
 * Usuarios. Estas rutas existen solo para que los enlaces viejos no den error:
 * - con sesión iniciada → al panel, sin tocar la sesión;
 * - sin sesión → al login, con un aviso.
 * Ningún pedido (tampoco un POST directo) crea usuarios.
 */
class RegisterController extends Controller
{
    public const AVISO = 'El registro público está cerrado. Pedile una cuenta al administrador del negocio.';

    public function index(Request $request): RedirectResponse
    {
        return $this->redirigir($request);
    }

    public function store(Request $request): RedirectResponse
    {
        return $this->redirigir($request);
    }

    private function redirigir(Request $request): RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('panel');
        }

        return redirect()->route('login')->with('error', self::AVISO);
    }
}
