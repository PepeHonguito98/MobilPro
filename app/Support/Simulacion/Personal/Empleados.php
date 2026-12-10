<?php

namespace App\Support\Simulacion\Personal;

use App\Models\SimulacionAsignacion;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEmpleadoTarea;
use App\Models\SimulacionJornada;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Permisos\Permisos;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\RegistroEventos;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Alta, edición, activación y desactivación de empleados virtuales (etapa R3).
 *
 * Un empleado virtual NO es un usuario: no se crea ninguna cuenta ni se toca ningún rol
 * o permiso real. Para operar con los servicios del sistema usa la identidad de un actor
 * de la demo de su mismo rol (los actores existen solo en la base demo y no pueden
 * iniciar sesión); los eventos y resultados quedan a nombre del empleado.
 */
final class Empleados
{
    public static function reglas(?string $rol): array
    {
        $hora = 'regex:/^([01]\d|2[0-3]):[0-5]\d$/';
        $admite = CatalogoPersonal::ROLES[$rol]['admite'] ?? [];

        return [
            'nombre' => ['required', 'string', 'max:60'],
            'apellido' => ['required', 'string', 'max:60'],
            'rol' => ['required', Rule::in(array_keys(CatalogoPersonal::ROLES))],
            'capacidades' => ['required', 'array', 'min:1'],
            'capacidades.*' => [Rule::in($admite)],
            'especialidades' => ['nullable', 'array'],
            'especialidades.*' => [Rule::in(array_keys(CatalogoPersonal::ESPECIALIDADES))],
            'habilidades' => ['nullable', 'array'],
            'habilidades.*' => ['integer', 'min:1', 'max:5'],
            'experiencia_meses' => ['required', 'integer', 'min:0', 'max:600'],
            'autonomia' => ['required', 'integer', 'min:1', 'max:5'],
            'productividad' => ['required', 'integer', 'min:50', 'max:150'],
            'dificultad_maxima' => ['required', 'integer', 'min:1', 'max:5'],
            'max_ordenes' => ['required', 'integer', 'min:1', 'max:30'],
            'horario' => ['required', 'array'],
            'horario.dias' => ['required', 'array'],
            'horario.dias.*' => ['nullable', 'array'],
            'horario.dias.*.entrada' => ['nullable', $hora],
            'horario.dias.*.salida' => ['nullable', $hora],
            'horario.descanso' => ['nullable', 'array'],
            'horario.descanso.inicio' => ['nullable', $hora],
            'horario.descanso.minutos' => ['nullable', 'integer', 'min:0', 'max:180'],
            'horario.descanso.pago' => ['nullable', 'boolean'],
            'asistencia_pct' => ['required', 'integer', 'min:50', 'max:100'],
            'puntualidad_pct' => ['required', 'integer', 'min:50', 'max:100'],
            'permite_extra' => ['required', 'boolean'],
            'max_extra_min' => ['required', 'integer', 'min:0', 'max:240'],
            'objetivos' => ['nullable', 'array', 'max:6'],
            'objetivos.*.tipo' => ['required', Rule::in(array_keys(CatalogoPersonal::OBJETIVOS))],
            'objetivos.*.meta' => ['required', 'numeric', 'gt:0'],
            'objetivos.*.bono' => ['required', 'numeric', 'min:0'],
            'modalidad' => ['required', Rule::in(array_keys(CatalogoPersonal::MODALIDADES))],
            'sueldo' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'comisiones' => ['nullable', 'array'],
            'comisiones.ventas_pct' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'comisiones.reparaciones_pct' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'comisiones.por_orden' => ['nullable', 'numeric', 'min:0'],
            'bono_presentismo' => ['nullable', 'numeric', 'min:0'],
            'estado_laboral' => ['nullable', Rule::in(array_keys(CatalogoPersonal::ESTADOS))],
            'notas' => ['nullable', 'string', 'max:500'],
            // S6: rol de MobilPro de su usuario (vacío: el que corresponde a su rol en el simulador).
            'rol_sistema' => ['nullable', Rule::in(UsuariosVirtuales::ROLES_SISTEMA)],
        ];
    }

