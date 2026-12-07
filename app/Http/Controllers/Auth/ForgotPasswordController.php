<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\ForgotPasswordRequest;
use App\Models\User;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;

/**
 * Recuperar contraseña. Etapa 16A: la respuesta es siempre la misma, exista o no la
 * cuenta (y aunque esté desactivada o el pedido se repita muy seguido), para no revelar
 * qué correos están registrados. El envío real y los tokens son los de Laravel.
 */
class ForgotPasswordController extends Controller
{
    public const MENSAJE = 'Si existe una cuenta asociada a este correo, recibirás instrucciones para recuperar tu contraseña.';

    public function index()
    {
        return Inertia::render('Login/OlvideContrasena');
    }

    public function store(ForgotPasswordRequest $request)
    {
        $email = (string) $request->validated('email');
        $usuario = User::query()->where('email', $email)->first();

        // Una cuenta desactivada no recibe enlaces (no podría entrar igual).
        if ($usuario === null || $usuario->estaActivo()) {
            Password::sendResetLink(['email' => $email]);
        }

        return back()->with('success', self::MENSAJE);
    }
}
