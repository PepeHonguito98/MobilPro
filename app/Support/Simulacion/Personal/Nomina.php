<?php

namespace App\Support\Simulacion\Personal;

use App\Models\SimulacionComision;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEmpleadoTarea;
use App\Models\SimulacionJornada;
use App\Models\SimulacionLiquidacion;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionReloj;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Escenarios\EconomiaSimulada;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Motor\BloqueoEscriturasReales;
use App\Support\Simulacion\Motor\RegistroEventos;
use App\Support\Simulacion\Tiempo\CalendarioLaboral;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Asistencia, jornadas y nómina de los empleados virtuales (etapa R5).
 *
 * Todo se calcula con el RELOJ VIRTUAL (nunca con now()): procesarHasta() recorre el
 * tramo de tiempo virtual que avanzó (un paso del motor o un avance manual de varios días)
 * y, para cada empleado y cada día del tramo:
 * - abre su jornada según su horario y días laborales, el calendario de la corrida
 *   (feriados) y su estado laboral; la asistencia (ausente, tarde) sale de su
 *   asistencia y puntualidad configuradas con una semilla fija por empleado y día
 *   (la misma corrida da siempre el mismo resultado);
 * - la cierra cuando pasa su salida (o al terminar la tarea en curso, si hace horas
 *   extra), y calcula minutos trabajados, extra, tarde, y su costo.
 *
 * Al pasar un fin de mes cierra la liquidación del período: jornadas + comisiones (de
 * operaciones efectivamente realizadas) + bonificaciones (objetivos y presentismo) +
 * cargas. Nada de esto toca la contabilidad: son indicadores de la simulación.
 *
 * Fórmulas (valor hora):
 * - mensual: sueldo ÷ horas mensuales programadas (horas semanales × 52 ÷ 12);
 * - jornal: valor de la jornada ÷ horas programadas del día;
 * - por hora: el valor configurado.
 * Jornada = base − descuentos (ausencia, llegada tarde según las reglas) + extra × (1 +
 * recargo) + cargas sociales. Las comisiones y bonificaciones van a la liquidación.
 */
final class Nomina
{
    /** Tope de días recorridos en un solo procesamiento (un avance de 5 años = 1.827 días). */
    private const MAX_DIAS = 2000;

    public static function zona(): string
    {
        return SimulacionReloj::actual()->zona;
    }

