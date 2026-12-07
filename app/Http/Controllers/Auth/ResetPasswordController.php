<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\ResetPasswordRequest;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Restablecer contraseña con el enlace del correo. Etapa 16A: es también la forma de
 * elegir la contraseña de una cuenta creada por administración (invitación, con
 * ?invitacion=1 para cambiar los textos de la pantalla).
 */
class ResetPasswordController extends Controller
{
    public function index(string $token, Request $request)
    {
        return Inertia::render('Login/RestablecerContrasena', [
            'token' => $token,
            'email' => $request->query('email'),
            'invitacion' => $request->boolean('invitacion'),
        ]);
    }

    public function store(ResetPasswordRequest $request)
    {
        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    // Las sesiones "recordarme" anteriores dejan de valer.
                    'remember_token' => Str::random(60),
                ]);
                // El enlace llegó a ese correo: queda verificado (cuentas creadas por
                // administración que eligen su contraseña desde la invitación).
                if (! $user->hasVerifiedEmail()) {
                    $user->email_verified_at = now();
                }
                $user->save();
                event(new PasswordReset($user));
            }
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route('login')->with('success', 'Tu contraseña quedó guardada. Ya podés iniciar sesión.');
        }

        // Token vencido o usado, o email que no corresponde: mismo mensaje.
        return back()->withErrors(['token' => 'El enlace es inválido o venció. Pedí uno nuevo.']);
    }
}
