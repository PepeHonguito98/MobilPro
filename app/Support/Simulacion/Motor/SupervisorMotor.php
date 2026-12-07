<?php

namespace App\Support\Simulacion\Motor;

use App\Models\SimulacionMotor;
use App\Support\Simulacion\Tiempo\RelojNegocio;

/**
 * Supervisión del motor (etapa R0). El estado guardado dice lo que el motor DEBERÍA estar
 * haciendo; la salud lo contrasta con la actividad real del proceso:
 *
 * - el candado (PostgreSQL): si nadie lo tiene, no hay proceso vivo, diga lo que diga la
 *   base;
 * - el latido: si el proceso tiene el candado pero no late, está colgado.
 *
 * Salud: detenido | iniciando | no_arranco | funcionando | pausado | deteniendo |
 *        sin_respuesta | detenido_inesperadamente | error_lanzamiento | error
 *
 * Arranque (estabilización R0): mientras el motor está «iniciando», cada consulta del
 * panel revisa el proceso lanzado. Si terminó sin tomar el motor, o si no confirmó dentro
 * del tiempo máximo, el estado pasa a «error» con el motivo real (lo que el proceso
 * escribió): nunca queda colgado en «Iniciando…».
 */
final class SupervisorMotor
{
    public const TEXTOS = [
        'detenido' => 'Detenido',
        'iniciando' => 'Iniciando…',
        'no_arranco' => 'No arrancó',
        'funcionando' => 'Funcionando',
        'pausado' => 'En pausa',
        'deteniendo' => 'Deteniéndose…',
        'sin_respuesta' => 'Sin respuesta',
        'detenido_inesperadamente' => 'Detenido inesperadamente',
        'error_lanzamiento' => 'Error de lanzamiento',
        'error' => 'Error',
    ];

    public static function umbralSinRespuestaMs(int $intervaloMs): int
    {
        return max((int) config('simulacion.sin_respuesta_ms', 20000), 3 * min($intervaloMs, (int) config('simulacion.latido_ms', 5000)) + 5000);
    }

    /** ¿Hay un proceso de motor vivo? true / false; null si no se puede saber. */
    public static function procesoVivo(?SimulacionMotor $m = null): ?bool
    {
        $ocupado = CandadoMotor::ocupado();
        if ($ocupado !== null) {
            return $ocupado;
        }
        $m ??= SimulacionMotor::actual();

        // Sin PostgreSQL: se juzga solo por el latido.
        return $m->token !== null && $m->latido_at !== null && $m->latido_at->diffInMilliseconds(RelojNegocio::real()) < self::umbralSinRespuestaMs($m->intervalo_ms);
    }

    public static function salud(SimulacionMotor $m, ?bool $vivo): string
    {
        $latidoMs = $m->latido_at ? (int) $m->latido_at->diffInMilliseconds(RelojNegocio::real()) : null;
        $latidoVencido = $latidoMs === null || $latidoMs > self::umbralSinRespuestaMs($m->intervalo_ms);

        return match ($m->estado) {
            'error' => $m->lanzamiento_error !== null ? 'error_lanzamiento' : 'error',
            'detenida' => $vivo === true ? 'deteniendo' : 'detenido',
            'iniciando' => $vivo === true ? 'iniciando'
                : ($m->solicitado_at && $m->solicitado_at->diffInMilliseconds(RelojNegocio::real()) > (int) config('simulacion.arranque_ms', 30000) ? 'no_arranco' : 'iniciando'),
            default => match (true) {
                $vivo === false => 'detenido_inesperadamente',
                $latidoVencido => 'sin_respuesta',
                $m->estado === 'pausada' => 'pausado',
                $m->estado === 'deteniendo' => 'deteniendo',
                default => 'funcionando',
            },
        };
    }

