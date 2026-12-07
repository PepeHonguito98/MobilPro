<?php

namespace App\Support\Simulacion\Tiempo;

use App\Models\SimulacionCorrida;
use App\Models\SimulacionEstado;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Escenarios\EconomiaSimulada;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Intervenciones\Intervenciones;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Personal\Nomina;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reloj virtual del simulador (etapa R1).
 *
 * Cuatro magnitudes que no se confunden:
 * - intervalo técnico: cada cuánto el motor hace un ciclo (simulacion_motor.intervalo_ms);
 * - velocidad: cuántos segundos virtuales pasan por segundo real (×1 … ×32);
 * - tiempo real transcurrido: real_ms, medido con el reloj MONÓTONO del proceso del motor
 *   (no con la hora de Windows: cambiarla no altera la simulación);
 * - tiempo virtual transcurrido: virtual_ms (avance normal = real × velocidad) más
 *   avance_manual_ms (saltos pedidos desde el panel).
 *
 * El reloj solo avanza solo mientras el motor está en marcha, el reloj «corriendo» y hay
 * una corrida en curso. Todos los cambios bloquean la fila (el motor y el panel no se
 * pisan). Estados: detenido | corriendo | pausado; se mantienen en sintonía con la
 * corrida (pausar el reloj pone la corrida en pausa y viceversa).
 */
final class RelojVirtual
{
    public const UNIDADES = [
        'minutos' => ['texto' => 'minutos', 'max' => 720],
        'horas' => ['texto' => 'horas', 'max' => 240],
        'jornadas' => ['texto' => 'jornadas', 'max' => 60],
        'dias' => ['texto' => 'días', 'max' => 366],
        'semanas' => ['texto' => 'semanas', 'max' => 104],
        'meses' => ['texto' => 'meses', 'max' => 24],
        'anios' => ['texto' => 'años', 'max' => 5],
    ];

    public const TEXTOS = ['detenido' => 'Detenido', 'corriendo' => 'En marcha', 'pausado' => 'En pausa'];

