<?php

namespace App\Support\Simulacion\Personal;

use App\Models\SimulacionEmpleadoTarea;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\RegistroEventos;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Configuración general del personal virtual (etapas R3–R5): modo empleados, pausa del
 * comportamiento y reglas de nómina. Todo en la base de demostración.
 *
 * - Modo empleados apagado: el simulador sigue como en R0–R2 (operaciones por escenario).
 * - Modo empleados encendido: las operaciones las hacen los empleados virtuales, según su
 *   horario, capacidades y comportamiento; los clientes llegan al ritmo de la corrida.
 * - Pausa del comportamiento: los empleados no toman ni terminan tareas; al reanudar, las
 *   tareas en curso se corren lo que duró la pausa (no se pierde su estado ni su avance).
 */
final class Personal
{
    private static ?bool $migrado = null;

    public static function migrado(): bool
    {
        return self::$migrado ??= Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_personal');
    }

    public static function olvidar(): void
    {
        self::$migrado = null;
    }

    /** ¿Las operaciones las hacen los empleados virtuales? */
    public static function modoEmpleados(): bool
    {
        return self::migrado() && SimulacionPersonal::actual()->activo;
    }

    public static function reglas(): array
    {
        return [
            'activo' => ['sometimes', 'boolean'],
            'config' => ['sometimes', 'array'],
            'config.recargo_extra_pct' => ['sometimes', 'numeric', 'min:0', 'max:300'],
            'config.regla_ausencia' => ['sometimes', Rule::in(['descontar', 'pagar'])],
            'config.feriado_pago' => ['sometimes', 'boolean'],
            'config.tolerancia_tarde_min' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'config.descontar_tarde' => ['sometimes', 'boolean'],
            'config.cargas_sociales_pct' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'config.max_tardes_presentismo' => ['sometimes', 'integer', 'min:0', 'max:31'],
            'config.tolerancia_espera_min' => ['sometimes', 'integer', 'min:5', 'max:480'],
            'config.max_decisiones_por_paso' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'config.umbral_stock' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'config.dias_conteo' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'config.espera_intervencion_min' => ['sometimes', 'integer', 'min:5', 'max:480'],
            'config.tipo_cambio_base' => ['sometimes', 'numeric', 'min:1', 'max:1000000'],
            'config.costo_estimado_pct' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'config.costo_dolarizado' => ['sometimes', 'boolean'],
            'config.plazo_pago_proveedor_dias' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'config.gasto_fijo_diario' => ['sometimes', 'numeric', 'min:0', 'max:100000000'],
        ];
    }

    /** Guarda el modo y las reglas. Encender el modo empieza la asistencia en la hora virtual actual. */
    public static function configurar(array $datos, ?User $usuario = null): SimulacionPersonal
    {
        ControlMotor::exigirPermiso($usuario);
        $d = Validator::make($datos, self::reglas())->validate();

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($d) {
            $p = SimulacionPersonal::paraActualizar();
            $antes = $p->activo;
            if (isset($d['config'])) {
                $p->config = array_merge(CatalogoPersonal::CONFIG_INICIAL, $p->config ?? [], array_intersect_key($d['config'], CatalogoPersonal::CONFIG_INICIAL));
            }
            if (array_key_exists('activo', $d)) {
                $p->activo = (bool) $d['activo'];
                if ($p->activo && ! $antes) {
                    // La asistencia empieza ahora (hora virtual), no en el pasado de la corrida.
                    $r = SimulacionReloj::actual();
                    $p->fill(['corrida_id' => $r->corrida_id, 'procesado_hasta' => $r->instante]);
                }
            }
            $p->save();
            if (array_key_exists('activo', $d) && $p->activo !== $antes) {
                RegistroEventos::sistema($p->activo ? 'Los empleados virtuales manejan la operación' : 'Se apagó el modo empleados',
                    $p->activo ? 'Las operaciones las hacen los empleados según su horario y comportamiento.' : 'El simulador vuelve a operar por escenario.',
                    'personal', 'personal.modo');
            }

            return $p;
        });
    }

    /** Pausa el comportamiento de los empleados (sin detener el motor ni el reloj). */
    public static function pausar(?User $usuario = null): string
    {
        ControlMotor::exigirPermiso($usuario);

        return DB::connection(ModoDemo::CONEXION)->transaction(function () {
            $p = SimulacionPersonal::paraActualizar();
            if ($p->pausado) {
                throw ValidationException::withMessages(['accion' => 'El comportamiento de los empleados ya está en pausa.']);
            }
            $p->fill(['pausado' => true, 'pausado_desde' => SimulacionReloj::actual()->instante])->save();
            RegistroEventos::sistema('Se pausó el comportamiento de los empleados', 'Las tareas en curso quedan congeladas.', 'personal', 'personal.pausa');

            return 'Comportamiento de los empleados en pausa. Las tareas en curso quedan congeladas.';
        });
    }

    /** Reanuda: las tareas en curso se corren lo que duró la pausa (en tiempo virtual). */
    public static function reanudar(?User $usuario = null): string
    {
        ControlMotor::exigirPermiso($usuario);

        return DB::connection(ModoDemo::CONEXION)->transaction(function () {
            $p = SimulacionPersonal::paraActualizar();
            if (! $p->pausado) {
                throw ValidationException::withMessages(['accion' => 'El comportamiento de los empleados no está en pausa.']);
            }
            $ahora = SimulacionReloj::actual()->instante;
            $segundos = ($p->pausado_desde && $ahora) ? max(0, CarbonImmutable::instance($ahora)->getTimestamp() - CarbonImmutable::instance($p->pausado_desde)->getTimestamp()) : 0;
            $corridas = 0;
            if ($segundos > 0) {
                foreach (SimulacionEmpleadoTarea::query()->whereIn('estado', ['en_curso', 'intervencion'])->get() as $t) {
                    $t->fill([
                        'inicio' => CarbonImmutable::instance($t->inicio)->addSeconds($segundos),
                        'fin_previsto' => $t->fin_previsto ? CarbonImmutable::instance($t->fin_previsto)->addSeconds($segundos) : null,
                    ])->save();
                    $corridas++;
                }
            }
            $p->fill(['pausado' => false, 'pausado_desde' => null])->save();
            RegistroEventos::sistema('Se reanudó el comportamiento de los empleados', $corridas > 0 ? "{$corridas} tareas en curso continúan donde estaban." : null,
                'personal', 'personal.reanudar');

            return 'Comportamiento de los empleados reanudado.'.($corridas > 0 ? " {$corridas} tareas en curso continúan donde estaban." : '');
        });
    }

    /** Para el panel. */
    public static function paraMostrar(): array
    {
        $p = SimulacionPersonal::actual();

        return [
            'activo' => $p->activo,
            'pausado' => $p->pausado,
            'config' => array_merge(CatalogoPersonal::CONFIG_INICIAL, $p->config ?? []),
            'procesado_hasta' => $p->procesado_hasta?->toIso8601String(),
        ];
    }
}
