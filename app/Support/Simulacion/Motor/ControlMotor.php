<?php

namespace App\Support\Simulacion\Motor;

use App\Models\SimulacionCorrida;
use App\Models\SimulacionEstado;
use App\Models\SimulacionMotor;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\ReinicioDemo;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Simulador;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Control del motor (etapa R0): las transiciones del ciclo de vida que piden el panel y
 * la consola. Solo cambia el estado guardado; el proceso del motor lo lee en cada vuelta
 * y obedece (pausa, reanuda o termina). Nada de esto ejecuta ciclos.
 *
 * Desde el panel, cada acción exige el permiso «simulacion.usar» (además de la ruta): la
 * protección vive en el servidor, no en que el botón esté oculto.
 *
 *   detenida/error --iniciar--> iniciando --(el proceso toma el candado)--> corriendo
 *   corriendo --pausar--> pausada --reanudar--> corriendo
 *   corriendo/pausada --detener--> deteniendo --(el proceso termina)--> detenida
 */
final class ControlMotor
{
    public static function exigirPermiso(?User $usuario): void
    {
        if ($usuario !== null && ! $usuario->tieneCapacidad('simulacion.usar')) {
            throw new AuthorizationException('No tenés permiso para controlar el simulador.');
        }
    }

    /**
     * Iniciar: valida la seguridad, asegura una corrida activa, lanza el proceso, confirma que
     * arrancó (PID y toma del motor) y deja el estado correcto. Si el lanzamiento falla, el
     * motor queda en «error» con el mensaje real (nunca colgado en «Iniciando…»).
     *
     * @return array{mensaje: string, lanzado: bool, error?: bool}
     */
    public static function iniciar(?User $usuario = null, bool $lanzar = true): array
    {
        self::exigirPermiso($usuario);
        self::verificarEntorno();
        $vivo = SupervisorMotor::procesoVivo();
        // Sin corrida activa, el motor no tendría reloj: se crea (e inicia) una corrida libre.
        $corrida = $vivo === true ? null : Corridas::asegurarActiva($usuario);

        $estado = self::transicion(function (SimulacionMotor $m) use ($usuario, $vivo) {
            if ($vivo === true && in_array($m->estado, ['corriendo', 'pausada', 'iniciando'], true)) {
                return $m->estado; // ya hay un motor: no se lanza otro
            }
            if ($vivo === true && $m->estado === 'deteniendo') {
                throw ValidationException::withMessages(['accion' => 'El motor se está deteniendo. Esperá unos segundos e intentá de nuevo.']);
            }
            $m->fill(['estado' => 'iniciando', 'solicitado_por' => $usuario?->id, 'solicitado_at' => RelojNegocio::real(), 'motivo_detencion' => null,
                'lanzamiento_pid' => null, 'lanzamiento_at' => null, 'lanzamiento_error' => null, 'lanzamiento_salida' => null]);

            return 'iniciando';
        });

        if ($estado !== 'iniciando' || $vivo === true) {
            return ['mensaje' => 'El motor ya está en marcha.', 'lanzado' => false];
        }
        if (! $lanzar) {
            return ['mensaje' => 'Pedido de inicio registrado (corrida '.$corrida?->codigo.').', 'lanzado' => false];
        }

        $r = LanzadorMotor::lanzar();
        if (! $r['ok']) {
            self::errorDeLanzamiento($r['mensaje'], $r['salida'] ?? null);

            return ['mensaje' => $r['mensaje'], 'lanzado' => false, 'error' => true];
        }
        self::transicion(fn (SimulacionMotor $m) => $m->fill(['lanzamiento_pid' => $r['pid'], 'lanzamiento_at' => RelojNegocio::real(), 'lanzamiento_salida' => $r['salida'] ?? null]));

        return self::confirmarArranque($r['pid'] ?? null, $r['salida'] ?? null);
    }

