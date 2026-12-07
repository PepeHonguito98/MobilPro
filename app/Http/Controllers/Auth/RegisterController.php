<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\User;
use App\Support\Permisos\ReglasContrasena;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Registro público (/auth/register). Estuvo cerrado desde la etapa 16A; se reabrió a pedido.
 *
 * Seguridad:
 * - La cuenta nace SIN rol: en MobilPro "sin rol = sin permisos" (no existe un rol de cliente).
 *   Ve el panel vacío con el aviso de que todavía no tiene acceso, hasta que un usuario
 *   autorizado le asigne un rol en Administración → Usuarios (único camino para roles).
 * - Solo se leen nombre, email y contraseña: cualquier otro campo enviado (rol, activo,
 *   permisos…) se ignora. Nunca se escribe en usuario_roles ni en usuario_permisos.
 * - Email único sin distinguir mayúsculas; contraseña con ReglasContrasena (las mismas que
 *   restablecerla, la invitación y «Cambiar contraseña») y confirmación.
 * - Siempre en la base real (las cuentas no se crean en la demo) y con verificación de email.
 */
class RegisterController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('panel');
        }

        return Inertia::render('Registro/Registro');
    }

    public function store(Request $request): RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('panel');
        }

        $request->merge([
            'name' => is_string($request->input('name')) ? trim($request->input('name')) : $request->input('name'),
            'email' => is_string($request->input('email')) ? mb_strtolower(trim($request->input('email'))) : $request->input('email'),
        ]);
        $datos = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', function (string $atributo, mixed $valor, \Closure $fallar) {
                if (User::on(config('database.real'))->whereRaw('lower(email) = ?', [mb_strtolower((string) $valor)])->exists()) {
                    $fallar('Ya existe una cuenta con ese email.');
                }
            }],
            'password' => ReglasContrasena::reglas(),
        ], ReglasContrasena::mensajes() + [
            'name.required' => 'Ingresá tu nombre.',
            'name.min' => 'El nombre es demasiado corto.',
            'email.required' => 'Ingresá tu email.',
            'email.email' => 'El email no es válido.',
        ]);

        $usuario = DB::connection(config('database.real'))->transaction(function () use ($datos) {
            $u = new User;
            $u->setConnection(config('database.real'));
            $u->forceFill([
                'name' => $datos['name'],
                'email' => $datos['email'],
                'password' => $datos['password'], // el cast 'hashed' la guarda cifrada
                'activo' => true,
            ])->save();
            Auditoria::registrar('usuario.registro', $u, null, ['nombre' => $u->name, 'email' => $u->email, 'rol' => null], null, $u);

            return $u;
        });

        Auth::login($usuario);
        $request->session()->regenerate();

        try {
            event(new Registered($usuario)); // envía el email de verificación
        } catch (\Throwable $e) {
            // La cuenta ya existe: si el correo falla (SMTP sin configurar), se avisa y se
            // puede reenviar desde la pantalla de verificación.
            report($e);

            return redirect()->route('verification.notice')
                ->with('error', 'Tu cuenta se creó, pero no pudimos enviar el email de verificación. Probá con «Reenviar» en unos minutos.');
        }

        return redirect()->route('verification.notice');
    }
}
