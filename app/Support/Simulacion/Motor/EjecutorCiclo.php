<?php

namespace App\Support\Simulacion\Motor;

use App\Models\SimulacionCiclo;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEstado;
use App\Models\SimulacionMotor;
use App\Models\SimulacionReloj;
use App\Support\Actividad\RegistroActividad;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Personal\ComportamientoEmpleados;
use App\Support\Simulacion\Simulador;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Ejecución de UN ciclo (una operación) del motor (etapas R0–R2):
 *
 * 1. Verifica el aislamiento contra la base efectiva (GuardiaAislamiento).
 * 2. Abre una transacción en la base demo y bloquea el reloj y el estado (el avance manual
 *    del reloj y los puntos de control no se mezclan con un ciclo a medio hacer).
 * 3. Reserva el número de ciclo (único: idempotencia).
 * 4. Ejecuta la operación con los servicios reales (Simulador) con la hora de negocio
 *    CONGELADA en el instante virtual del ciclo (RelojNegocio) y la base real en solo
 *    lectura (BloqueoEscriturasReales). Todo lo que la operación fecha usa ese instante.
 * 5. Registra resultado, eventos (con su corrida) y contadores en la MISMA transacción.
 *
 * Si algo falla, la transacción se deshace entera y el ciclo se registra aparte como
 * «fallido». Un riesgo de aislamiento no es recuperable: se propaga y detiene el motor.
 *
 * Sin $instante (llamada directa, sin el motor): el reloj avanza unos minutos dentro del
 * horario abierto, como un paso manual.
 *
 * Bloque 2 (R4): con $decision la operación del ciclo es la de un empleado virtual
 * (terminar su tarea, resolver una intervención o elegir una tarea nueva), con las mismas
 * garantías: aislamiento, transacción única, hora virtual congelada y número de ciclo.
 */
final class EjecutorCiclo
{
    /** @return array{numero: int, uuid: string, resultado: string, operacion: ?string, error: ?string, duracion_ms: int, instante: string} */
    public static function ejecutar(?string $motorToken = null, ?CarbonInterface $instante = null, bool $consumirCredito = false, ?array $decision = null): array
    {
        GuardiaAislamiento::verificar();
        // Toda operación pertenece a una corrida (si no hay, se crea una libre).
        $corrida = SimulacionCorrida::activa() ?? Corridas::asegurarActiva();
        $uuid = (string) Str::uuid();
        $inicio = RelojNegocio::real();
        $t0 = hrtime(true);
        $momento = null;

        try {
            return BloqueoEscriturasReales::durante(fn () => DB::connection(ModoDemo::CONEXION)->transaction(function () use ($uuid, $inicio, $t0, $motorToken, $instante, $consumirCredito, $corrida, $decision, &$momento) {
                $reloj = SimulacionReloj::paraActualizar();
                $estado = SimulacionEstado::query()->lockForUpdate()->find(SimulacionEstado::actual()->id);
                $momento = self::momento($reloj, $corrida, $instante, $estado);
                $numero = self::siguienteNumero($estado);
                $ciclo = SimulacionCiclo::query()->create([
                    'numero' => $numero, 'uuid' => $uuid, 'motor_token' => $motorToken, 'estado' => 'en_curso', 'inicio' => $inicio,
                    'corrida_id' => $corrida->id, 'instante_virtual' => $momento,
                ]);

                // Bloque 2 (R4): con una decisión de empleado, la operación la hace el empleado virtual.
                $operador = $decision !== null
                    ? new ComportamientoEmpleados(new RegistroEventos($ciclo->id, $estado, $corrida->id), RelojVirtual::calendario($corrida), $corrida, $ciclo->id)
                    : new Simulador($estado, new RegistroEventos($ciclo->id, $estado, $corrida->id), RelojVirtual::calendario($corrida));
                $resultado = RegistroActividad::comoSimulacion(fn () => RelojNegocio::congelar($momento, fn () => $decision !== null ? $operador->ejecutar($decision) : $operador->ejecutar()));
                FalloPrueba::quizas('tras_operacion', $numero);
                FalloPrueba::quizas('escritura_real');

                $duracion = (int) round((hrtime(true) - $t0) / 1e6);
                // R11: la columna es varchar(30) y «empleado.control_calidad.inicio» tiene 31; en
                // PostgreSQL eso tiraba el ciclo (sqlite no controla el largo). Sin migración: se
                // guarda recortado; el código completo sigue en el evento y en la respuesta.
                $ciclo->fill(['estado' => $resultado['resultado'], 'operacion' => self::recortar($resultado['operacion'] ?? null), 'fin' => RelojNegocio::real(), 'duracion_ms' => $duracion,
                    'error' => $resultado['motivo']])->save();
                $estado->fill(['pasos' => $numero, 'ultimo_paso_at' => RelojNegocio::real(), 'reloj' => $momento->setTimezone($reloj->zona)->format('Y-m-d H:i:s')])->save();
                if ($consumirCredito) {
                    $reloj->fill(['credito' => max(0, $reloj->credito - 1)])->save();
                }
                self::contar($numero, $resultado['resultado'], $resultado['resultado'] === 'rechazado' ? $resultado['motivo'] : null, false);

                return ['numero' => $numero, 'uuid' => $uuid, 'resultado' => $resultado['resultado'], 'operacion' => $resultado['operacion'],
                    'error' => $resultado['motivo'], 'duracion_ms' => $duracion, 'instante' => $momento->toIso8601String()];
            }));
        } catch (AislamientoViolado $e) {
            throw $e;
        } catch (Throwable $e) {
            // La transacción del ciclo ya se deshizo: no quedó ningún movimiento parcial.
            $mensaje = mb_substr(class_basename($e).': '.$e->getMessage(), 0, 1000);
            $duracion = (int) round((hrtime(true) - $t0) / 1e6);
            $numero = DB::connection(ModoDemo::CONEXION)->transaction(function () use ($uuid, $inicio, $motorToken, $mensaje, $duracion, $corrida, $momento, $instante, $consumirCredito) {
                $reloj = SimulacionReloj::paraActualizar();
                $estado = SimulacionEstado::query()->lockForUpdate()->find(SimulacionEstado::actual()->id);
                $numero = self::siguienteNumero($estado);
                $virtual = $momento ?? ($instante ? CarbonImmutable::instance($instante) : ($reloj->instante ? CarbonImmutable::instance($reloj->instante) : null));
                $ciclo = SimulacionCiclo::query()->create([
                    'numero' => $numero, 'uuid' => $uuid, 'motor_token' => $motorToken, 'estado' => 'fallido', 'inicio' => $inicio,
                    'fin' => RelojNegocio::real(), 'duracion_ms' => $duracion, 'error' => $mensaje, 'corrida_id' => $corrida->id, 'instante_virtual' => $virtual,
                ]);
                $estado->fill(['pasos' => $numero, 'ultimo_paso_at' => RelojNegocio::real()])->save();
                if ($consumirCredito) {
                    // Un fallo también consume la operación: no se reintenta en bucle.
                    $reloj->fill(['credito' => max(0, $reloj->credito - 1)])->save();
                }
                (new RegistroEventos($ciclo->id, null, $corrida->id))->registrar('Motor', 'sistema', 'sistema', 'El ciclo falló y se deshizo completo', null, null,
                    'Sin cambios en los datos', null, 'error', $mensaje, null, 'motor.error', $virtual);
                self::contar($numero, 'fallido', $mensaje, true);

                return $numero;
            });

            return ['numero' => $numero, 'uuid' => $uuid, 'resultado' => 'fallido', 'operacion' => null, 'error' => $mensaje, 'duracion_ms' => $duracion,
                'instante' => $momento?->toIso8601String() ?? ''];
        }
    }

