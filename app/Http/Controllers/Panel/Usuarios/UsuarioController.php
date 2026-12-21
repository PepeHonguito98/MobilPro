<?php

namespace App\Http\Controllers\Panel\Usuarios;

use App\Http\Controllers\Controller;
use App\Models\Auditoria;
use App\Models\User;
use App\Models\UsuarioPermiso;
use App\Models\UsuarioPresencia;
use App\Models\UsuarioRol;
use App\Notifications\InvitacionCuenta;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Telefonos;
use App\Support\Esquema\OrdenesCompra;
use App\Support\Permisos\Jerarquia;
use App\Support\Permisos\Permisos;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administración → Usuarios (etapa 16A). Todas las rutas exigen "usuarios.administrar"
 * (solo el rol Admin programador). Siempre sobre la base real.
 *
 * Reglas de protección (además del permiso):
 * - Nadie cambia su propio rol, sus permisos individuales ni su estado (no hay
 *   autoelevación ni autobloqueo).
 * - El superadministrador protegido (config permisos.superadministradores) no puede
 *   perder el rol, ser desactivado ni que otro le cierre la sesión.
 * - Dar o quitar el rol Admin programador, o tocar una cuenta que lo tenga, solo lo
 *   puede hacer el superadministrador protegido.
 * - Las cuentas nuevas no tienen contraseña conocida: reciben un enlace para elegirla.
 * Cada cambio queda en la auditoría (sin contraseñas ni tokens).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class UsuarioController extends Controller
{
    public function index(Request $request): Response
    {
        $yo = $request->user();
        $real = DB::connection(config('database.real'));
        $roles = UsuarioRol::query()->pluck('rol', 'user_id');
        $permisos = UsuarioPermiso::query()->get(['user_id', 'permiso'])->groupBy('user_id');
        $sesiones = $real->table('sessions')->whereNotNull('user_id')
            ->groupBy('user_id')->selectRaw('user_id, max(last_activity) as ultima, count(*) as cantidad')->get()->keyBy('user_id');

        $ajustesNivel = Jerarquia::ajustes();
        $conWhatsapp = OrdenesCompra::whatsappUsuarios();
        $usuarios = User::on(config('database.real'))->orderBy('name')
            ->get(['id', 'name', 'email', 'email_verified_at', 'activo', 'desactivado_at', 'created_at', ...($conWhatsapp ? ['whatsapp'] : [])])
            ->map(function (User $u) use ($yo, $roles, $permisos, $sesiones, $ajustesNivel, $conWhatsapp) {
                $s = $sesiones[$u->id] ?? null;

                return [
                    'id' => $u->id,
                    'nombre' => $u->name,
                    'email' => $u->email,
                    // Para mandarle la lista de compras (y otros avisos) por WhatsApp.
                    'whatsapp' => $conWhatsapp ? $u->getAttributes()['whatsapp'] : false,
                    'rol' => $roles[$u->id] ?? null,
                    'activo' => $u->estaActivo(),
                    'verificado' => $u->email_verified_at !== null,
                    'desactivado_at' => $u->desactivado_at?->toIso8601String(),
                    'creado_at' => $u->created_at?->toIso8601String(),
                    'ultima_actividad' => $s ? now()->setTimestamp((int) $s->ultima)->toIso8601String() : null,
                    'sesiones' => $s ? (int) $s->cantidad : 0,
                    'permisos' => ($permisos[$u->id] ?? collect())->pluck('permiso')->values(),
                    'yo' => $u->id === $yo->id,
                    'protegido' => Permisos::esProtegido($u),
                    'gestionable' => $this->puedeGestionar($yo, $u, $roles[$u->id] ?? null),
                    // Etapa 22: nivel de autoridad (del rol o ajuste individual).
                    'nivel' => ($roles[$u->id] ?? null) !== null ? ($ajustesNivel[(string) $u->id] ?? Jerarquia::nivelDeRol($roles[$u->id])) : 0,
                    'nivel_ajustado' => isset($ajustesNivel[(string) $u->id]),
                ];
            })->values();

        return Inertia::render('Usuarios/Index', [
            'usuarios' => $usuarios,
            'roles' => collect(Permisos::ROLES)->map(fn ($r, $clave) => [
                'clave' => $clave,
                'nombre' => $r[0],
                'descripcion' => $r[1],
                'capacidades' => $r[2] === '*' ? array_keys(Permisos::CAPACIDADES) : $r[2],
                'asignable' => $clave !== 'admin_programador' || $yo->esSuperadmin(),
            ])->values(),
            // No se llama "capacidades": esa prop compartida es la del usuario (menú y botones).
            'catalogo_capacidades' => collect(Permisos::CAPACIDADES)->map(fn ($c, $clave) => ['clave' => $clave, 'modulo' => $c[0], 'accion' => $c[1], 'texto' => $c[2]])->values(),
            'acciones' => Permisos::ACCIONES,
            'permisos_individuales' => collect(UsuarioPermiso::PERMISOS)->map(fn ($texto, $clave) => [
                'clave' => $clave, 'texto' => $texto, 'capacidades' => Permisos::INDIVIDUALES[$clave] ?? [],
            ])->values(),
            'auditoria' => $yo->tieneCapacidad('auditoria.ver')
                ? Auditoria::query()->where('entidad_tipo', (new User)->getMorphClass())->orderByDesc('id')->limit(60)->get()
                    ->map(fn (Auditoria $a) => [
                        'id' => $a->id, 'fecha' => $a->created_at->toIso8601String(), 'actor' => $a->actor,
                        'accion' => Auditoria::ACCIONES[$a->accion] ?? $a->accion, 'usuario_id' => $a->entidad_id,
                        'antes' => $a->antes, 'despues' => $a->despues, 'motivo' => $a->motivo,
                    ])->values()
                : [],
            'expira_minutos' => (int) config('auth.passwords.users.expire', 60),
            'niveles' => Jerarquia::NIVELES,
            'mi_nivel' => Jerarquia::nivel($yo),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $yo = $request->user();
        $request->merge(['email' => is_string($request->input('email')) ? mb_strtolower(trim($request->input('email'))) : $request->input('email')]);
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'email', 'max:255', $this->emailLibre()],
            'rol' => ['required', Rule::in($this->rolesAsignables($yo))],
        ], $this->mensajes());

        $usuario = DB::connection(config('database.real'))->transaction(function () use ($datos, $yo) {
            $u = new User;
            $u->setConnection(config('database.real'));
            // Contraseña aleatoria que nadie conoce: la persona elige la suya con el enlace.
            $u->forceFill([
                'name' => trim($datos['nombre']),
                'email' => $datos['email'],
                'password' => Hash::make(Str::random(64)),
                'activo' => true,
            ])->save();
            UsuarioRol::query()->create(['user_id' => $u->id, 'rol' => $datos['rol']]);
            Auditoria::registrar('usuario.crear', $u, null, ['nombre' => $u->name, 'email' => $u->email, 'rol' => $datos['rol']], null, $yo);

            return $u;
        });

        $this->enviarEnlace($usuario, $yo);
        RegistroActividad::registrar('sistema', 'usuario', 'info', "Nueva cuenta: {$usuario->name}", ['solo_admin' => true, 'usuario' => $yo]);

        return back()->with('success', "Cuenta creada. {$usuario->name} va a recibir un correo para elegir su contraseña.");
    }

    public function update(Request $request, User $usuario): RedirectResponse
    {
        $yo = $request->user();
        $rolActual = $usuario->rol();
        $esYo = $usuario->id === $yo->id;
        abort_unless($esYo || $this->puedeGestionar($yo, $usuario, $rolActual), 403, 'No podés modificar esta cuenta.');

        $request->merge(['email' => is_string($request->input('email')) ? mb_strtolower(trim($request->input('email'))) : $request->input('email')]);
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'email', 'max:255', $this->emailLibre($usuario->id)],
            'rol' => ['required', Rule::in(array_keys(Permisos::ROLES))],
            'whatsapp' => ['nullable', 'string', 'max:30'],
        ], $this->mensajes());
        $whatsapp = $this->whatsapp($datos['whatsapp'] ?? null);

        if ($datos['rol'] !== $rolActual) {
            if ($esYo) {
                return back()->withErrors(['rol' => 'No podés cambiar tu propio rol.']);
            }
            if (Permisos::esProtegido($usuario)) {
                return back()->withErrors(['rol' => 'El rol del superadministrador principal no se puede cambiar.']);
            }
            if (! in_array($datos['rol'], $this->rolesAsignables($yo), true)) {
                return back()->withErrors(['rol' => 'Solo el superadministrador principal puede asignar el rol Admin programador.']);
            }
        }

        $antes = ['nombre' => $usuario->name, 'email' => $usuario->email, 'rol' => $rolActual];
        $cambioEmail = $datos['email'] !== mb_strtolower($usuario->email);
        DB::connection(config('database.real'))->transaction(function () use ($usuario, $datos, $antes, $rolActual, $cambioEmail, $yo, $whatsapp) {
            $usuario->forceFill(['name' => trim($datos['nombre']), 'email' => $datos['email']]);
            if (OrdenesCompra::whatsappUsuarios() && array_key_exists('whatsapp', $datos)) {
                $usuario->forceFill(['whatsapp' => $whatsapp]);
            }
            if ($cambioEmail) {
                // El correo nuevo tiene que confirmarse.
                $usuario->email_verified_at = null;
            }
            $usuario->save();
            if ($datos['rol'] !== $rolActual) {
                UsuarioRol::query()->updateOrCreate(['user_id' => $usuario->id], ['rol' => $datos['rol']]);
                Auditoria::registrar('usuario.rol', $usuario, ['rol' => $rolActual], ['rol' => $datos['rol']], null, $yo);
            }
            $despues = ['nombre' => $usuario->name, 'email' => $usuario->email];
            if ($despues !== array_slice($antes, 0, 2, true)) {
                Auditoria::registrar('usuario.editar', $usuario, array_slice($antes, 0, 2, true), $despues, null, $yo);
            }
        });
        Permisos::olvidar($usuario);
        if ($cambioEmail) {
            $usuario->sendEmailVerificationNotification();
        }

        return back()->with('success', $cambioEmail ? 'Cuenta actualizada. Se envió un correo para confirmar el email nuevo.' : 'Cuenta actualizada.');
    }

    /** WhatsApp del usuario normalizado (+549…), o null si se dejó vacío. Uno que no es un celular válido da error. */
    private function whatsapp(?string $valor): ?string
    {
        if ($valor === null || trim($valor) === '') {
            return null;
        }
        $n = Telefonos::normalizar($valor, null, true);
        if ($n['estado'] !== 'valido' || $n['normalizado'] === null) {
            throw ValidationException::withMessages(['whatsapp' => $n['mensaje'] ?? 'Escribí un celular válido, con código de área.']);
        }

        return $n['normalizado'];
    }

    public function permiso(Request $request, User $usuario): RedirectResponse
    {
        $yo = $request->user();
        if ($usuario->id === $yo->id) {
            return back()->withErrors(['permiso' => 'No podés cambiar tus propios permisos.']);
        }
        abort_unless($this->puedeGestionar($yo, $usuario, $usuario->rol()), 403, 'No podés modificar esta cuenta.');
        $datos = $request->validate([
            'permiso' => ['required', Rule::in(array_keys(UsuarioPermiso::PERMISOS))],
            'otorgar' => ['required', 'boolean'],
        ]);

        $tenia = UsuarioPermiso::query()->where('user_id', $usuario->id)->where('permiso', $datos['permiso'])->exists();
        if ($tenia !== (bool) $datos['otorgar']) {
            DB::connection(config('database.real'))->transaction(function () use ($usuario, $datos, $yo, $tenia) {
                if ($datos['otorgar']) {
                    UsuarioPermiso::query()->create(['user_id' => $usuario->id, 'permiso' => $datos['permiso'], 'otorgado_por' => $yo->id]);
                } else {
                    UsuarioPermiso::query()->where('user_id', $usuario->id)->where('permiso', $datos['permiso'])->delete();
                }
                Auditoria::registrar('usuario.permiso', $usuario, [$datos['permiso'] => $tenia], [$datos['permiso'] => (bool) $datos['otorgar']], null, $yo);
            });
        }

        return back()->with('success', 'Permisos actualizados.');
    }

    /** Etapa 22: ajuste individual del nivel de autoridad (null vuelve al nivel del rol). */
    public function nivel(Request $request, User $usuario): RedirectResponse
    {
        $yo = $request->user();
        if ($usuario->id === $yo->id) {
            return back()->withErrors(['nivel' => 'No podés cambiar tu propio nivel.']);
        }
        $datos = $request->validate([
            'nivel' => ['nullable', 'integer', 'min:'.Jerarquia::MINIMO, 'max:'.Jerarquia::MAXIMO],
            'motivo' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        Jerarquia::ajustar($usuario, isset($datos['nivel']) ? (int) $datos['nivel'] : null, $yo, $datos['motivo']);

        return back()->with('success', 'Nivel de autoridad actualizado.');
    }

    public function estado(Request $request, User $usuario): RedirectResponse
    {
        $yo = $request->user();
        if ($usuario->id === $yo->id) {
            return back()->withErrors(['activo' => 'No podés desactivar tu propia cuenta.']);
        }
        if (Permisos::esProtegido($usuario)) {
            return back()->withErrors(['activo' => 'La cuenta del superadministrador principal no se puede desactivar.']);
        }
        abort_unless($this->puedeGestionar($yo, $usuario, $usuario->rol()), 403, 'No podés modificar esta cuenta.');
        $datos = $request->validate([
            'activo' => ['required', 'boolean'],
            'motivo' => [Rule::requiredIf(! $request->boolean('activo')), 'nullable', 'string', 'min:5', 'max:500'],
        ], ['motivo.required' => 'Escribí el motivo de la desactivación.', 'motivo.min' => 'El motivo es muy corto.']);

        $activar = (bool) $datos['activo'];
        if ($activar === $usuario->estaActivo()) {
            return back();
        }
        DB::connection(config('database.real'))->transaction(function () use ($usuario, $activar, $datos, $yo) {
            $usuario->forceFill($activar
                ? ['activo' => true, 'desactivado_at' => null, 'desactivado_por' => null]
                : ['activo' => false, 'desactivado_at' => now(), 'desactivado_por' => $yo->id])->save();
            Auditoria::registrar($activar ? 'usuario.activar' : 'usuario.desactivar', $usuario, ['activo' => ! $activar], ['activo' => $activar], $datos['motivo'] ?? null, $yo);
        });
        Permisos::olvidar($usuario);
        if (! $activar) {
            $this->revocarSesiones($usuario);
        }

        return back()->with('success', $activar ? "{$usuario->name} puede volver a entrar." : "{$usuario->name} quedó desactivada y se cerraron sus sesiones.");
    }

    public function cerrarSesiones(Request $request, User $usuario): RedirectResponse
    {
        $yo = $request->user();
        if ($usuario->id === $yo->id) {
            return back()->withErrors(['sesiones' => 'Para cerrar tu sesión usá "Cerrar sesión".']);
        }
        if (Permisos::esProtegido($usuario)) {
            return back()->withErrors(['sesiones' => 'No se pueden cerrar las sesiones del superadministrador principal.']);
        }
        abort_unless($this->puedeGestionar($yo, $usuario, $usuario->rol()), 403, 'No podés modificar esta cuenta.');
        $cerradas = $this->revocarSesiones($usuario);
        Auditoria::registrar('usuario.sesiones', $usuario, null, ['sesiones_cerradas' => $cerradas], null, $yo);

        return back()->with('success', $cerradas === 1 ? 'Se cerró 1 sesión.' : "Se cerraron {$cerradas} sesiones.");
    }

    public function invitacion(Request $request, User $usuario): RedirectResponse
    {
        $yo = $request->user();
        if (! $usuario->estaActivo()) {
            return back()->withErrors(['invitacion' => 'La cuenta está desactivada: activala antes de enviar el enlace.']);
        }
        abort_unless($usuario->id === $yo->id || Permisos::esProtegido($usuario) || $this->puedeGestionar($yo, $usuario, $usuario->rol()), 403);
        $this->enviarEnlace($usuario, $yo);

        return back()->with('success', "Se envió a {$usuario->email} un enlace para elegir la contraseña.");
    }

    /** Envía el enlace (invitación si nunca confirmó el email, restablecimiento si sí). */
    private function enviarEnlace(User $usuario, User $yo): void
    {
        $token = Password::broker()->createToken($usuario);
        if ($usuario->hasVerifiedEmail()) {
            $usuario->sendPasswordResetNotification($token);
        } else {
            $usuario->notify(new InvitacionCuenta($token, $yo->name));
        }
        Auditoria::registrar('usuario.invitacion', $usuario, null, ['tipo' => $usuario->hasVerifiedEmail() ? 'restablecimiento' : 'invitacion'], null, $yo);
    }

    /** Borra las sesiones guardadas e invalida "recordarme". Devuelve cuántas cerró. */
    private function revocarSesiones(User $usuario): int
    {
        $cerradas = DB::connection(config('database.real'))->table('sessions')->where('user_id', $usuario->id)->delete();
        $usuario->forceFill(['remember_token' => Str::random(60)])->save();
        // Sus pestañas dejan de figurar como conectadas.
        UsuarioPresencia::query()->where('user_id', $usuario->id)->whereNull('cerrada_at')->update(['cerrada_at' => now()]);

        return $cerradas;
    }

    private function puedeGestionar(User $yo, User $usuario, ?string $rol): bool
    {
        if ($usuario->id === $yo->id || Permisos::esProtegido($usuario)) {
            return false;
        }

        return $rol !== 'admin_programador' || $yo->esSuperadmin();
    }

    /** @return list<string> */
    private function rolesAsignables(User $yo): array
    {
        return array_values(array_filter(array_keys(Permisos::ROLES), fn ($r) => $r !== 'admin_programador' || $yo->esSuperadmin()));
    }

    private function emailLibre(?int $excepto = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($excepto) {
            $existe = User::on(config('database.real'))->whereRaw('lower(email) = ?', [mb_strtolower((string) $value)])
                ->when($excepto !== null, fn ($q) => $q->where('id', '!=', $excepto))->exists();
            if ($existe) {
                $fail('Ya existe una cuenta con ese email.');
            }
        };
    }

    /** @return array<string, string> */
    private function mensajes(): array
    {
        return [
            'nombre.required' => 'Escribí el nombre.',
            'email.required' => 'Escribí el email.',
            'email.email' => 'Ingresá un email válido.',
            'rol.required' => 'Elegí un rol.',
            'rol.in' => 'Elegí un rol válido.',
        ];
    }
}