    /**
     * Espera (poco: el servidor web de desarrollo atiende de a un pedido) a que el proceso
     * tome el motor. Si el proceso murió, informa lo que escribió; si todavía no confirmó,
     * queda «Iniciando…» y el supervisor resuelve (confirmado, terminado o vencido).
     *
     * @return array{mensaje: string, lanzado: bool, error?: bool}
     */
    public static function confirmarArranque(?int $pid, ?string $salida): array
    {
        if ($pid === null) {
            return ['mensaje' => 'Motor lanzado. El panel mostrará «Funcionando» cuando el proceso confirme su arranque.', 'lanzado' => true];
        }
        $limite = microtime(true) + max(0, (int) config('simulacion.confirmacion_ms', 6000)) / 1000;
        do {
            usleep(250_000);
            $m = SimulacionMotor::actual();
            if ($m->token !== null && in_array($m->estado, ['corriendo', 'pausada'], true) && SupervisorMotor::procesoVivo($m) === true) {
                return ['mensaje' => "Motor funcionando (PID {$m->pid}).", 'lanzado' => true];
            }
            if ($m->estado !== 'iniciando') {
                break; // otro pedido lo cambió (detener, error)
            }
            if (EntornoProcesos::procesoExiste($pid) === false) {
                $texto = LanzadorMotor::leerSalida($salida);
                $mensaje = "El proceso del motor (PID {$pid}) terminó apenas arrancó".($texto !== '' ? ': '.$texto : ' sin informar el motivo (revisá storage/logs/simulacion-motor.log).');
                self::errorDeLanzamiento($mensaje, $salida, $pid);

                return ['mensaje' => $mensaje, 'lanzado' => false, 'error' => true];
            }
        } while (microtime(true) < $limite);

        return ['mensaje' => "Proceso lanzado (PID {$pid}); todavía no confirmó su arranque. El panel lo mostrará en cuanto lo haga.", 'lanzado' => true];
    }

    /** Deja el motor en «error» con el motivo real del lanzamiento fallido. */
    public static function errorDeLanzamiento(string $mensaje, ?string $salida = null, ?int $pid = null, ?string $solicitadoAt = null): bool
    {
        $mensaje = mb_substr($mensaje, 0, 1000);
        $q = SimulacionMotor::query()->where('estado', 'iniciando')->whereNull('token');
        if ($solicitadoAt !== null) {
            $q->where('solicitado_at', $solicitadoAt);
        }
        $cambio = $q->update([
            'estado' => 'error', 'lanzamiento_error' => $mensaje, 'lanzamiento_salida' => $salida, 'lanzamiento_pid' => $pid, 'ultimo_error' => $mensaje,
            'ultimo_error_at' => RelojNegocio::realTexto(), 'motivo_detencion' => 'Error de lanzamiento', 'detenido_at' => RelojNegocio::realTexto(),
        ]) === 1;
        if ($cambio) {
            RegistroEventos::motor('No se pudo iniciar el motor', 'Error de lanzamiento', 'error', $mensaje);
        }

        return $cambio;
    }

    public static function pausar(?User $usuario = null): void
    {
        self::exigirPermiso($usuario);
        self::transicion(function (SimulacionMotor $m) use ($usuario) {
            if ($m->estado !== 'corriendo') {
                throw ValidationException::withMessages(['accion' => 'Solo se puede pausar un motor en marcha.']);
            }
            $m->fill(['estado' => 'pausada', 'solicitado_por' => $usuario?->id, 'solicitado_at' => now()]);
        });
    }

    /** @return array{mensaje: string, lanzado: bool, error?: bool} */
    public static function reanudar(?User $usuario = null, bool $lanzar = true): array
    {
        self::exigirPermiso($usuario);
        $vivo = SupervisorMotor::procesoVivo();
        self::transicion(function (SimulacionMotor $m) use ($usuario, $vivo) {
            if ($m->estado !== 'pausada') {
                throw ValidationException::withMessages(['accion' => 'Solo se puede reanudar un motor en pausa.']);
            }
            // Si el proceso había terminado estando en pausa, se lanza uno nuevo (que continúa).
            $m->fill(['estado' => $vivo === false ? 'iniciando' : 'corriendo', 'solicitado_por' => $usuario?->id, 'solicitado_at' => RelojNegocio::real(),
                'lanzamiento_pid' => null, 'lanzamiento_at' => null, 'lanzamiento_error' => null, 'lanzamiento_salida' => null]);
        });
        if ($vivo === false && $lanzar) {
            self::verificarEntorno();
            $r = LanzadorMotor::lanzar();
            if (! $r['ok']) {
                self::errorDeLanzamiento($r['mensaje'], $r['salida'] ?? null);

                return ['mensaje' => $r['mensaje'], 'lanzado' => false, 'error' => true];
            }
            self::transicion(fn (SimulacionMotor $m) => $m->fill(['lanzamiento_pid' => $r['pid'], 'lanzamiento_at' => RelojNegocio::real(), 'lanzamiento_salida' => $r['salida'] ?? null]));

            return self::confirmarArranque($r['pid'] ?? null, $r['salida'] ?? null);
        }

        return ['mensaje' => 'Motor reanudado.', 'lanzado' => false];
    }