    public const MENSAJES = [
        'capacidades.required' => 'Elegí al menos una capacidad.',
        'capacidades.min' => 'Elegí al menos una capacidad.',
        'capacidades.*.in' => 'Esa capacidad no corresponde al rol elegido.',
        'sueldo.required' => 'Indicá el sueldo (o el valor de la jornada o de la hora, según la modalidad).',
        'sueldo.gt' => 'El sueldo tiene que ser mayor que cero.',
        'horario.dias.*.entrada.regex' => 'Hora no válida (HH:MM).',
        'horario.dias.*.salida.regex' => 'Hora no válida (HH:MM).',
    ];

    /** Valida y normaliza. @throws ValidationException */
    public static function validar(array $datos): array
    {
        $v = Validator::make($datos, self::reglas($datos['rol'] ?? null), self::MENSAJES);
        $v->after(function ($v) use ($datos) {
            $dias = $datos['horario']['dias'] ?? [];
            $alguno = false;
            foreach ($dias as $d => $h) {
                if (! is_array($h) || (empty($h['entrada']) && empty($h['salida']))) {
                    continue;
                }
                if (empty($h['entrada']) || empty($h['salida'])) {
                    $v->errors()->add("horario.dias.{$d}", 'Indicá la entrada y la salida (o dejá el día sin trabajo).');

                    continue;
                }
                $alguno = true;
                if ($h['salida'] <= $h['entrada']) {
                    $v->errors()->add("horario.dias.{$d}.salida", 'La salida tiene que ser posterior a la entrada.');
                }
            }
            if (! $alguno) {
                $v->errors()->add('horario.dias', 'Indicá al menos un día laboral.');
            }
            if (! empty($datos['permite_extra']) && (int) ($datos['max_extra_min'] ?? 0) <= 0) {
                $v->errors()->add('max_extra_min', 'Si hace horas extra, indicá el máximo de minutos por día.');
            }
        });
        $d = $v->validate();

        $dias = [];
        foreach (range(1, 7) as $i) {
            $h = $d['horario']['dias'][$i] ?? $d['horario']['dias'][(string) $i] ?? null;
            $dias[(string) $i] = is_array($h) && ! empty($h['entrada']) ? ['entrada' => $h['entrada'], 'salida' => $h['salida']] : null;
        }
        $desc = $d['horario']['descanso'] ?? [];
        $habilidades = [];
        foreach (array_keys(CatalogoPersonal::HABILIDADES) as $h) {
            $habilidades[$h] = (int) ($d['habilidades'][$h] ?? 3);
        }

        return [
            'nombre' => trim($d['nombre']), 'apellido' => trim($d['apellido']), 'rol' => $d['rol'],
            'capacidades' => array_values(array_unique($d['capacidades'])),
            // Las especialidades técnicas solo valen para técnicos.
            'especialidades' => $d['rol'] === 'tecnico' ? array_values(array_unique($d['especialidades'] ?? [])) : [],
            'habilidades' => $habilidades,
            'experiencia_meses' => (int) $d['experiencia_meses'], 'autonomia' => (int) $d['autonomia'], 'productividad' => (int) $d['productividad'],
            'dificultad_maxima' => (int) $d['dificultad_maxima'], 'max_ordenes' => (int) $d['max_ordenes'],
            'horario' => ['dias' => $dias, 'descanso' => ['inicio' => $desc['inicio'] ?? null, 'minutos' => (int) ($desc['minutos'] ?? 0), 'pago' => (bool) ($desc['pago'] ?? false)]],
            'asistencia_pct' => (int) $d['asistencia_pct'], 'puntualidad_pct' => (int) $d['puntualidad_pct'],
            'permite_extra' => (bool) $d['permite_extra'], 'max_extra_min' => (bool) $d['permite_extra'] ? (int) $d['max_extra_min'] : 0,
            'objetivos' => array_values(array_map(fn ($o) => ['tipo' => $o['tipo'], 'meta' => (float) $o['meta'], 'bono' => Nomina::redondear((string) $o['bono'])], $d['objetivos'] ?? [])),
            'modalidad' => $d['modalidad'], 'sueldo' => Nomina::redondear((string) $d['sueldo']),
            'comisiones' => ['ventas_pct' => (float) ($d['comisiones']['ventas_pct'] ?? 0), 'reparaciones_pct' => (float) ($d['comisiones']['reparaciones_pct'] ?? 0),
                'por_orden' => Nomina::redondear((string) ($d['comisiones']['por_orden'] ?? 0))],
            'bono_presentismo' => Nomina::redondear((string) ($d['bono_presentismo'] ?? 0)),
            'estado_laboral' => $d['estado_laboral'] ?? 'activo',
            'notas' => $d['notas'] ?? null,
            'rol_sistema' => $d['rol_sistema'] ?? null,
        ];
    }