    /**
     * Procesa la asistencia y la nómina hasta $hasta (hora virtual). $desde es el inicio
     * del tramo: si la corrida es nueva para el personal, la asistencia empieza ahí.
     *
     * @return array{abiertas: int, cerradas: int, liquidaciones: int}
     */
    public static function procesarHasta(CarbonInterface $hasta, SimulacionCorrida $corrida, ?CarbonInterface $desde = null): array
    {
        $vacio = ['abiertas' => 0, 'cerradas' => 0, 'liquidaciones' => 0];
        if (! Personal::migrado()) {
            return $vacio;
        }
        $hasta = CarbonImmutable::instance($hasta)->utc();

        return BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(function () use ($hasta, $corrida, $desde, $vacio) {
            $p = SimulacionPersonal::paraActualizar();
            if (! $p->activo) {
                return $vacio;
            }
            if ($p->corrida_id !== $corrida->id || $p->procesado_hasta === null) {
                // Corrida nueva para el personal (o recuperada de un punto): empieza en el inicio del tramo.
                $inicio = $desde !== null ? CarbonImmutable::instance($desde)->utc() : $hasta;
                $p->fill(['corrida_id' => $corrida->id, 'procesado_hasta' => $inicio])->save();
            }
            $previo = CarbonImmutable::instance($p->procesado_hasta)->utc();
            $res = $vacio;
            if ($hasta > $previo) {
                $cal = RelojVirtual::calendario($corrida);
                $empleados = SimulacionEmpleado::query()->where('estado_laboral', '!=', 'inactivo')->orderBy('id')->get();
                $res['abiertas'] = self::abrirJornadas($corrida, $empleados, $previo, $hasta, $cal);
            }
            $res['cerradas'] = self::cerrarJornadas($corrida, $hasta, $p);
            $res['liquidaciones'] = self::cerrarPeriodos($corrida, $previo, $hasta, $p);
            if ($hasta > $previo) {
                $p->fill(['procesado_hasta' => $hasta])->save();
            }

            return $res;
        }));
    }

    // ---------------------------------------------------------------- Jornadas

    private static function abrirJornadas(SimulacionCorrida $corrida, Collection $empleados, CarbonImmutable $previo, CarbonImmutable $hasta, CalendarioLaboral $cal): int
    {
        $zona = self::zona();
        $dia = $previo->setTimezone($zona)->startOfDay();
        $ultimo = $hasta->setTimezone($zona)->startOfDay();
        $n = 0;
        for ($i = 0; $dia <= $ultimo && $i < self::MAX_DIAS; $i++, $dia = $dia->addDay()) {
            foreach ($empleados as $e) {
                $n += self::abrir($corrida, $e, $dia, $previo, $cal) ? 1 : 0;
            }
        }

        return $n;
    }

    /** Abre (si corresponde y no existe) la jornada del empleado en ese día. */
    private static function abrir(SimulacionCorrida $corrida, SimulacionEmpleado $e, CarbonImmutable $dia, CarbonImmutable $previo, CalendarioLaboral $cal): bool
    {
        $franja = self::franja($e, $dia);
        if ($franja === null) {
            return false; // franco: no trabaja ese día de la semana
        }
        [$entrada, $salida] = $franja;
        // La corrida (o el modo empleados) empezó después de su salida de ese día: no hay jornada simulada.
        if ($previo >= $salida->utc()) {
            return false;
        }
        if (SimulacionJornada::query()->where('corrida_id', $corrida->id)->where('empleado_id', $e->id)->whereDate('fecha', $dia->format('Y-m-d'))->exists()) {
            return false;
        }
        // Si la simulación empezó con la jornada en curso, cuenta desde ese momento (no antes).
        $desdeMin = $previo > $entrada->utc() ? $previo->setTimezone($dia->getTimezone()) : $entrada;
        $programados = self::minutosNetos($e, $desdeMin, $salida);
        $feriado = $cal->motivoCierre($dia) !== null && $cal->franja($dia) === null && self::esFeriado($cal, $dia);
        $asistencia = match (true) {
            $e->estado_laboral === 'licencia' => 'licencia',
            $e->estado_laboral === 'vacaciones' => 'vacaciones',
            $e->estado_laboral === 'suspendido' => 'suspendido',
            $feriado => 'feriado',
            default => null,
        };
        $tarde = 0;
        if ($asistencia === null) {
            if ($cal->franja($dia) === null) {
                return false; // el local está cerrado ese día (no es feriado): no hay jornada
            }
            $azar = new GeneradorDemo(crc32("{$corrida->id}|{$e->id}|".$dia->format('Y-m-d')));
            // Etapa R7/R8: el escenario «ausencia de empleados» suma ausentismo; una intervención lo deja ausente.
            $ausentismo = Escenarios::factores($entrada->utc(), $corrida->id)['ausentismo_pct'];
            $forzado = isset((SimulacionPersonal::actual()->parametro('ausentes') ?? [])[(string) $e->id]);
            if ($forzado || $azar->probabilidad((int) min(100, 100 - $e->asistencia_pct + $ausentismo))) {
                $asistencia = 'ausente';
            } elseif ($desdeMin->equalTo($entrada) && $azar->probabilidad(100 - $e->puntualidad_pct)) {
                $tarde = $azar->entero(5, 45);
                $asistencia = $tarde > (int) SimulacionPersonal::actual()->parametro('tolerancia_tarde_min') ? 'tarde' : 'presente';
            } else {
                $asistencia = 'presente';
            }
        }
        $presente = in_array($asistencia, ['presente', 'tarde'], true);
        SimulacionJornada::query()->create([
            'corrida_id' => $corrida->id, 'empleado_id' => $e->id, 'fecha' => $dia->format('Y-m-d'), 'estado' => 'abierta', 'asistencia' => $asistencia,
            'entrada_prevista' => $desdeMin->utc(), 'salida_prevista' => $salida->utc(),
            'entrada' => $presente ? $desdeMin->addMinutes($tarde)->utc() : null,
            'minutos_programados' => $programados, 'minutos_tarde' => $tarde,
        ]);

        return true;
    }

    /** Cierra las jornadas cuya salida ya pasó (esperando la tarea en curso si hace horas extra). */
    private static function cerrarJornadas(SimulacionCorrida $corrida, CarbonImmutable $hasta, SimulacionPersonal $p): int
    {
        $n = 0;
        $abiertas = SimulacionJornada::query()->where('corrida_id', $corrida->id)->where('estado', 'abierta')
            ->where('salida_prevista', '<=', $hasta->format('Y-m-d H:i:s.v'))->orderBy('fecha')->orderBy('empleado_id')->get();
        $empleados = SimulacionEmpleado::query()->whereIn('id', $abiertas->pluck('empleado_id')->unique())->get()->keyBy('id');
        foreach ($abiertas as $j) {
            $e = $empleados[$j->empleado_id] ?? null;
            if ($e === null) {
                continue;
            }
            $salida = CarbonImmutable::instance($j->salida_prevista)->utc();
            $extra = 0;
            if (in_array($j->asistencia, ['presente', 'tarde'], true) && $e->permite_extra && $e->max_extra_min > 0) {
                $limite = $salida->addMinutes($e->max_extra_min);
                $activa = SimulacionEmpleadoTarea::query()->where('empleado_activo', $e->id)->first();
                if ($activa !== null && $hasta < $limite) {
                    continue; // sigue trabajando después de hora: se cierra al terminar
                }
                $ultimaFin = SimulacionEmpleadoTarea::query()->where('empleado_id', $e->id)->whereNotNull('fin')
                    ->where('fin', '>', $salida->format('Y-m-d H:i:s.v'))->where('fin', '<=', $limite->format('Y-m-d H:i:s.v'))->max('fin');
                if ($ultimaFin !== null) {
                    $extra = (int) min($e->max_extra_min, max(0, ceil((CarbonImmutable::parse($ultimaFin, 'UTC')->getTimestamp() - $salida->getTimestamp()) / 60)));
                }
            }
            self::cerrar($j, $e, $extra, $p);
            $n++;
        }

        return $n;
    }

    /** Calcula y guarda el cierre de una jornada. */
    public static function cerrar(SimulacionJornada $j, SimulacionEmpleado $e, int $extra, SimulacionPersonal $p): void
    {
        $salidaPrev = CarbonImmutable::instance($j->salida_prevista)->utc();
        $presente = in_array($j->asistencia, ['presente', 'tarde'], true);
        $vh = self::valorHora($e, $j->minutos_programados);
        $programados = (string) $j->minutos_programados;
        $trabajados = 0;
        $descanso = 0;
        $salida = null;
        if ($presente) {
            $entrada = CarbonImmutable::instance($j->entrada)->setTimezone(self::zona());
            $salida = $salidaPrev->addMinutes($extra);
            $descanso = self::descansoEntre($e, $entrada, $salida->setTimezone(self::zona()));
            $trabajados = max(0, (int) floor(($salida->getTimestamp() - $entrada->getTimestamp()) / 60) - ($e->descanso()['pago'] ? 0 : $descanso));
        }
        $porHora = $e->modalidad === 'por_hora';
        $base = '0.00';
        $descuento = '0.00';
        switch ($j->asistencia) {
            case 'presente':
            case 'tarde':
                $base = $porHora ? self::monto(max(0, $trabajados - $extra), $vh) : self::monto($programados, $vh);
                if (! $porHora && $j->minutos_tarde > 0 && $p->parametro('descontar_tarde') && $j->asistencia === 'tarde') {
                    $descuento = self::monto($j->minutos_tarde, $vh);
                }
                break;
            case 'ausente':
                $base = self::monto($programados, $vh);
                $descuento = $p->parametro('regla_ausencia') === 'pagar' ? '0.00' : $base;
                break;
            case 'feriado':
                $base = $p->parametro('feriado_pago') ? self::monto($programados, $vh) : '0.00';
                break;
            case 'licencia':
            case 'vacaciones':
                $base = self::monto($programados, $vh);
                break;
            case 'suspendido':
                $base = self::monto($programados, $vh);
                $descuento = $base;
                break;
        }
        $costoExtra = $extra > 0 ? self::redondear(bcmul(bcmul(bcdiv((string) $extra, '60', 8), $vh, 8), bcadd('1', bcdiv((string) $p->parametro('recargo_extra_pct'), '100', 6), 6), 8)) : '0.00';
        $neto = bcadd(bcsub($base, $descuento, 2), $costoExtra, 2);
        $cargas = self::redondear(bcmul($neto, bcdiv((string) $p->parametro('cargas_sociales_pct'), '100', 6), 8));
        $fecha = CarbonImmutable::parse($j->fecha->format('Y-m-d'), self::zona());
        $tareas = SimulacionEmpleadoTarea::query()->where('empleado_id', $e->id)->where('estado', 'completada')
            ->where('fin', '>=', $fecha->utc()->format('Y-m-d H:i:s.v'))->where('fin', '<', $fecha->addDay()->utc()->format('Y-m-d H:i:s.v'));
        $j->fill([
            'estado' => 'cerrada', 'salida' => $salida, 'minutos_trabajados' => $trabajados, 'minutos_extra' => $extra, 'minutos_descanso' => $descanso,
            'tareas' => (clone $tareas)->count(), 'errores' => (clone $tareas)->where('con_error', true)->count(),
            'valor_hora' => $vh, 'costo_base' => $base, 'descuento' => $descuento, 'costo_extra' => $costoExtra, 'cargas' => $cargas,
            'total' => bcadd($neto, $cargas, 2), 'cerrada' => $presente ? $salida : $salidaPrev,
        ])->save();
    }

    // ---------------------------------------------------------------- Comisiones

    /** Comisión por una operación realizada (una sola vez por empleado, concepto y operación). */
    public static function registrarComision(SimulacionEmpleado $e, string $concepto, Model $sujeto, string $base, CarbonInterface $instante, ?int $tareaId, int $corridaId): ?string
    {
        $c = $e->comisiones ?? [];
        $pct = (string) ($concepto === 'venta' ? ($c['ventas_pct'] ?? 0) : ($c['reparaciones_pct'] ?? 0));
        $fijo = $concepto === 'reparacion' ? (string) ($c['por_orden'] ?? 0) : '0';
        $importe = bcadd(self::redondear(bcmul($base, bcdiv($pct, '100', 6), 8)), self::redondear($fijo), 2);
        if (bccomp($importe, '0', 2) <= 0) {
            return null;
        }
        $t = CarbonImmutable::instance($instante);
        $hecho = DB::connection(ModoDemo::CONEXION)->table('simulacion_comisiones')->insertOrIgnore([
            'corrida_id' => $corridaId, 'empleado_id' => $e->id, 'fecha' => $t->setTimezone(self::zona())->format('Y-m-d'), 'instante' => $t->utc()->format('Y-m-d H:i:s.v'),
            'concepto' => $concepto, 'sujeto_type' => $sujeto->getMorphClass(), 'sujeto_id' => $sujeto->getKey(), 'base' => $base, 'porcentaje' => $pct,
            'fijo' => self::redondear($fijo), 'importe' => $importe, 'tarea_id' => $tareaId, 'created_at' => now()->utc()->format('Y-m-d H:i:s'),
            'updated_at' => now()->utc()->format('Y-m-d H:i:s'),
        ]);

        return $hecho > 0 ? $importe : null;
    }

    // ---------------------------------------------------------------- Liquidaciones

    /** Cierra las liquidaciones de los meses que terminaron en el tramo. */
    private static function cerrarPeriodos(SimulacionCorrida $corrida, CarbonImmutable $previo, CarbonImmutable $hasta, SimulacionPersonal $p): int
    {
        $zona = self::zona();
        $mes = $previo->setTimezone($zona)->startOfMonth();
        $actual = $hasta->setTimezone($zona)->startOfMonth();
        $n = 0;
        for ($i = 0; $mes < $actual && $i < 120; $i++, $mes = $mes->addMonth()) {
            $periodo = $mes->format('Y-m');
            $empleados = SimulacionJornada::query()->where('corrida_id', $corrida->id)->where('fecha', '>=', $mes->format('Y-m-d'))->where('fecha', '<', self::diaSiguiente($mes->endOfMonth()->format('Y-m-d')))
                ->distinct()->pluck('empleado_id')
                ->merge(SimulacionComision::query()->where('corrida_id', $corrida->id)->where('fecha', '>=', $mes->format('Y-m-d'))->where('fecha', '<', self::diaSiguiente($mes->endOfMonth()->format('Y-m-d')))->distinct()->pluck('empleado_id'))
                ->unique();
            foreach (SimulacionEmpleado::query()->whereIn('id', $empleados)->get() as $e) {
                if (SimulacionLiquidacion::query()->where('corrida_id', $corrida->id)->where('empleado_id', $e->id)->where('periodo', $periodo)->exists()) {
                    continue;
                }
                $l = self::liquidacion($e, $periodo, $corrida->id, true, $p);
                // Fase 1 (S2): el sueldo se paga como gasto real de la demo (Finanzas → Gastos y Caja, categoría
                // «Sueldos y cargas»), en la misma transacción que la liquidación y con la fecha virtual del cierre.
                $gasto = EconomiaSimulada::gastoReal('Sueldos y cargas', "Sueldo {$periodo} — {$e->nombreCompleto()} (empleado virtual)", (string) $l['total'],
                    'transferencia', $mes->endOfMonth()->utc());
                SimulacionLiquidacion::query()->create([
                    'corrida_id' => $corrida->id, 'empleado_id' => $e->id, 'periodo' => $periodo, 'desde' => $l['desde'], 'hasta' => $l['hasta'], 'estado' => 'cerrada',
                    'base' => $l['base'], 'descuentos' => $l['descuentos'], 'extras' => $l['extras'], 'comisiones' => $l['comisiones'],
                    'bonificaciones' => $l['bonificaciones'], 'cargas' => $l['cargas'], 'total' => $l['total'], 'detalle' => $l['detalle'] + ['gasto_id' => $gasto?->id],
                    'cerrada' => $mes->endOfMonth()->utc(),
                ]);
                RegistroEventos::sistema("Liquidación de {$e->nombreCompleto()} — {$periodo}", 'Total: $ '.number_format((float) $l['total'], 2, ',', '.')
                    .($gasto ? " · pagada (gasto #{$gasto->id} en Finanzas)" : ''), 'nomina', 'nomina.liquidacion', $mes->endOfMonth(), null, $corrida->id);
                $n++;
            }
        }

        return $n;
    }

    /**
     * Liquidación de un empleado en un período (AAAA-MM) de una corrida. Con $cerrada las
     * bonificaciones se aplican; si no, se informan como proyección (todavía no cuentan).
     *
     * @return array{periodo: string, desde: string, hasta: string, cerrada: bool, base: string, descuentos: string, extras: string, comisiones: string,
     *     bonificaciones: string, cargas: string, total: string, detalle: array}
     */
    public static function liquidacion(SimulacionEmpleado $e, string $periodo, int $corridaId, bool $cerrada, ?SimulacionPersonal $p = null): array
    {
        $p ??= SimulacionPersonal::actual();
        $guardada = SimulacionLiquidacion::query()->where('corrida_id', $corridaId)->where('empleado_id', $e->id)->where('periodo', $periodo)->first();
        if ($guardada !== null) {
            return ['periodo' => $periodo, 'desde' => $guardada->desde->format('Y-m-d'), 'hasta' => $guardada->hasta->format('Y-m-d'), 'cerrada' => true,
                'base' => (string) $guardada->base, 'descuentos' => (string) $guardada->descuentos, 'extras' => (string) $guardada->extras,
                'comisiones' => (string) $guardada->comisiones, 'bonificaciones' => (string) $guardada->bonificaciones, 'cargas' => (string) $guardada->cargas,
                'total' => (string) $guardada->total, 'detalle' => $guardada->detalle ?? []];
        }
        $mes = CarbonImmutable::parse($periodo.'-01', self::zona());
        [$desde, $hasta] = [$mes->format('Y-m-d'), $mes->endOfMonth()->format('Y-m-d')];
        $jornadas = SimulacionJornada::query()->where('corrida_id', $corridaId)->where('empleado_id', $e->id)->where('estado', 'cerrada')
            ->where('fecha', '>=', $desde)->where('fecha', '<', self::diaSiguiente($hasta))->get();
        $sum = fn (string $campo) => $jornadas->reduce(fn ($s, $j) => bcadd($s, (string) $j->{$campo}, 2), '0.00');
        $comisiones = SimulacionComision::query()->where('corrida_id', $corridaId)->where('empleado_id', $e->id)->where('fecha', '>=', $desde)->where('fecha', '<', self::diaSiguiente($hasta))
            ->pluck('importe')->reduce(fn ($s, $v) => bcadd($s, (string) $v, 2), '0.00');

        // Objetivos: se cuentan solo las tareas completadas en el período (operaciones reales).
        $inicioUtc = $mes->utc()->format('Y-m-d H:i:s.v');
        $finUtc = $mes->addMonth()->utc()->format('Y-m-d H:i:s.v');
        $tareas = SimulacionEmpleadoTarea::query()->where('corrida_id', $corridaId)->where('empleado_id', $e->id)->where('estado', 'completada')
            ->where('fin', '>=', $inicioUtc)->where('fin', '<', $finUtc)->get(['tipo', 'importe', 'datos']);
        $objetivos = [];
        $bonos = '0.00';
        foreach ($e->objetivos ?? [] as $o) {
            $tipo = $o['tipo'] ?? '';
            if (! isset(CatalogoPersonal::OBJETIVOS[$tipo])) {
                continue;
            }
            $deTipo = $tareas->where('tipo', CatalogoPersonal::OBJETIVOS[$tipo]['tarea']);
            if (str_starts_with($tipo, 'ventas')) {
                $deTipo = $deTipo->filter(fn ($t) => ($t->datos['concretada'] ?? false) === true);
            }
            $logrado = $tipo === 'ventas_importe' ? (float) $deTipo->sum(fn ($t) => (float) $t->importe) : $deTipo->count();
            $cumplido = $logrado >= (float) ($o['meta'] ?? 0);
            $bono = self::redondear((string) ($o['bono'] ?? 0));
            if ($cumplido && $cerrada) {
                $bonos = bcadd($bonos, $bono, 2);
            }
            $objetivos[] = ['tipo' => $tipo, 'texto' => CatalogoPersonal::OBJETIVOS[$tipo]['texto'], 'meta' => (float) ($o['meta'] ?? 0), 'logrado' => $logrado,
                'cumplido' => $cumplido, 'bono' => $bono];
        }
        $ausencias = $jornadas->where('asistencia', 'ausente')->count();
        $tardes = $jornadas->where('asistencia', 'tarde')->count();
        $cumplePresentismo = $jornadas->isNotEmpty() && $ausencias === 0 && $tardes <= (int) $p->parametro('max_tardes_presentismo');
        $bonoPresentismo = self::redondear((string) $e->bono_presentismo);
        if ($cumplePresentismo && $cerrada && bccomp($bonoPresentismo, '0', 2) > 0) {
            $bonos = bcadd($bonos, $bonoPresentismo, 2);
        }
        $cargasVariables = self::redondear(bcmul(bcadd($comisiones, $bonos, 2), bcdiv((string) $p->parametro('cargas_sociales_pct'), '100', 6), 8));
        $cargas = bcadd($sum('cargas'), $cargasVariables, 2);
        $total = bcadd(bcadd(bcadd(bcsub($sum('costo_base'), $sum('descuento'), 2), $sum('costo_extra'), 2), bcadd($comisiones, $bonos, 2), 2), $cargas, 2);

        return [
            'periodo' => $periodo, 'desde' => $desde, 'hasta' => $hasta, 'cerrada' => $cerrada,
            'base' => $sum('costo_base'), 'descuentos' => $sum('descuento'), 'extras' => $sum('costo_extra'), 'comisiones' => $comisiones,
            'bonificaciones' => $bonos, 'cargas' => $cargas, 'total' => $total,
            'detalle' => [
                'jornadas' => $jornadas->count(),
                'horas' => round($jornadas->sum('minutos_trabajados') / 60, 2),
                'horas_extra' => round($jornadas->sum('minutos_extra') / 60, 2),
                'ausencias' => $ausencias, 'tardes' => $tardes,
                'objetivos' => $objetivos,
                'presentismo' => ['cumple' => $cumplePresentismo, 'bono' => $bonoPresentismo, 'aplicado' => $cumplePresentismo && $cerrada && bccomp($bonoPresentismo, '0', 2) > 0],
            ],
        ];
    }

    /**
     * Costo laboral de una corrida en un rango de fechas (o toda la corrida): por empleado
     * y total, con costo por hora trabajada y por jornada. Incluye las liquidaciones
     * cerradas (bonificaciones) y, del período abierto, jornadas y comisiones.
     *
     * @return array{empleados: list<array>, total: string, horas: float, jornadas: int, costo_hora: ?string, costo_jornada: ?string, desde: ?string, hasta: ?string}
     */
    public static function costos(int $corridaId, ?string $desde = null, ?string $hasta = null, ?int $empleadoId = null): array
    {
        $jq = SimulacionJornada::query()->where('corrida_id', $corridaId)->where('estado', 'cerrada')
            ->when($desde, fn ($q) => $q->where('fecha', '>=', $desde))->when($hasta, fn ($q) => $q->where('fecha', '<', self::diaSiguiente($hasta)))
            ->when($empleadoId, fn ($q) => $q->where('empleado_id', $empleadoId));
        $porEmpleado = (clone $jq)->selectRaw('empleado_id, count(*) as jornadas, sum(minutos_trabajados) as minutos, sum(minutos_extra) as extra, '
            ."sum(case when asistencia = 'ausente' then 1 else 0 end) as ausencias, sum(case when asistencia = 'tarde' then 1 else 0 end) as tardes, "
            ."sum(case when asistencia in ('presente','tarde') then 1 else 0 end) as trabajadas, "
            .'sum(costo_base) as base, sum(descuento) as descuento, sum(costo_extra) as costo_extra, sum(cargas) as cargas, sum(total) as total, sum(tareas) as tareas, sum(errores) as errores')
            ->groupBy('empleado_id')->get()->keyBy('empleado_id');
        $comisiones = SimulacionComision::query()->where('corrida_id', $corridaId)
            ->when($desde, fn ($q) => $q->where('fecha', '>=', $desde))->when($hasta, fn ($q) => $q->where('fecha', '<', self::diaSiguiente($hasta)))
            ->when($empleadoId, fn ($q) => $q->where('empleado_id', $empleadoId))
            ->selectRaw('empleado_id, sum(importe) as importe')->groupBy('empleado_id')->pluck('importe', 'empleado_id');
        // Bonificaciones: las de las liquidaciones cerradas cuyo período cae en el rango.
        $bonos = SimulacionLiquidacion::query()->where('corrida_id', $corridaId)
            ->when($desde, fn ($q) => $q->where('hasta', '>=', $desde))->when($hasta, fn ($q) => $q->where('desde', '<=', $hasta))
            ->when($empleadoId, fn ($q) => $q->where('empleado_id', $empleadoId))->get();
        $p = SimulacionPersonal::actual();
        $pctCargas = bcdiv((string) $p->parametro('cargas_sociales_pct'), '100', 6);
        $ids = $porEmpleado->keys()->merge($comisiones->keys())->merge($bonos->pluck('empleado_id'))->unique();
        $empleados = SimulacionEmpleado::query()->whereIn('id', $ids)->orderBy('apellido')->orderBy('nombre')->get();
        $filas = [];
        $total = '0.00';
        $minutos = 0;
        $trabajadas = 0;
        foreach ($empleados as $e) {
            $j = $porEmpleado[$e->id] ?? null;
            $com = self::redondear((string) ($comisiones[$e->id] ?? '0'));
            $bon = $bonos->where('empleado_id', $e->id)->reduce(fn ($s, $l) => bcadd($s, (string) $l->bonificaciones, 2), '0.00');
            $cargasVar = self::redondear(bcmul(bcadd($com, $bon, 2), $pctCargas, 8));
            $fijo = $j ? self::redondear((string) $j->total) : '0.00';
            $sub = bcadd(bcadd($fijo, bcadd($com, $bon, 2), 2), $cargasVar, 2);
            $min = (int) ($j->minutos ?? 0);
            $filas[] = [
                'empleado_id' => $e->id, 'nombre' => $e->nombreCompleto(), 'rol' => CatalogoPersonal::ROLES[$e->rol]['texto'] ?? $e->rol,
                'modalidad' => CatalogoPersonal::MODALIDADES[$e->modalidad] ?? $e->modalidad,
                'jornadas' => (int) ($j->jornadas ?? 0), 'trabajadas' => (int) ($j->trabajadas ?? 0), 'horas' => round($min / 60, 2),
                'horas_extra' => round(((int) ($j->extra ?? 0)) / 60, 2), 'ausencias' => (int) ($j->ausencias ?? 0), 'tardes' => (int) ($j->tardes ?? 0),
                'base' => self::redondear((string) ($j->base ?? '0')), 'descuentos' => self::redondear((string) ($j->descuento ?? '0')),
                'extras' => self::redondear((string) ($j->costo_extra ?? '0')), 'comisiones' => $com, 'bonificaciones' => $bon,
                'cargas' => bcadd(self::redondear((string) ($j->cargas ?? '0')), $cargasVar, 2), 'total' => $sub,
                'tareas' => (int) ($j->tareas ?? 0), 'errores' => (int) ($j->errores ?? 0),
                'costo_hora' => $min > 0 ? self::redondear(bcdiv(bcmul($sub, '60', 8), (string) $min, 8)) : null,
                'costo_jornada' => ($j->trabajadas ?? 0) > 0 ? self::redondear(bcdiv($sub, (string) $j->trabajadas, 8)) : null,
            ];
            $total = bcadd($total, $sub, 2);
            $minutos += $min;
            $trabajadas += (int) ($j->trabajadas ?? 0);
        }

        return [
            'empleados' => $filas, 'total' => $total, 'horas' => round($minutos / 60, 2), 'jornadas' => $trabajadas,
            'costo_hora' => $minutos > 0 ? self::redondear(bcdiv(bcmul($total, '60', 8), (string) $minutos, 8)) : null,
            'costo_jornada' => $trabajadas > 0 ? self::redondear(bcdiv($total, (string) $trabajadas, 8)) : null,
            'desde' => $desde, 'hasta' => $hasta,
        ];
    }

    // ---------------------------------------------------------------- Horarios y valores

    /** Entrada y salida del empleado en ese día (zona del reloj) o null si no trabaja. */
    public static function franja(SimulacionEmpleado $e, CarbonImmutable $dia): ?array
    {
        $h = $e->horarioDia($dia->dayOfWeekIso);
        if ($h === null) {
            return null;
        }
        [$he, $me] = array_map('intval', explode(':', $h['entrada']));
        [$hs, $ms] = array_map('intval', explode(':', $h['salida']));
        $base = $dia->startOfDay();

        return [$base->setTime($he, $me), $base->setTime($hs, $ms)];
    }

    /** Minutos entre dos instantes del mismo día, sin el descanso si no es pago. */
    public static function minutosNetos(SimulacionEmpleado $e, CarbonImmutable $desde, CarbonImmutable $hasta): int
    {
        $total = max(0, (int) floor(($hasta->getTimestamp() - $desde->getTimestamp()) / 60));

        return max(0, $total - ($e->descanso()['pago'] ? 0 : self::descansoEntre($e, $desde, $hasta)));
    }

    /** Minutos del descanso que caen entre dos instantes. */
    public static function descansoEntre(SimulacionEmpleado $e, CarbonImmutable $desde, CarbonImmutable $hasta): int
    {
        $d = $e->descanso();
        if ($d['inicio'] === null || $d['minutos'] <= 0) {
            return 0;
        }
        [$h, $m] = array_map('intval', explode(':', $d['inicio']));
        $ini = $desde->setTimezone(self::zona())->startOfDay()->setTime($h, $m);
        $fin = $ini->addMinutes($d['minutos']);
        $a = max($ini->getTimestamp(), $desde->getTimestamp());
        $b = min($fin->getTimestamp(), $hasta->getTimestamp());

        return max(0, (int) floor(($b - $a) / 60));
    }

    /** ¿Está en su descanso en ese instante? */
    public static function enDescanso(SimulacionEmpleado $e, CarbonInterface $t): bool
    {
        $d = $e->descanso();
        if ($d['inicio'] === null || $d['minutos'] <= 0) {
            return false;
        }
        $local = CarbonImmutable::instance($t)->setTimezone(self::zona());
        [$h, $m] = array_map('intval', explode(':', $d['inicio']));
        $ini = $local->startOfDay()->setTime($h, $m);

        return $local >= $ini && $local < $ini->addMinutes($d['minutos']);
    }

    /** Horas mensuales programadas: horas semanales netas × 52 ÷ 12. */
    public static function horasMensuales(SimulacionEmpleado $e): string
    {
        $min = 0;
        $lunes = CarbonImmutable::parse('2026-01-05', self::zona()); // un lunes cualquiera
        foreach (range(0, 6) as $i) {
            $f = self::franja($e, $lunes->addDays($i));
            if ($f !== null) {
                $min += self::minutosNetos($e, $f[0], $f[1]);
            }
        }

        return bcdiv(bcmul((string) $min, '52', 8), bcmul('60', '12', 8), 8);
    }

    public static function valorHora(SimulacionEmpleado $e, int $minutosDia): string
    {
        $sueldo = (string) $e->sueldo;

        return match ($e->modalidad) {
            'por_hora' => bcadd($sueldo, '0', 4),
            'jornal' => $minutosDia > 0 ? bcdiv(bcmul($sueldo, '60', 8), (string) $minutosDia, 4) : '0.0000',
            default => bccomp(self::horasMensuales($e), '0', 8) > 0 ? bcdiv($sueldo, self::horasMensuales($e), 4) : '0.0000',
        };
    }

    private static function monto(int|string $minutos, string $valorHora): string
    {
        return self::redondear(bcmul(bcdiv((string) $minutos, '60', 8), $valorHora, 8));
    }

    /** Redondeo a centavos, mitad hacia arriba. */
    public static function redondear(string $v): string
    {
        $v = $v === '' ? '0' : $v;

        return bccomp($v, '0', 8) >= 0 ? bcadd($v, '0.005', 2) : bcsub($v, '0.005', 2);
    }

    private static function esFeriado(CalendarioLaboral $cal, CarbonImmutable $dia): bool
    {
        return str_contains(mb_strtolower((string) $cal->motivoCierre($dia)), 'feriado');
    }

    /** Límite superior exclusivo de un rango de días (AAAA-MM-DD): incluye el último día aunque la base guarde hora. */
    private static function diaSiguiente(string $dia): string
    {
        return CarbonImmutable::parse(substr($dia, 0, 10))->addDay()->format('Y-m-d');
    }
}
