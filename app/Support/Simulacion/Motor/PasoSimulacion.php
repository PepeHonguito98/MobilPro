<?php

namespace App\Support\Simulacion\Motor;

use App\Models\SimulacionCorrida;
use App\Models\SimulacionEstado;
use App\Models\SimulacionMotor;
use App\Models\SimulacionReloj;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Corridas\PuntosControl;
use App\Support\Simulacion\Escenarios\EconomiaSimulada;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Intervenciones\Intervenciones;
use App\Support\Simulacion\Negocio\ContabilidadSimulada;
use App\Support\Simulacion\Personal\ComportamientoEmpleados;
use App\Support\Simulacion\Personal\Nomina;
use App\Support\Simulacion\Personal\Personal;
use App\Support\Simulacion\Tiempo\ProgramadorEventos;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Un paso del motor (cada intervalo técnico), sobre el tramo de tiempo virtual que avanzó
 * el reloj desde el paso anterior:
 *
 * 1. Registra las aperturas y cierres del local que ocurrieron en el tramo.
 * 2. Procesa los vencimientos del tramo, en orden (ProgramadorEventos).
 * 3. Ejecuta las operaciones que corresponden:
 *    - ritmo «tiempo»: según las horas virtuales con el local abierto × operaciones por
 *      hora (a ×32 hay 32 veces más operaciones por minuto real que a ×1, como en un
 *      negocio real acelerado), con un tope por paso; cada operación en un instante al
 *      azar DENTRO del horario abierto del tramo;
 *    - ritmo «ciclo»: una operación por ciclo técnico si el local está abierto.
 * 4. Al cierre de cada jornada, un punto de control automático (si está habilitado).
 *
 * Con el local cerrado no se generan operaciones (salvo que la corrida lo permita).
 *
 * Bloque 2: antes de las operaciones se procesan la asistencia y la nómina de los
 * empleados virtuales hasta la hora virtual del paso (R5). Con el modo empleados, el
 * crédito de operaciones se convierte en clientes que llegan y las operaciones las hacen
 * los empleados (R4: ComportamientoEmpleados::paso).
 */