    /**
     * Instante virtual del ciclo. Con $instante (el motor lo calculó dentro del horario
     * abierto) se usa ese; si no, el reloj avanza unos minutos (paso manual), saltando a la
     * próxima apertura si el local está cerrado.
     */
    private static function momento(SimulacionReloj $reloj, SimulacionCorrida $corrida, ?CarbonInterface $instante, SimulacionEstado $estado): CarbonImmutable
    {
        if ($reloj->instante === null) {
            throw new RuntimeException('El reloj virtual no está iniciado: no se ejecuta una operación sin hora de negocio.');
        }
        if ($instante !== null) {
            return CarbonImmutable::instance($instante)->utc();
        }
        $azar = new GeneradorDemo(104729 * ($estado->pasos + 1) + $corrida->id);
        $desde = CarbonImmutable::instance($reloj->instante)->utc();
        $t = $desde->addMinutes($azar->entero(3, 9));
        $cal = RelojVirtual::calendario($corrida);
        if (! $corrida->fuera_de_horario && ! $cal->abierto($t)) {
            $t = ($cal->proximaApertura($t) ?? $t)->addMinutes($azar->entero(0, 10))->utc();
        }
        if ($corrida->fin_previsto_virtual !== null && $t > $corrida->fin_previsto_virtual) {
            throw new RuntimeException('La corrida llegó a su fin previsto: no se ejecutan más operaciones.');
        }
        $ms = (int) round(($t->getTimestamp() - $desde->getTimestamp()) * 1000);
        $reloj->fill(['instante' => $t, 'ultimo_paso' => $t, 'virtual_ms' => $reloj->virtual_ms + $ms, 'actualizado_at' => RelojNegocio::real()])->save();

        return $t;
    }

    /** Largo de simulacion_ciclos.operacion (migración R0). */
    public const LARGO_OPERACION = 30;

    /** Código de operación ajustado al largo de la columna. */
    public static function recortar(?string $operacion): ?string
    {
        return $operacion === null ? null : mb_substr($operacion, 0, self::LARGO_OPERACION);
    }

    /** El próximo número libre (nunca repite uno ya registrado aunque el estado se haya quedado atrás). */
    private static function siguienteNumero(SimulacionEstado $estado): int
    {
        return max((int) $estado->pasos, (int) SimulacionCiclo::query()->max('numero')) + 1;
    }

    /** Contadores del motor, en la misma transacción que el ciclo (hora real). */
    private static function contar(int $numero, string $resultado, ?string $error, bool $fallo): void
    {
        $m = SimulacionMotor::paraActualizar();
        $m->ciclos++;
        match ($resultado) {
            'exitoso' => $m->exitosas++,
            'rechazado', 'fallido' => $m->fallidas++,
            default => $m->sin_operacion++,
        };
        $m->fallos_consecutivos = $fallo ? $m->fallos_consecutivos + 1 : 0;
        $m->fill(['ultimo_ciclo_numero' => $numero, 'ultimo_ciclo_at' => RelojNegocio::real(), 'ultimo_ciclo_resultado' => $resultado]);
        if ($error !== null) {
            $m->fill(['ultimo_error' => $error, 'ultimo_error_at' => RelojNegocio::real()]);
        }
        $m->save();
    }
}