    private const MESES = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    private const DIAS = [1 => 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'];

    /** Instante virtual actual (null si el reloj nunca se inició). */
    public static function instante(): ?CarbonImmutable
    {
        $r = SimulacionReloj::actual();

        return $r->instante ? CarbonImmutable::instance($r->instante) : null;
    }

    public static function calendario(?SimulacionCorrida $corrida = null): CalendarioLaboral
    {
        $corrida ??= SimulacionCorrida::activa();

        return CalendarioLaboral::desde($corrida?->calendario ?? CalendarioLaboral::inicial(), SimulacionReloj::actual()->zona);
    }

    /** Pone el reloj en la fecha inicial de la corrida (dentro de la transacción que la inicia). */
    public static function prepararParaCorrida(SimulacionCorrida $corrida, string $estado = 'corriendo'): void
    {
        $r = SimulacionReloj::paraActualizar();
        $inicio = CarbonImmutable::instance($corrida->inicio_virtual)->utc();
        $r->fill([
            'corrida_id' => $corrida->id, 'estado' => $estado, 'velocidad' => $corrida->velocidad, 'instante' => $inicio, 'inicio' => $inicio,
            'ultimo_paso' => $inicio, 'real_ms' => 0, 'virtual_ms' => 0, 'avance_manual_ms' => 0, 'credito' => 0, 'actualizado_at' => RelojNegocio::real(),
        ])->save();
        SimulacionEstado::actual()->fill(['reloj' => $inicio->setTimezone($r->zona)->format('Y-m-d H:i:s'), 'escenario' => $corrida->escenario])->save();
    }

    /** Continúa el reloj de una corrida desde un estado guardado (punto de control). */
    public static function restaurarEstado(SimulacionCorrida $corrida, array $guardado): void
    {
        $r = SimulacionReloj::paraActualizar();
        $instante = CarbonImmutable::parse($guardado['instante'])->utc();
        $r->fill([
            'corrida_id' => $corrida->id, 'estado' => 'pausado', 'velocidad' => (int) ($guardado['velocidad'] ?? $corrida->velocidad),
            'instante' => $instante, 'inicio' => CarbonImmutable::parse($guardado['inicio'] ?? $guardado['instante'])->utc(), 'ultimo_paso' => $instante,
            'real_ms' => (int) ($guardado['real_ms'] ?? 0), 'virtual_ms' => (int) ($guardado['virtual_ms'] ?? 0),
            'avance_manual_ms' => (int) ($guardado['avance_manual_ms'] ?? 0), 'credito' => 0, 'actualizado_at' => RelojNegocio::real(),
        ])->save();
        SimulacionEstado::actual()->fill(['reloj' => $instante->setTimezone($r->zona)->format('Y-m-d H:i:s'), 'escenario' => $corrida->escenario])->save();
    }

    /**
     * Avance normal: el motor informa cuánto tiempo REAL pasó (reloj monótono) y el reloj
     * avanza eso × velocidad. Acumula el «crédito» de operaciones según las horas
     * virtuales con el local abierto. Devuelve el tramo avanzado o null si no corresponde.
     *
     * @return array{desde: CarbonImmutable, hasta: CarbonImmutable, fin_alcanzado: bool}|null
     */
    public static function tick(int $deltaRealMs): ?array
    {
        if ($deltaRealMs <= 0) {
            return null;
        }

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($deltaRealMs) {
            $r = SimulacionReloj::paraActualizar();
            $corrida = $r->corrida_id ? SimulacionCorrida::query()->find($r->corrida_id) : null;
            if ($r->estado !== 'corriendo' || $r->instante === null || $corrida === null || $corrida->estado !== 'en_curso') {
                return null;
            }
            $desde = CarbonImmutable::instance($r->instante)->utc();
            $virtualMs = $deltaRealMs * max(1, $r->velocidad);
            $hasta = $desde->addMilliseconds($virtualMs);
            $fin = false;
            if ($corrida->fin_previsto_virtual !== null && $hasta >= $corrida->fin_previsto_virtual) {
                $hasta = CarbonImmutable::instance($corrida->fin_previsto_virtual)->utc();
                $virtualMs = max(0, (int) round(($hasta->getTimestamp() - $desde->getTimestamp()) * 1000));
                $fin = true;
            }
            if ($corrida->ritmo === 'tiempo') {
                $horas = $corrida->fuera_de_horario
                    ? $virtualMs / 3_600_000
                    : self::calendario($corrida)->horasAbiertas($desde, $hasta);
                $tope = (float) config('simulacion.max_operaciones_por_paso', 4);
                $r->credito = min($tope, $r->credito + $horas * $corrida->operaciones_por_hora);
            }
            $r->fill([
                'instante' => $hasta, 'real_ms' => $r->real_ms + $deltaRealMs, 'virtual_ms' => $r->virtual_ms + $virtualMs, 'actualizado_at' => RelojNegocio::real(),
            ]);
            if ($fin) {
                $r->estado = 'pausado';
                $corrida->fill(['estado' => 'pausada'])->save();
            }
            $r->save();
            SimulacionEstado::query()->whereKey(SimulacionEstado::actual()->id)->update(['reloj' => $hasta->setTimezone($r->zona)->format('Y-m-d H:i:s')]);
            if ($fin) {
                RegistroEventos::sistema('Se cumplió la duración prevista de la corrida', 'El reloj quedó en pausa. Finalizá la corrida o reanudala para seguir.',
                    'reloj', 'corrida.duracion_cumplida', $hasta);
            }

            return ['desde' => $desde, 'hasta' => $hasta, 'fin_alcanzado' => $fin];
        });
    }

