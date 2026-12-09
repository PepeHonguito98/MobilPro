<?php

namespace App\Support\Simulacion\Personal;

use App\Models\SimulacionEmpleado;
use App\Models\User;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Permisos\Permisos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * S6 — Identidad propia de cada empleado virtual.
 *
 * Cada empleado tiene su usuario en la base DEMO (nunca en la real): id fijo
 * ID_BASE + id del empleado, correo «empleadoN@simulacion.invalid», contraseña al azar
 * (no puede iniciar sesión) y un rol de MobilPro guardado en las tablas usuario_roles /
 * usuario_permisos de la demo. Permisos::cache toma el rol de esos usuarios solo de la
 * demo, sin rol implícito: lo que el rol no permite, el empleado no lo puede hacer.
 *
 * S7 — Las tareas exigen las mismas capacidades (Gates) que las rutas de MobilPro:
 * PERMISOS_TAREA. La simulación decide cuándo y quién; el sistema decide si se puede.
 */
final class UsuariosVirtuales
{
    public const ID_BASE = 1_100_000;

    /** Rol de MobilPro que recibe cada rol del simulador si no se elige otro. */
    public const ROL_POR_DEFECTO = [
        'tecnico' => 'tecnico',
        'vendedor' => 'vendedor',
        'recepcion' => 'vendedor', // recibe, entrega y cobra: el «asistente» no cobra
        'administrador' => 'admin_programador', // único rol que registra compras y ajusta stock
    ];

    /** Roles de MobilPro que se pueden asignar a un empleado virtual. */
    public const ROLES_SISTEMA = ['tecnico', 'vendedor', 'asistente', 'socio', 'admin_programador'];

    /**
     * Tarea del simulador => capacidades que exige (las mismas que el middleware "can:" de cada ruta):
     * recepción panel.ordenes.store + panel.clientes.store; venta panel.ventas.store; entrega
     * panel.ordenes.entrega + panel.ordenes.pagos; respuesta a la cotización panel.ordenes.cotizaciones.decidir;
     * diagnóstico panel.ordenes.tomar + panel.ordenes.diagnostico; cotización panel.ordenes.cotizaciones.store;
     * reparación panel.ordenes.reparacion / estado; control panel.ordenes.control-calidad; mercadería
     * panel.finanzas.proveedores.store + panel.inventario.update; ajuste panel.inventario.update.
     */
    public const PERMISOS_TAREA = [
        'recepcion' => ['ordenes.crear', 'clientes.crear'],
        'venta' => ['ventas.crear'],
        'entrega' => ['ordenes.entregar', 'ordenes.cobrar'],
        'aprobacion' => ['cotizaciones.aprobar'],
        'reclamo' => ['clientes.ver'],
        'diagnostico' => ['ordenes.tomar', 'ordenes.trabajar'],
        'cotizacion' => ['cotizaciones.crear'],
        'reparacion' => ['ordenes.trabajar'],
        'control_calidad' => ['ordenes.control_calidad'],
        'mercaderia' => ['finanzas.registrar', 'inventario.editar'],
        'ajuste' => ['inventario.editar'],
        'supervision' => ['ordenes.supervisar'],
    ];

    /** Roles de los actores compartidos de la demo (los que usaban todos antes de S6). */
    public const ROLES_ACTORES = ['administrador' => 'admin_programador', 'tecnico' => 'tecnico', 'vendedor' => 'vendedor', 'recepcion' => 'vendedor'];

    public static function idPara(SimulacionEmpleado|int $e): int
    {
        return self::ID_BASE + ($e instanceof SimulacionEmpleado ? $e->id : $e);
    }

    public static function esVirtual(User|int|null $u): bool
    {
        $id = $u instanceof User ? $u->id : $u;

        return $id !== null && $id >= self::ID_BASE;
    }

    /**
     * Crea o actualiza el usuario del empleado (en la demo) con su rol, y lo deja como su actor.
     * Idempotente: se puede llamar cada vez que cambia el empleado.
     */
    public static function asegurar(SimulacionEmpleado $e, ?string $rolSistema = null): User
    {
        $db = DB::connection(ModoDemo::CONEXION);
        $id = self::idPara($e);
        $rol = $rolSistema ?? self::rolGuardado($id) ?? self::ROL_POR_DEFECTO[$e->rol] ?? null;
        if (! in_array($rol, self::ROLES_SISTEMA, true)) {
            throw ValidationException::withMessages(['rol_sistema' => 'Elegí un rol de MobilPro válido.']);
        }
        $ahora = now();
        $datos = ['name' => mb_substr($e->nombreCompleto(), 0, 255), 'activo' => $e->estado_laboral === 'activo', 'updated_at' => $ahora];
        if ($db->table('users')->where('id', $id)->exists()) {
            $db->table('users')->where('id', $id)->update($datos);
        } else {
            $db->table('users')->insert($datos + ['id' => $id, 'email' => "empleado{$e->id}@simulacion.invalid",
                'password' => Hash::make(Str::random(64)), 'created_at' => $ahora]);
        }
        $db->table('usuario_roles')->updateOrInsert(['user_id' => $id], ['rol' => $rol, 'updated_at' => $ahora, 'created_at' => $ahora]);
        if ((int) $e->actor_id !== $id) {
            $e->forceFill(['actor_id' => $id])->save();
        }
        $u = User::on(ModoDemo::CONEXION)->findOrFail($id);
        Permisos::olvidar($u);

        return $u;
    }