    /**
     * Resuelve un arranque pendiente: proceso lanzado que terminó sin tomar el motor, o que
     * no confirmó dentro de simulacion.arranque_ms. Devuelve true si cambió el estado.
     */
    public static function revisarArranque(SimulacionMotor $m, ?bool $vivo): bool
    {
        if ($m->estado !== 'iniciando' || $vivo === true || $m->token !== null || $m->solicitado_at === null) {
            return false;
        }
        $pedido = $m->solicitado_at->format('Y-m-d H:i:s.v');
        $esperaMs = (int) $m->solicitado_at->diffInMilliseconds(RelojNegocio::real());
        if ($m->lanzamiento_pid !== null && $m->lanzamiento_at !== null && $m->lanzamiento_at->diffInMilliseconds(RelojNegocio::real()) > 1500
            && EntornoProcesos::procesoExiste($m->lanzamiento_pid) === false) {
            $texto = LanzadorMotor::leerSalida($m->lanzamiento_salida);

            return ControlMotor::errorDeLanzamiento("El proceso del motor (PID {$m->lanzamiento_pid}) terminó sin llegar a funcionar"
                .($texto !== '' ? ': '.$texto : '. Revisá storage/logs/simulacion-motor.log.'), $m->lanzamiento_salida, $m->lanzamiento_pid, $pedido);
        }
        $limite = (int) config('simulacion.arranque_ms', 30000);
        if ($esperaMs > $limite) {
            $pid = $m->lanzamiento_pid ? " El proceso lanzado (PID {$m->lanzamiento_pid}) sigue sin responder: si no aparece, terminalo con Stop-Process -Id {$m->lanzamiento_pid}." : '';

            return ControlMotor::errorDeLanzamiento('El motor no confirmó su arranque en '.(int) round($limite / 1000).' segundos.'.$pid
                .($m->lanzamiento_pid === null ? ' Iniciá el proceso desde la consola: php artisan simulacion:motor' : ''), $m->lanzamiento_salida, $m->lanzamiento_pid, $pedido);
        }

        return false;
    }

    /** Estado completo para el panel y la consola (sin token, host ni datos de conexión). */
    public static function diagnostico(): array
    {
        $m = SimulacionMotor::actual();
        $vivo = self::procesoVivo($m);
        if (self::revisarArranque($m, $vivo)) {
            $m = SimulacionMotor::actual();
        }
        $salud = self::salud($m, $vivo);

        return [
            'estado' => $m->estado,
            'salud' => $salud,
            'salud_texto' => self::TEXTOS[$salud],
            'aviso' => self::aviso($salud),
            'proceso_activo' => $vivo,
            'pid' => in_array($salud, ['funcionando', 'pausado', 'deteniendo', 'sin_respuesta', 'iniciando'], true) ? $m->pid : null,
            'version' => $m->version,
            'intervalo_ms' => $m->intervalo_ms,
            'iniciado' => $m->iniciado_at?->toIso8601String(),
            'latido' => $m->latido_at?->toIso8601String(),
            'latido_hace_s' => $m->latido_at ? (int) floor($m->latido_at->diffInMilliseconds(RelojNegocio::real()) / 1000) : null,
            'ultimo_ciclo' => $m->ultimo_ciclo_numero === null ? null : [
                'numero' => $m->ultimo_ciclo_numero,
                'fecha' => $m->ultimo_ciclo_at?->toIso8601String(),
                'resultado' => $m->ultimo_ciclo_resultado,
            ],
            'ciclos' => $m->ciclos,
            'exitosas' => $m->exitosas,
            'fallidas' => $m->fallidas,
            'sin_operacion' => $m->sin_operacion,
            'ultimo_error' => $m->ultimo_error,
            'ultimo_error_fecha' => $m->ultimo_error_at?->toIso8601String(),
            'memoria_mb' => $m->memoria_kb ? round($m->memoria_kb / 1024, 1) : null,
            'motivo_detencion' => $m->motivo_detencion,
            'detenido' => $m->detenido_at?->toIso8601String(),
            'lanzamiento' => $m->lanzamiento_at === null && $m->lanzamiento_error === null ? null : [
                'pid' => $m->lanzamiento_pid,
                'fecha' => $m->lanzamiento_at?->toIso8601String(),
                'error' => $m->lanzamiento_error,
            ],
            'arranque_espera_s' => $salud === 'iniciando' && $m->solicitado_at ? (int) floor($m->solicitado_at->diffInMilliseconds(RelojNegocio::real()) / 1000) : null,
            'arranque_limite_s' => (int) round((int) config('simulacion.arranque_ms', 30000) / 1000),
        ];
    }

    private static function aviso(string $salud): ?string
    {
        return match ($salud) {
            'sin_respuesta' => 'El proceso del motor no da señales de vida. Si no se recupera, detenelo desde la consola (php artisan simulacion:control estado muestra el PID).',
            'detenido_inesperadamente' => 'El proceso del motor terminó sin detenerse correctamente. Los datos generados se conservan; podés iniciarlo de nuevo.',
            'no_arranco' => 'Se pidió iniciar el motor pero ningún proceso lo tomó. Inicialo desde la consola: php artisan simulacion:motor',
            'error_lanzamiento' => 'El motor no pudo iniciarse. El motivo está debajo; corregilo y probá «Iniciar» de nuevo.',
            'error' => 'El motor se detuvo por un error. Revisá el último error antes de iniciarlo de nuevo.',
            default => null,
        };
    }
}