    /** iniciar | pausar | reanudar | detener | reiniciar. */
    public static function controlar(string $accion, ?User $usuario = null): string
    {
        ControlMotor::exigirPermiso($usuario);

        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($accion) {
            $r = SimulacionReloj::paraActualizar();
            $corrida = $r->corrida_id ? SimulacionCorrida::query()->lockForUpdate()->find($r->corrida_id) : null;
            if ($corrida === null || $corrida->cerrada()) {
                throw ValidationException::withMessages(['accion' => 'No hay una corrida activa. Creá o iniciá una corrida para usar el reloj.']);
            }
            [$nuevo, $estadoCorrida, $mensaje] = match ($accion) {
                'iniciar' => $r->estado === 'detenido' ? ['corriendo', 'en_curso', 'Reloj en marcha.'] : self::rechazar('El reloj ya está iniciado.'),
                'pausar' => $r->estado === 'corriendo' ? ['pausado', 'pausada', 'Reloj en pausa.'] : self::rechazar('Solo se puede pausar un reloj en marcha.'),
                'reanudar' => $r->estado === 'pausado' ? ['corriendo', 'en_curso', 'Reloj en marcha.'] : self::rechazar('Solo se puede reanudar un reloj en pausa.'),
                'detener' => $r->estado !== 'detenido' ? ['detenido', 'pausada', 'Reloj detenido. Usá «Iniciar» para que vuelva a avanzar.'] : self::rechazar('El reloj ya está detenido.'),
                'reiniciar' => self::puedeReiniciar($corrida) ? ['pausado', 'pausada', 'Reloj reiniciado a la fecha inicial de la corrida.'] : self::rechazar(
                    'La corrida ya tiene operaciones fechadas después del inicio: volver el reloj atrás dejaría datos con fechas futuras. Para volver a un momento anterior, recuperá un punto de control.'),
                default => self::rechazar('Acción de reloj no válida.'),
            };
            if ($accion === 'reiniciar') {
                $inicio = CarbonImmutable::instance($corrida->inicio_virtual)->utc();
                $r->fill(['instante' => $inicio, 'ultimo_paso' => $inicio, 'real_ms' => 0, 'virtual_ms' => 0, 'avance_manual_ms' => 0, 'credito' => 0]);
            }
            $r->fill(['estado' => $nuevo, 'actualizado_at' => RelojNegocio::real()])->save();
            $corrida->fill(['estado' => $estadoCorrida])->save();
            RegistroEventos::sistema(match ($accion) {
                'iniciar' => 'Se inició el reloj virtual', 'pausar' => 'Se pausó el reloj virtual', 'reanudar' => 'Se reanudó el reloj virtual',
                'detener' => 'Se detuvo el reloj virtual', default => 'Se reinició el reloj virtual',
            }, 'Hora virtual: '.self::texto($r->instante, $r->zona), 'reloj', 'reloj.'.$accion);

            return $mensaje;
        });
    }

    public static function velocidad(int $velocidad, ?User $usuario = null): void
    {
        ControlMotor::exigirPermiso($usuario);
        if (! in_array($velocidad, SimulacionReloj::VELOCIDADES, true)) {
            throw ValidationException::withMessages(['valor' => 'Velocidad no válida (×1, ×2, ×4, ×8, ×16 o ×32).']);
        }
        DB::connection(ModoDemo::CONEXION)->transaction(function () use ($velocidad) {
            $r = SimulacionReloj::paraActualizar();
            $antes = $r->velocidad;
            $r->fill(['velocidad' => $velocidad])->save();
            if ($r->corrida_id) {
                SimulacionCorrida::query()->whereKey($r->corrida_id)->update(['velocidad' => $velocidad]);
                if ($antes !== $velocidad) {
                    RegistroEventos::sistema("Velocidad del reloj: ×{$antes} → ×{$velocidad}", null, 'reloj', 'reloj.velocidad');
                }
            }
        });
    }

    /**
     * Avance manual del calendario. Avanza exactamente el período pedido (meses y años sin
     * desbordar: 31/01 + 1 mes = 28/02), procesa en orden los vencimientos del período y
     * deja un resumen. NO genera las operaciones del período salteado (sería generar miles
     * de operaciones): el negocio retoma desde la nueva hora.
     *
     * @return array{desde: string, hasta: string, mensaje: string, vencimientos: int}
     */
    public static function avanzar(string $unidad, int $cantidad, ?User $usuario = null): array
    {
        ControlMotor::exigirPermiso($usuario);
        if (! isset(self::UNIDADES[$unidad]) || $cantidad < 1 || $cantidad > self::UNIDADES[$unidad]['max']) {
            throw ValidationException::withMessages(['cantidad' => 'Cantidad no válida para '.(self::UNIDADES[$unidad]['texto'] ?? 'esa unidad')
                .' (de 1 a '.(self::UNIDADES[$unidad]['max'] ?? 1).').']);
        }

        $tramo = DB::connection(ModoDemo::CONEXION)->transaction(function () use ($unidad, $cantidad) {
            $r = SimulacionReloj::paraActualizar();
            $corrida = $r->corrida_id ? SimulacionCorrida::query()->find($r->corrida_id) : null;
            if ($corrida === null || $corrida->cerrada() || $r->instante === null) {
                throw ValidationException::withMessages(['accion' => 'No hay una corrida activa: no hay reloj que avanzar.']);
            }
            $desde = CarbonImmutable::instance($r->instante)->setTimezone($r->zona);
            $hasta = match ($unidad) {
                'minutos' => $desde->addMinutes($cantidad),
                'horas' => $desde->addHours($cantidad),
                'jornadas' => self::calendario($corrida)->avanzarJornadas($desde, $cantidad)
                    ?? throw ValidationException::withMessages(['cantidad' => 'El calendario no tiene jornadas laborales en el próximo año.']),
                'dias' => $desde->addDays($cantidad),
                'semanas' => $desde->addWeeks($cantidad),
                'meses' => $desde->addMonthsNoOverflow($cantidad),
                'anios' => $desde->addYearsNoOverflow($cantidad),
            };
            if ($corrida->fin_previsto_virtual !== null && $hasta > $corrida->fin_previsto_virtual) {
                throw ValidationException::withMessages(['cantidad' => 'Ese avance pasa el fin previsto de la corrida ('
                    .self::texto($corrida->fin_previsto_virtual, $r->zona).'). Elegí un período menor o finalizá la corrida.']);
            }
            $ms = (int) round(($hasta->getTimestamp() - $desde->getTimestamp()) * 1000);
            $r->fill(['instante' => $hasta->utc(), 'ultimo_paso' => $hasta->utc(), 'avance_manual_ms' => $r->avance_manual_ms + $ms, 'credito' => 0,
                'actualizado_at' => RelojNegocio::real()])->save();
            SimulacionEstado::query()->whereKey(SimulacionEstado::actual()->id)->update(['reloj' => $hasta->format('Y-m-d H:i:s')]);

            return ['desde' => $desde, 'hasta' => $hasta, 'corrida' => $corrida, 'zona' => $r->zona];
        });

        Escenarios::olvidar();
        // Bloque 3 (R7/R8): escenarios, intervenciones programadas y gastos del período salteado (sin generar operaciones).
        Escenarios::anunciar($tramo['desde'], $tramo['hasta'], $tramo['corrida']->id);
        $intervenciones = Intervenciones::procesarHasta($tramo['hasta'], 500);
        EconomiaSimulada::gastosHasta($tramo['desde'], $tramo['hasta'], $tramo['corrida'], self::calendario($tramo['corrida']));
        // Vencimientos del período, en orden y sin duplicados (cada uno en su transacción).
        $procesados = ProgramadorEventos::procesarHasta($tramo['hasta'], (int) config('simulacion.max_vencimientos_por_avance', 5000));
        // Bloque 2 (R5): el período salteado también cuenta para la asistencia y la nómina del personal virtual.
        $nomina = Nomina::procesarHasta($tramo['hasta'], $tramo['corrida'], $tramo['desde']);
        $resumen = self::calendario($tramo['corrida'])->resumenPeriodo($tramo['desde'], $tramo['hasta']);
        $texto = sprintf('+%d %s: %s → %s. Jornadas laborales: %d · feriados: %d · días cerrados: %d · vencimientos procesados: %d.',
            $cantidad, self::UNIDADES[$unidad]['texto'], self::texto($tramo['desde'], $tramo['zona']), self::texto($tramo['hasta'], $tramo['zona']),
            $resumen['laborales'], $resumen['feriados'], $resumen['cerrados'], $procesados)
            .($intervenciones > 0 ? " Intervenciones ejecutadas: {$intervenciones}." : '')
            .($nomina['cerradas'] > 0 ? " Jornadas del personal cerradas: {$nomina['cerradas']}".($nomina['liquidaciones'] > 0 ? " · liquidaciones: {$nomina['liquidaciones']}" : '').'.' : '');
        DB::connection(ModoDemo::CONEXION)->transaction(fn () => RegistroEventos::sistema('Avance manual del calendario', $texto, 'reloj', 'reloj.avance', $tramo['hasta']));

        return ['desde' => $tramo['desde']->toIso8601String(), 'hasta' => $tramo['hasta']->toIso8601String(), 'mensaje' => $texto, 'vencimientos' => $procesados];
    }

    /** Estado del reloj para el panel. */
    public static function estado(?bool $motorFuncionando = null): array
    {
        $r = SimulacionReloj::actual();
        $corrida = $r->corrida_id ? SimulacionCorrida::query()->find($r->corrida_id) : null;
        $t = $r->instante ? CarbonImmutable::instance($r->instante)->setTimezone($r->zona) : null;
        $avanza = $t !== null && $r->estado === 'corriendo' && $corrida?->estado === 'en_curso' && $motorFuncionando === true;

        return [
            'estado' => $r->estado,
            'estado_texto' => self::TEXTOS[$r->estado] ?? $r->estado,
            'avanza' => $avanza,
            'espera' => $r->estado === 'corriendo' && ! $avanza ? ($corrida === null ? 'Sin corrida activa' : 'El reloj avanza cuando el motor está funcionando') : null,
            'velocidad' => $r->velocidad,
            'velocidades' => SimulacionReloj::VELOCIDADES,
            'zona' => $r->zona,
            'instante' => $t?->toIso8601String(),
            'fecha' => $t?->format('d/m/Y'),
            'hora' => $t?->format('H:i:s'),
            'dia_semana' => $t ? self::DIAS[$t->dayOfWeekIso] : null,
            'mes' => $t ? self::MESES[$t->month] : null,
            'anio' => $t?->year,
            'inicio' => $r->inicio ? CarbonImmutable::instance($r->inicio)->setTimezone($r->zona)->toIso8601String() : null,
            'actualizado' => $r->actualizado_at?->toIso8601String(),
            'medido' => RelojNegocio::real()->toIso8601String(),
            'real_ms' => $r->real_ms,
            'virtual_ms' => $r->virtual_ms + $r->avance_manual_ms,
            'virtual_normal_ms' => $r->virtual_ms,
            'avance_manual_ms' => $r->avance_manual_ms,
            'local' => $t ? self::calendario($corrida)->estado($t) : null,
            'unidades' => collect(self::UNIDADES)->map(fn ($u, $k) => ['valor' => $k, 'texto' => $u['texto'], 'max' => $u['max']])->values(),
            'corrida_id' => $r->corrida_id,
        ];
    }

    public static function texto(mixed $instante, string $zona): string
    {
        return $instante ? CarbonImmutable::instance($instante)->setTimezone($zona)->format('d/m/Y H:i') : '—';
    }

    private static function puedeReiniciar(SimulacionCorrida $corrida): bool
    {
        return ! DB::connection(ModoDemo::CONEXION)->table('simulacion_ciclos')->where('corrida_id', $corrida->id)->exists();
    }

    private static function rechazar(string $mensaje): never
    {
        throw ValidationException::withMessages(['accion' => $mensaje]);
    }
}