    /** Rol de MobilPro guardado para un usuario de la demo (o null). */
    public static function rolGuardado(int $userId): ?string
    {
        return DB::connection(ModoDemo::CONEXION)->table('usuario_roles')->where('user_id', $userId)->value('rol');
    }

    public static function rolDe(SimulacionEmpleado $e): ?string
    {
        return self::rolGuardado(self::idPara($e));
    }

    /** Todos los empleados con su usuario (después de un reinicio de la demo o de empleados anteriores a S6). */
    public static function asegurarTodos(array $roles = []): int
    {
        $n = 0;
        foreach (SimulacionEmpleado::query()->orderBy('id')->get() as $e) {
            self::asegurar($e, $roles[self::idPara($e)] ?? null);
            $n++;
        }

        return $n;
    }

    /** Empleados que todavía operan con un actor compartido (creados antes de S6): pasan a tener su usuario. */
    public static function asegurarPendientes(): int
    {
        $n = 0;
        foreach (SimulacionEmpleado::query()->where(fn ($q) => $q->whereNull('actor_id')->orWhere('actor_id', '<', self::ID_BASE))->orderBy('id')->get() as $e) {
            self::asegurar($e);
            $n++;
        }
        if ($n > 0) {
            self::rolesActores();
        }

        return $n;
    }

    /** Roles de los actores compartidos en la demo (idempotente). */
    public static function rolesActores(): void
    {
        $db = DB::connection(ModoDemo::CONEXION);
        if (! $db->getSchemaBuilder()->hasTable('usuario_roles')) {
            return;
        }
        foreach (PreparadorDemo::ACTORES as $id => [, $rol]) {
            if ($db->table('users')->where('id', $id)->exists() && $db->table('usuario_roles')->where('user_id', $id)->doesntExist()) {
                $db->table('usuario_roles')->insert(['user_id' => $id, 'rol' => self::ROLES_ACTORES[$rol], 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /** @return list<string> capacidades que le faltan al usuario para la tarea (vacía si puede). */
    public static function faltantes(User $u, string $tarea): array
    {
        return array_values(array_filter(self::PERMISOS_TAREA[$tarea] ?? [], fn ($c) => ! Gate::forUser($u)->allows($c)));
    }

    /** @throws ValidationException si el rol del usuario no permite la tarea. */
    public static function exigir(User $u, string $tarea): void
    {
        if (($f = self::faltantes($u, $tarea)) !== []) {
            throw ValidationException::withMessages(['permiso' => 'Sin permiso en MobilPro para '.mb_strtolower(CatalogoPersonal::TAREAS[$tarea]['texto'] ?? $tarea)
                .' (rol «'.(Permisos::ROLES[Permisos::rol($u) ?? ''][0] ?? 'sin rol').'»: falta '.implode(', ', $f).').']);
        }
    }

    /**
     * S9 — Tareas que hoy no puede hacer nadie: ningún empleado activo tiene la capacidad, o los
     * que la tienen no tienen el permiso de MobilPro. Esos clientes u órdenes quedarían sin atender.
     *
     * @return list<array{tarea: string, texto: string, motivo: string}>
     */
    public static function sinCobertura(): array
    {
        $activos = SimulacionEmpleado::query()->where('estado_laboral', 'activo')->orderBy('id')->get();
        if ($activos->isEmpty()) {
            return [];
        }
        $usuarios = User::query()->whereIn('id', $activos->pluck('actor_id')->filter())->get()->keyBy('id');
        $faltan = [];
        foreach (CatalogoPersonal::TAREAS as $tarea => $def) {
            $conCapacidad = $activos->filter(fn ($e) => $e->puede($def['capacidad']));
            if ($conCapacidad->isEmpty()) {
                $faltan[] = ['tarea' => $tarea, 'texto' => $def['texto'], 'motivo' => 'ningún empleado activo tiene esa capacidad'];

                continue;
            }
            $conPermiso = $conCapacidad->filter(fn ($e) => isset($usuarios[$e->actor_id]) && self::faltantes($usuarios[$e->actor_id], $tarea) === []);
            if ($conPermiso->isEmpty()) {
                $faltan[] = ['tarea' => $tarea, 'texto' => $def['texto'], 'motivo' => 'quienes la tienen no tienen permiso en MobilPro ('.implode(', ', self::PERMISOS_TAREA[$tarea] ?? []).')'];
            }
        }

        return $faltan;
    }

    /** Para el formulario: roles de MobilPro y qué tareas permite cada uno. */
    public static function paraFormulario(): array
    {
        return [
            'roles' => collect(self::ROLES_SISTEMA)->map(fn ($r) => ['valor' => $r, 'texto' => Permisos::ROLES[$r][0],
                'tareas' => collect(self::PERMISOS_TAREA)->filter(fn ($caps) => self::rolPermite($r, $caps))->keys()->values()->all(),
                // Capacidades del simulador cuyas tareas permite este rol (todas las de esa capacidad).
                'capacidades' => collect(CatalogoPersonal::CAPACIDADES)->keys()->filter(fn ($cap) => collect(CatalogoPersonal::TAREAS)
                    ->filter(fn ($t) => $t['capacidad'] === $cap)->keys()->every(fn ($tarea) => self::rolPermite($r, self::PERMISOS_TAREA[$tarea] ?? [])))->values()->all()])->all(),
            'por_defecto' => self::ROL_POR_DEFECTO,
        ];
    }

    /** @param  list<string>  $capacidades */
    public static function rolPermite(string $rol, array $capacidades): bool
    {
        $delRol = Permisos::ROLES[$rol][2] ?? [];

        return $delRol === '*' || array_diff($capacidades, $delRol) === [];
    }
}