    public static function crear(array $datos, ?User $usuario = null): SimulacionEmpleado
    {
        ControlMotor::exigirPermiso($usuario);
        $d = self::validar($datos);

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($d) {
            $rolSistema = $d['rol_sistema'];
            unset($d['rol_sistema']);
            $e = SimulacionEmpleado::query()->create($d + ['uuid' => (string) Str::uuid(), 'actor_id' => self::actorPara($d['rol'])]);
            // S6: su propio usuario en la demo, con su rol de MobilPro.
            UsuariosVirtuales::asegurar($e, $rolSistema);
            RegistroEventos::sistema("Alta de empleado virtual: {$e->etiqueta()}", self::resumen($e), 'personal', 'personal.alta');

            return $e;
        });
    }

    public static function actualizar(SimulacionEmpleado $e, array $datos, ?User $usuario = null): SimulacionEmpleado
    {
        ControlMotor::exigirPermiso($usuario);
        $d = self::validar($datos);

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($e, $d) {
            $e = SimulacionEmpleado::query()->lockForUpdate()->findOrFail($e->id);
            $estadoAntes = $e->estado_laboral;
            $rolSistema = $d['rol_sistema'];
            unset($d['rol_sistema']);
            // Cambió el rol del simulador sin elegir uno de MobilPro: toma el que le corresponde al nuevo.
            if ($rolSistema === null && $d['rol'] !== $e->rol) {
                $rolSistema = UsuariosVirtuales::ROL_POR_DEFECTO[$d['rol']];
            }
            $e->fill($d)->save();
            UsuariosVirtuales::asegurar($e, $rolSistema);
            if ($estadoAntes !== $e->estado_laboral && $e->estado_laboral !== 'activo') {
                self::liberarTarea($e, 'Cambió su estado laboral a «'.CatalogoPersonal::ESTADOS[$e->estado_laboral].'»');
            }
            RegistroEventos::sistema("Se modificó el empleado virtual {$e->etiqueta()}", self::resumen($e), 'personal', 'personal.edicion');

            return $e;
        });
    }

    /** Activar o desactivar (o cambiar el estado laboral). Una tarea en curso se cancela sin hacer la operación. */
    public static function cambiarEstado(SimulacionEmpleado $e, string $estado, ?User $usuario = null): string
    {
        ControlMotor::exigirPermiso($usuario);
        if (! isset(CatalogoPersonal::ESTADOS[$estado])) {
            throw ValidationException::withMessages(['estado' => 'Estado laboral no válido.']);
        }

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($e, $estado) {
            $e = SimulacionEmpleado::query()->lockForUpdate()->findOrFail($e->id);
            if ($e->estado_laboral === $estado) {
                throw ValidationException::withMessages(['estado' => 'El empleado ya está en ese estado.']);
            }
            $e->fill(['estado_laboral' => $estado])->save();
            // S6: su usuario queda activo solo mientras el empleado está activo.
            UsuariosVirtuales::asegurar($e);
            $extra = $estado !== 'activo' ? self::liberarTarea($e, 'Pasó a «'.CatalogoPersonal::ESTADOS[$estado].'»') : '';
            RegistroEventos::sistema(($estado === 'activo' ? 'Se activó a ' : ($estado === 'inactivo' ? 'Se desactivó a ' : 'Cambió el estado laboral de ')).$e->etiqueta(),
                CatalogoPersonal::ESTADOS[$estado].$extra, 'personal', 'personal.estado');

            return "{$e->nombreCompleto()}: ".CatalogoPersonal::ESTADOS[$estado].'.'.$extra;
        });
    }

    /** Cancela la tarea en curso (la operación no se hizo: la orden o el cliente quedan para otro). */
    public static function liberarTarea(SimulacionEmpleado $e, string $motivo): string
    {
        $t = SimulacionEmpleadoTarea::query()->where('empleado_activo', $e->id)->first();
        if ($t === null) {
            return '';
        }
        $t->fill(['estado' => 'cancelada', 'clave_activa' => null, 'empleado_activo' => null, 'fin' => SimulacionReloj::actual()->instante,
            'resultado' => 'Cancelada: '.$motivo])->save();
        if ($t->sujeto_type === 'cliente_espera') {
            DB::connection(ModoDemo::CONEXION)->table('simulacion_clientes_espera')->where('id', $t->sujeto_id)->where('estado', 'atendiendo')
                ->update(['estado' => 'esperando', 'empleado_id' => null]);
        }

        return ' Su tarea en curso ('.(CatalogoPersonal::TAREAS[$t->tipo]['texto'] ?? $t->tipo).') se canceló sin hacer la operación.';
    }

    /** Actor de la demo con el que opera: el de su rol con menos empleados asignados. */
    public static function actorPara(string $rol, ?int $excepto = null): int
    {
        $actores = collect(PreparadorDemo::ACTORES)->filter(fn ($a) => $a[1] === $rol)->keys()->all();
        if ($actores === []) {
            throw ValidationException::withMessages(['rol' => 'La demo no tiene actores para ese rol (php artisan demo:preparar).']);
        }
        $uso = SimulacionEmpleado::query()->whereIn('actor_id', $actores)->when($excepto, fn ($q) => $q->where('id', '!=', $excepto))
            ->selectRaw('actor_id, count(*) as n')->groupBy('actor_id')->pluck('n', 'actor_id');

        return collect($actores)->sortBy(fn ($id) => [(int) ($uso[$id] ?? 0), $id])->first();
    }

    /** @return array{id: int, email: string, rol: ?string, rol_texto: string, activo: bool, sin_permiso: list<string>}|null */
    public static function usuario(SimulacionEmpleado $e): ?array
    {
        $u = UsuariosVirtuales::esVirtual($e->actor_id) ? User::query()->find($e->actor_id) : null;
        if ($u === null) {
            return null;
        }
        $rol = Permisos::rol($u);
        $activo = (bool) ($u->activo ?? true);
        $sinPermiso = [];
        foreach (CatalogoPersonal::TAREAS as $tarea => $def) {
            // Un usuario inactivo (licencia, vacaciones…) no tiene ningún permiso mientras dure: acá se
            // informa lo que su ROL no permite, no la suspensión temporal.
            $falta = $activo ? UsuariosVirtuales::faltantes($u, $tarea) !== [] : ! ($rol !== null && UsuariosVirtuales::rolPermite($rol, UsuariosVirtuales::PERMISOS_TAREA[$tarea] ?? []));
            if ($e->puede($def['capacidad']) && $falta) {
                $sinPermiso[] = $def['texto'];
            }
        }

        return ['id' => $u->id, 'email' => $u->email, 'rol' => $rol, 'rol_texto' => Permisos::ROLES[$rol ?? ''][0] ?? 'Sin rol', 'activo' => $activo,
            'sin_permiso' => $sinPermiso];
    }

    private static function resumen(SimulacionEmpleado $e): string
    {
        return sprintf('%s · %s · experiencia %d meses · autonomía %d/5 · productividad %d %%', CatalogoPersonal::ROLES[$e->rol]['texto'],
            CatalogoPersonal::MODALIDADES[$e->modalidad], $e->experiencia_meses, $e->autonomia, $e->productividad);
    }

    /**
     * Plantel de ejemplo (solo si no hay empleados): dos técnicos de distinto nivel,
     * recepción, venta y administración. Los importes son de EJEMPLO y se editan después.
     */
    public static function plantelEjemplo(?User $usuario = null): int
    {
        ControlMotor::exigirPermiso($usuario);
        if (SimulacionEmpleado::query()->exists()) {
            throw ValidationException::withMessages(['plantel' => 'Ya hay empleados virtuales: el plantel de ejemplo solo se carga con la lista vacía.']);
        }
        $h = CatalogoPersonal::horarioInicial();
        $base = ['horario' => $h, 'asistencia_pct' => 97, 'puntualidad_pct' => 90, 'permite_extra' => false, 'max_extra_min' => 0, 'objetivos' => [],
            'comisiones' => [], 'bono_presentismo' => 0, 'estado_laboral' => 'activo', 'max_ordenes' => 6, 'dificultad_maxima' => 5,
            'notas' => 'Plantel de ejemplo: nombres e importes ficticios, editables.'];
        $plantel = [
            ['nombre' => 'Martín', 'apellido' => 'Herrera', 'rol' => 'tecnico', 'capacidades' => ['diagnostico', 'reparacion', 'control_calidad'],
                'especialidades' => ['pantallas', 'placa'], 'habilidades' => ['tecnica' => 5, 'atencion' => 3, 'ventas' => 2, 'administracion' => 3, 'calidad' => 4],
                'experiencia_meses' => 84, 'autonomia' => 5, 'productividad' => 115, 'max_ordenes' => 8, 'permite_extra' => true, 'max_extra_min' => 60,
                'objetivos' => [['tipo' => 'reparaciones', 'meta' => 60, 'bono' => 50000]], 'modalidad' => 'mensual', 'sueldo' => 1200000,
                'comisiones' => ['reparaciones_pct' => 5]],
            ['nombre' => 'Sofía', 'apellido' => 'Medina', 'rol' => 'tecnico', 'capacidades' => ['diagnostico', 'reparacion', 'control_calidad'],
                'especialidades' => [], 'habilidades' => ['tecnica' => 2, 'atencion' => 3, 'ventas' => 2, 'administracion' => 2, 'calidad' => 3],
                'experiencia_meses' => 4, 'autonomia' => 2, 'productividad' => 85, 'dificultad_maxima' => 4, 'max_ordenes' => 4, 'modalidad' => 'mensual', 'sueldo' => 850000],
            ['nombre' => 'Camila', 'apellido' => 'Ríos', 'rol' => 'recepcion', 'capacidades' => ['recepcion', 'entrega', 'atencion', 'venta', 'cotizacion'],
                'habilidades' => ['tecnica' => 2, 'atencion' => 5, 'ventas' => 3, 'administracion' => 3, 'calidad' => 2],
                'experiencia_meses' => 30, 'autonomia' => 4, 'productividad' => 100, 'modalidad' => 'mensual', 'sueldo' => 900000, 'bono_presentismo' => 40000],
            ['nombre' => 'Julián', 'apellido' => 'Sosa', 'rol' => 'vendedor', 'capacidades' => ['venta', 'entrega'],
                'habilidades' => ['tecnica' => 1, 'atencion' => 4, 'ventas' => 4, 'administracion' => 2, 'calidad' => 2],
                'experiencia_meses' => 18, 'autonomia' => 3, 'productividad' => 100, 'modalidad' => 'jornal', 'sueldo' => 35000,
                'comisiones' => ['ventas_pct' => 3], 'objetivos' => [['tipo' => 'ventas_cantidad', 'meta' => 80, 'bono' => 30000]]],
            ['nombre' => 'Paula', 'apellido' => 'Castro', 'rol' => 'administrador', 'capacidades' => ['mercaderia', 'ajuste_stock', 'supervision', 'atencion'],
                'habilidades' => ['tecnica' => 3, 'atencion' => 4, 'ventas' => 3, 'administracion' => 5, 'calidad' => 3],
                'experiencia_meses' => 120, 'autonomia' => 5, 'productividad' => 105, 'modalidad' => 'mensual', 'sueldo' => 1400000],
        ];
        foreach ($plantel as $p) {
            self::crear(array_merge($base, $p), $usuario);
        }

        return count($plantel);
    }

    /** Un empleado para el panel: configuración, situación actual e indicadores de la corrida. */
    public static function paraMostrar(SimulacionEmpleado $e, ?int $corridaId, ?CarbonImmutable $ahora): array
    {
        $tarea = SimulacionEmpleadoTarea::query()->where('empleado_activo', $e->id)->first();
        $zona = Nomina::zona();
        $hoy = $ahora && $corridaId ? SimulacionJornada::query()->where('corrida_id', $corridaId)->where('empleado_id', $e->id)
            ->whereDate('fecha', $ahora->setTimezone($zona)->format('Y-m-d'))->first() : null;
        $stats = $corridaId ? SimulacionEmpleadoTarea::query()->where('corrida_id', $corridaId)->where('empleado_id', $e->id)
            ->selectRaw("sum(case when estado = 'completada' then 1 else 0 end) as completadas, sum(case when con_error then 1 else 0 end) as errores, "
                .'sum(case when requiere_intervencion then 1 else 0 end) as intervenciones, sum(coalesce(minutos_reales, 0)) as minutos')
            ->first() : null;
        $horas = $corridaId ? (int) SimulacionJornada::query()->where('corrida_id', $corridaId)->where('empleado_id', $e->id)->sum('minutos_trabajados') / 60 : 0;
        $completadas = (int) ($stats->completadas ?? 0);

        return $e->only(['id', 'nombre', 'apellido', 'rol', 'capacidades', 'especialidades', 'habilidades', 'experiencia_meses', 'autonomia', 'productividad',
            'dificultad_maxima', 'max_ordenes', 'horario', 'asistencia_pct', 'puntualidad_pct', 'permite_extra', 'max_extra_min', 'objetivos', 'modalidad',
            'comisiones', 'estado_laboral', 'notas']) + [
                'sueldo' => (string) $e->sueldo,
                'bono_presentismo' => (string) $e->bono_presentismo,
                'nombre_completo' => $e->nombreCompleto(),
                'rol_texto' => CatalogoPersonal::ROLES[$e->rol]['texto'] ?? $e->rol,
                'estado_texto' => CatalogoPersonal::ESTADOS[$e->estado_laboral] ?? $e->estado_laboral,
                'modalidad_texto' => CatalogoPersonal::MODALIDADES[$e->modalidad] ?? $e->modalidad,
                'actor' => PreparadorDemo::ACTORES[$e->actor_id][0] ?? null,
                // S6/S7: su usuario de la demo, su rol de MobilPro y las tareas que su rol no le permite.
                'usuario' => self::usuario($e),
                'tarea' => $tarea ? [
                    'tipo' => CatalogoPersonal::TAREAS[$tarea->tipo]['texto'] ?? $tarea->tipo, 'estado' => $tarea->estado,
                    'referencia' => $tarea->datos['referencia'] ?? null, 'fin_previsto' => $tarea->fin_previsto?->toIso8601String(),
                ] : null,
                'hoy' => $hoy ? ['asistencia' => CatalogoPersonal::ASISTENCIAS[$hoy->asistencia] ?? $hoy->asistencia, 'clave' => $hoy->asistencia,
                    'entrada' => $hoy->entrada?->setTimezone($zona)->format('H:i'), 'salida' => $hoy->salida_prevista?->setTimezone($zona)->format('H:i')] : null,
                'indicadores' => [
                    'completadas' => $completadas, 'errores' => (int) ($stats->errores ?? 0), 'intervenciones' => (int) ($stats->intervenciones ?? 0),
                    'horas' => round($horas, 1), 'por_hora' => $horas > 0 ? round($completadas / $horas, 2) : null,
                ],
            ];
    }

    /** Órdenes abiertas de las que el empleado es responsable en la simulación. */
    public static function carga(SimulacionEmpleado $e): int
    {
        return SimulacionAsignacion::query()->where('empleado_id', $e->id)
            ->whereIn('orden_id', fn ($q) => $q->select('id')->from('ordenes_reparacion')->whereNotIn('estado', ['entregado', 'listo_para_retirar', 'sin_reparacion', 'cancelado', 'abandonada']))
            ->count();
    }
}