final class PasoSimulacion
{
    /** @return array{estado: string, motivo?: string, ciclos: list<array>, vencimientos: int, cambios: int, punto?: ?string} */
    public static function ejecutar(?string $token): array
    {
        GuardiaAislamiento::verificar();
        $reloj = SimulacionReloj::actual();
        $corrida = $reloj->corrida_id ? SimulacionCorrida::query()->find($reloj->corrida_id) : null;
        if ($corrida === null || $corrida->estado !== 'en_curso' || $reloj->estado !== 'corriendo' || $reloj->instante === null) {
            return ['estado' => 'espera', 'motivo' => $corrida === null ? 'sin corrida activa' : 'reloj o corrida en pausa', 'ciclos' => [], 'vencimientos' => 0, 'cambios' => 0];
        }
        $hasta = CarbonImmutable::instance($reloj->instante)->utc();
        $desde = $reloj->ultimo_paso ? CarbonImmutable::instance($reloj->ultimo_paso)->utc() : $hasta;
        if ($desde > $hasta) {
            $desde = $hasta;
        }
        $cal = RelojVirtual::calendario($corrida);

        // 1. Aperturas y cierres del tramo.
        $cambios = $cal->cambios($desde, $hasta, 10);
        $cierre = null;
        foreach ($cambios as $c) {
            DB::connection(ModoDemo::CONEXION)->transaction(fn () => RegistroEventos::sistema(
                $c['tipo'] === 'apertura' ? 'Abrió el local' : 'Cerró el local',
                ($c['tipo'] === 'apertura' ? 'Horario de hoy: ' : 'Jornada ').$c['franja']['apertura']->format('H:i').'–'.$c['franja']['cierre']->format('H:i')
                    .($c['franja']['tipo'] === 'especial' ? ' (horario especial)' : ($c['franja']['tipo'] === 'extraordinaria' ? ' (jornada extraordinaria)' : '')),
                'calendario', 'calendario.'.$c['tipo'], $c['instante'], null, $corrida->id));
            if ($c['tipo'] === 'cierre') {
                $cierre = $c['instante'];
            }
        }

        // Cada paso lee los escenarios vigentes de nuevo (pueden cambiar desde el panel, en otro proceso).
        Escenarios::olvidar();
        // 2. Bloque 3 (R7/R8): escenarios que empiezan o terminan, intervenciones que vencen (hora virtual) y gastos del día.
        Escenarios::anunciar($desde, $hasta, $corrida->id);
        Intervenciones::procesarHasta($hasta);
        EconomiaSimulada::gastosHasta($desde, $hasta, $corrida, $cal);

        // 2a. Vencimientos del tramo.
        $vencimientos = ProgramadorEventos::procesarHasta($hasta, 50);

        // 2b. Bloque 2 (R5): asistencia y nómina de los empleados virtuales hasta esta hora virtual.
        $nomina = Nomina::procesarHasta($hasta, $corrida, $desde);

        // 3. Operaciones.
        $azar = new GeneradorDemo(15485863 + (int) SimulacionEstado::actual()->pasos * 31 + (int) ($reloj->virtual_ms % 1000003));
        if (Personal::modoEmpleados()) {
            // Bloque 2 (R4): las operaciones las hacen los empleados virtuales.
            $ciclos = ComportamientoEmpleados::paso($token, $desde, $hasta, $corrida, $cal, $azar);
            SimulacionReloj::query()->whereKey($reloj->id)->where(fn ($q) => $q->whereNull('ultimo_paso')->orWhere('ultimo_paso', '<', $hasta->format('Y-m-d H:i:s.v')))
                ->update(['ultimo_paso' => $hasta->format('Y-m-d H:i:s.v')]);

            return ['estado' => 'ok', 'ciclos' => $ciclos, 'vencimientos' => $vencimientos, 'cambios' => count($cambios),
                'contabilidad' => self::contabilidad($desde, $hasta, $cierre, $corrida, $reloj), 'punto' => self::puntoAutomatico($cierre, $corrida, $reloj),
                'nomina' => $nomina];
        }
        if ($corrida->ritmo === 'ciclo') {
            $instantes = ($corrida->fuera_de_horario || $cal->abierto($hasta)) ? [$hasta] : [];
        } else {
            $n = (int) min(floor($reloj->credito), (int) config('simulacion.max_operaciones_por_paso', 4));
            $instantes = $n > 0 ? $cal->instantesAbiertos($desde, $hasta, $n, $azar, $corrida->fuera_de_horario) : [];
            if ($n > 0 && $instantes === []) {
                // Crédito de un tramo anterior pero ahora no hay horario abierto: no se arrastra.
                SimulacionReloj::query()->whereKey($reloj->id)->update(['credito' => 0]);
            }
        }
        $ciclos = [];
        $maxFallos = (int) config('simulacion.max_fallos_consecutivos', 5);
        foreach ($instantes as $t) {
            $ciclos[] = EjecutorCiclo::ejecutar($token, $t, $corrida->ritmo === 'tiempo');
            if (end($ciclos)['resultado'] === 'fallido' && SimulacionMotor::actual()->fallos_consecutivos >= $maxFallos) {
                break;
            }
        }

        // Hasta acá se generaron operaciones (sin pisar un avance manual posterior).
        SimulacionReloj::query()->whereKey($reloj->id)->where(fn ($q) => $q->whereNull('ultimo_paso')->orWhere('ultimo_paso', '<', $hasta->format('Y-m-d H:i:s.v')))
            ->update(['ultimo_paso' => $hasta->format('Y-m-d H:i:s.v')]);

        return ['estado' => 'ok', 'ciclos' => $ciclos, 'vencimientos' => $vencimientos, 'cambios' => count($cambios),
            'contabilidad' => self::contabilidad($desde, $hasta, $cierre, $corrida, $reloj), 'punto' => self::puntoAutomatico($cierre, $corrida, $reloj),
            'nomina' => $nomina];
    }

    /**
     * S1: al cerrar la jornada (o al pasar la medianoche virtual) la contabilidad de la demo se
     * pone al día con la sincronización real de MobilPro, antes del punto de control automático.
     */
    private static function contabilidad(CarbonImmutable $desde, CarbonImmutable $hasta, ?CarbonImmutable $cierre, SimulacionCorrida $corrida, SimulacionReloj $reloj): ?int
    {
        if (! ContabilidadSimulada::corresponde($desde, $hasta, $cierre, $reloj->zona)) {
            return null;
        }
        try {
            return ContabilidadSimulada::sincronizar($corrida->id, $cierre ?? $hasta, 'cierre de jornada')['creados'];
        } catch (AislamientoViolado $e) {
            throw $e;
        } catch (Throwable $e) {
            // Un problema contable no detiene la operación del local: queda a la vista y se reintenta al próximo cierre.
            report($e);
            DB::connection(ModoDemo::CONEXION)->transaction(fn () => RegistroEventos::sistema('No se pudo poner al día la contabilidad',
                mb_substr($e->getMessage(), 0, 200), 'error', 'contabilidad.error', $hasta, null, $corrida->id));

            return null;
        }
    }

    /** 4. Punto de control automático al cierre de la jornada. */
    private static function puntoAutomatico(?CarbonImmutable $cierre, SimulacionCorrida $corrida, SimulacionReloj $reloj): ?string
    {
        if ($cierre === null || ! config('simulacion.puntos_automaticos', true)) {
            return null;
        }
        try {
            return PuntosControl::crear($corrida, 'Cierre de jornada '.$cierre->setTimezone($reloj->zona)->format('d/m/Y'), null, 'automatico')->nombre;
        } catch (Throwable $e) {
            return 'No se pudo crear el punto automático: '.mb_substr($e->getMessage(), 0, 200);
        }
    }
}