    public static function detener(?User $usuario = null, string $motivo = 'Detenido desde el panel'): void
    {
        self::exigirPermiso($usuario);
        $vivo = SupervisorMotor::procesoVivo();
        self::transicion(function (SimulacionMotor $m) use ($usuario, $vivo, $motivo) {
            $m->fill(['solicitado_por' => $usuario?->id, 'solicitado_at' => now(), 'motivo_detencion' => mb_substr($motivo, 0, 200)]);
            if ($vivo === true) {
                $m->estado = 'deteniendo'; // el proceso termina su ciclo y se va
            } else {
                // No hay proceso (o murió): se marca detenido directamente.
                $m->fill(['estado' => 'detenida', 'pid' => null, 'token' => null, 'detenido_at' => now()]);
            }
        });
    }

    public static function intervalo(int $ms, ?User $usuario = null, bool $soloPermitidos = true): void
    {
        self::exigirPermiso($usuario);
        $min = (int) config('simulacion.intervalo_minimo_ms', 200);
        $max = (int) config('simulacion.intervalo_maximo_ms', 600000);
        if (($soloPermitidos && ! in_array($ms, config('simulacion.intervalos_permitidos'), true)) || $ms < $min || $ms > $max) {
            throw ValidationException::withMessages(['valor' => 'Intervalo no válido.']);
        }
        self::transicion(fn (SimulacionMotor $m) => $m->fill(['intervalo_ms' => $ms]));
    }

    /** Escenario de la simulación (los cuatro heredados; la etapa R7 los hará configurables). */
    public static function escenario(string $escenario, ?User $usuario = null): void
    {
        self::exigirPermiso($usuario);
        if (! array_key_exists($escenario, Simulador::ESCENARIOS)) {
            throw ValidationException::withMessages(['valor' => 'Escenario no válido.']);
        }
        DB::connection(ModoDemo::CONEXION)->transaction(function () use ($escenario) {
            SimulacionEstado::query()->lockForUpdate()->find(SimulacionEstado::actual()->id)->fill(['escenario' => $escenario])->save();
            // El escenario es parte de la configuración de la corrida activa.
            SimulacionCorrida::query()->where('activa', true)->update(['escenario' => $escenario]);
        });
    }

    /**
     * Reiniciar los DATOS de la demo (confirmación explícita, etapa 21). Con el motor vivo
     * no se permite: primero hay que detenerlo, para no borrar mientras escribe.
     */
    public static function reiniciar(?User $usuario = null): void
    {
        self::exigirPermiso($usuario);
        self::verificarEntorno();
        if (SupervisorMotor::procesoVivo() === true) {
            throw ValidationException::withMessages(['accion' => 'Detené el motor antes de reiniciar la simulación.']);
        }
        // La corrida activa se cancela antes de borrar (su foto de resultados se conserva).
        if (($activa = SimulacionCorrida::activa()) !== null) {
            Corridas::cerrar($activa, 'cancelada', $usuario, 'Cancelada por el reinicio de la simulación');
        }
        ReinicioDemo::restaurar();
        SimulacionEstado::actual()->fill(['escenario' => 'jornada', 'velocidad' => 1, 'estado' => 'detenida', 'reloj' => null,
            'pasos' => 0, 'ultimo_paso_at' => null])->save();
        SimulacionReloj::actual(); // reloj detenido, sin corrida
        SimulacionMotor::actual(); // el motor vuelve a empezar de cero (la tabla se vació)
    }

    /** El panel y la consola solo controlan el motor sobre la base demo verificada. */
    private static function verificarEntorno(): void
    {
        if (! config('simulacion.habilitada')) {
            throw ValidationException::withMessages(['accion' => 'El simulador está deshabilitado en este entorno (SIMULACION_HABILITADA).']);
        }
        try {
            GuardiaAislamiento::verificar();
        } catch (AislamientoViolado $e) {
            throw ValidationException::withMessages(['accion' => $e->getMessage()]);
        }
    }

    /** Aplica un cambio a la fila del motor con bloqueo (dos pedidos a la vez no se pisan). */
    private static function transicion(callable $cambio): mixed
    {
        return DB::connection(ModoDemo::CONEXION)->transaction(function () use ($cambio) {
            $m = SimulacionMotor::paraActualizar();
            $r = $cambio($m);
            $m->save();

            return $r;
        });
    }
}
