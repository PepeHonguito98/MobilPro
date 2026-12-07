<?php

namespace App\Support\Simulacion\Motor;

use App\Models\SimulacionMotor;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Monolog\Handler\NullHandler;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * El motor de simulación (etapa R0): proceso de servidor que ejecuta los ciclos mientras
 * la simulación está activa, sin depender del navegador.
 *
 * Arranque: verifica que el simulador esté habilitado, que la demo esté preparada y
 * migrada, y el aislamiento (GuardiaAislamiento) ANTES de escribir nada. Después toma el
 * candado (un solo motor por base demo); si otro lo tiene, informa quién y se va sin
 * operar. Si el candado estaba libre pero la fila decía que había un motor, el anterior
 * murió: se deja constancia y se continúa (recuperación).
 *
 * Bucle (cada ~1 s): lee el estado; obedece pausa y detención; ejecuta un ciclo cuando
 * toca (EjecutorCiclo) y deja su latido. Un riesgo de aislamiento lo detiene en el acto;
 * los fallos recuperables se registran y sigue, salvo que se repitan demasiado.
 *
 * En el proceso del motor las colas corren en línea (sync, siempre sobre la demo), el
 * correo no sale (array) y la caché es de memoria: nada de eso puede terminar en la base
 * real. La base real queda en solo lectura durante cada ciclo (BloqueoEscriturasReales).
 */
final class Motor
{
    public const VERSION = 'R2.0';

    public const SALIDA_OK = 0;

    public const SALIDA_ERROR = 1;

    public const SALIDA_OCUPADO = 2;

    public const SALIDA_NO_DISPONIBLE = 3;

    public const SALIDA_AISLAMIENTO = 4;

    public const SALIDA_BLOQUEO_PERDIDO = 5;

    private bool $interrumpido = false;

    private string $token;

    private CandadoMotor $candado;

    private TiemposSimulacion $tiempos;

    private LoggerInterface $registro;

    private int $codigo = self::SALIDA_OK;

    /** @var callable(string, string): void */
    private $salida;

    /**
     * @param  callable(string, string): void  $salida  (nivel: info|warn|error, mensaje)
     */
    public function __construct(callable $salida, private readonly int $maxCiclos = 0, private readonly ?int $intervaloForzado = null, private readonly bool $desdePanel = false)
    {
        $this->salida = $salida;
        $this->token = (string) Str::uuid();
        $this->candado = new CandadoMotor($this->token);
        $this->tiempos = new TiemposSimulacion;
        // Registro propio, rotado por día (14 días). En los tests no se escribe a disco.
        $this->registro = app()->runningUnitTests()
            ? Log::build(['driver' => 'monolog', 'handler' => NullHandler::class])
            : Log::build(['driver' => 'daily', 'path' => storage_path('logs/simulacion-motor.log'), 'level' => 'debug', 'days' => 14]);
    }

    public function correr(): int
    {
        $conexionAnterior = DB::getDefaultConnection();
        $configAnterior = ['queue.default' => config('queue.default'), 'mail.default' => config('mail.default'), 'cache.default' => config('cache.default')];
        $this->escucharInterrupciones();
        try {
            return $this->correrEnDemo();
        } finally {
            DB::setDefaultConnection($conexionAnterior);
            config($configAnterior);
            $this->dejarDeEscuchar();
        }
    }

    /** Causa legible de un fallo de conexión, sin usuario, clave ni servidor. */
    public static function causaConexion(Throwable $e): string
    {
        $m = mb_strtolower($e->getMessage());

        return match (true) {
            str_contains($m, 'does not exist') || str_contains($m, 'no existe') => 'la base no existe',
            str_contains($m, 'password') || str_contains($m, 'contraseña') || str_contains($m, 'authentication') => 'el servidor rechazó las credenciales',
            str_contains($m, 'refused') || str_contains($m, 'could not connect') || str_contains($m, 'timeout') || str_contains($m, 'timed out') => 'el servidor PostgreSQL no responde',
            default => 'error de conexión',
        };
    }

    private function correrEnDemo(): int
    {
        if (! config('simulacion.habilitada')) {
            return $this->salir(self::SALIDA_NO_DISPONIBLE, 'error', 'El simulador está deshabilitado (SIMULACION_HABILITADA=false). No se inicia.');
        }
        // Bloque 1: un fallo de conexión se informa como tal (sin datos de acceso), distinto de una base sin preparar.
        try {
            DB::connection(ModoDemo::CONEXION)->getPdo();
        } catch (Throwable $e) {
            $nombre = (string) config('database.connections.'.ModoDemo::CONEXION.'.database');

            return $this->salir(self::SALIDA_NO_DISPONIBLE, 'error', "No se pudo conectar con la base de demostración «{$nombre}»: ".self::causaConexion($e).'. No se inicia.');
        }
        if (! ModoDemo::disponible()) {
            return $this->salir(self::SALIDA_NO_DISPONIBLE, 'error', 'La base de demostración no está preparada (php artisan demo:preparar). No se inicia.');
        }

        // Todo lo que sigue usa la base demo, explícitamente.
        ModoDemo::entrar();
        config(['queue.default' => 'sync', 'mail.default' => 'array', 'cache.default' => 'array']);
        DB::connection(ModoDemo::CONEXION)->disableQueryLog();
        DB::connection(ModoDemo::conexionReal())->disableQueryLog();

        try {
            GuardiaAislamiento::verificar();
        } catch (AislamientoViolado $e) {
            // No se escribe en ninguna base: la duda es justamente cuál es la demo.
            return $this->salir(self::SALIDA_AISLAMIENTO, 'error', 'Aislamiento no verificado: '.$e->getMessage());
        }
        if (! Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_motor')) {
            return $this->salir(self::SALIDA_NO_DISPONIBLE, 'error', 'Falta la migración del motor en la base demo (etapa R0). No se inicia.');
        }
        if (CandadoMotor::esPostgres()) {
            DB::connection(ModoDemo::CONEXION)->statement("set application_name = 'mobilpro-motor-simulacion ".substr($this->token, 0, 8)."'");
        }

        // Foto del motor anterior ANTES de tomar el candado (en SQLite el candado es la misma fila).
        $anterior = SimulacionMotor::actual();
        $previo = ['estado' => $anterior->estado, 'token' => $anterior->token, 'pid' => $anterior->pid, 'latido' => $anterior->latido_at?->format('d/m H:i:s')];

        if (! $this->candado->adquirir()) {
            $this->informarTitular();

            return self::SALIDA_OCUPADO;
        }

        try {
            if (! $this->tomarMotor($previo)) {
                return $this->codigo;
            }
            $this->bucle();

            return $this->codigo;
        } catch (AislamientoViolado $e) {
            $this->fatal('Riesgo de aislamiento: '.$e->getMessage(), $e->demoConfiable);

            return self::SALIDA_AISLAMIENTO;
        } catch (Throwable $e) {
            $this->fatal(class_basename($e).': '.mb_substr($e->getMessage(), 0, 800), true);

            return self::SALIDA_ERROR;
        } finally {
            try {
                $this->candado->liberar();
            } catch (Throwable) {
                // Si la conexión se cortó, PostgreSQL ya soltó el candado.
            }
        }
    }

    /** Toma la fila del motor para este proceso. false = no corresponde arrancar. */
    private function tomarMotor(array $previo): bool
    {
        $info = DB::connection(ModoDemo::CONEXION)->transaction(function () use ($previo) {
            $m = SimulacionMotor::paraActualizar();
            if ($this->desdePanel && ! in_array($m->estado, ['iniciando', 'corriendo', 'pausada'], true)) {
                return ['arrancar' => false, 'previo' => $previo];
            }
            // Tenía candado otro proceso que ya no existe (lo soltó PostgreSQL o venció su latido).
            $recuperado = $previo['token'] !== null && $previo['token'] !== $this->token && in_array($previo['estado'], ['iniciando', 'corriendo', 'pausada', 'deteniendo'], true);
            $m->fill([
                'estado' => $m->estado === 'pausada' ? 'pausada' : 'corriendo',
                'token' => $this->token, 'pid' => getmypid() ?: null, 'host' => mb_substr((string) gethostname(), 0, 100), 'version' => self::VERSION,
                'iniciado_at' => RelojNegocio::real(), 'latido_at' => RelojNegocio::real(), 'fallos_consecutivos' => 0, 'detenido_at' => null, 'motivo_detencion' => null,
                'lanzamiento_error' => null,
                'memoria_kb' => (int) (memory_get_usage(true) / 1024),
            ]);
            if ($this->intervaloForzado !== null) {
                $m->intervalo_ms = $this->intervaloForzado;
            }
            $m->save();

            return ['arrancar' => true, 'previo' => $previo, 'recuperado' => $recuperado, 'estado' => $m->estado, 'intervalo' => $m->intervalo_ms];
        });

        if (! $info['arrancar']) {
            $this->salir(self::SALIDA_OK, 'warn', "El pedido de inicio ya no está vigente (estado «{$info['previo']['estado']}»). No se inicia.");

            return false;
        }
        // Sin corrida activa (inicio desde la consola), se crea una corrida libre: toda
        // operación pertenece a una corrida y usa su reloj virtual.
        $corrida = Corridas::asegurarActiva();
        if ($info['recuperado']) {
            $texto = "El proceso anterior (PID {$info['previo']['pid']}) dejó de funcionar sin detenerse; último latido {$info['previo']['latido']}.";
            RegistroEventos::motor('Se recuperó el motor después de una interrupción', $texto);
            $this->informar('warn', 'Recuperación: '.$texto.' El bloqueo vencido se tomó de forma segura (ya no lo tenía ningún proceso).');
        }
        $detalle = 'PID '.getmypid().' · versión '.self::VERSION.' · ciclo cada '.$info['intervalo'].' ms · corrida '.$corrida->codigo.' · base '.GuardiaAislamiento::descripcion();
        RegistroEventos::motor($info['estado'] === 'pausada' ? 'Motor iniciado en pausa (estado anterior)' : 'Motor iniciado', $detalle);
        $this->informar('info', 'Motor iniciado: '.$detalle.($info['estado'] === 'pausada' ? ' — en pausa: reanudalo desde el panel o con «php artisan simulacion:control reanudar».' : ''));

        return true;
    }

    private function bucle(): void
    {
        $proximoCiclo = 0;
        $proximoLatido = 0;
        $ultimoTick = $this->tiempos->ejecucionMs();
        $ciclos = 0;
        $latidoMs = (int) config('simulacion.latido_ms', 5000);
        $maxFallos = (int) config('simulacion.max_fallos_consecutivos', 5);

        while (true) {
            if ($this->interrumpido) {
                $this->finalizar('detenida', 'Interrumpido desde la consola');

                return;
            }
            $m = SimulacionMotor::actual();
            if ($m->token !== $this->token) {
                $this->codigo = self::SALIDA_BLOQUEO_PERDIDO;
                $this->informar('error', 'La fila del motor pertenece a otro proceso. Este proceso se detiene sin tocarla.');

                return;
            }
            if (! $this->candado->sigueSiendoMio()) {
                if (! $this->candado->adquirir()) {
                    $this->codigo = self::SALIDA_BLOQUEO_PERDIDO;
                    $this->informar('error', 'Se perdió el bloqueo del motor y lo tiene otro proceso. Este proceso se detiene.');

                    return;
                }
                $this->informar('warn', 'La conexión se había reiniciado: se volvió a tomar el bloqueo del motor.');
            }

            if (in_array($m->estado, ['deteniendo', 'detenida'], true)) {
                $this->finalizar('detenida', $m->motivo_detencion ?: 'Detenido a pedido');

                return;
            }
            if ($m->estado === 'error') {
                $this->informar('error', 'El estado del motor pasó a «error». Se detiene.');

                return;
            }
            if ($m->estado === 'iniciando') {
                SimulacionMotor::query()->whereKey($m->id)->where('token', $this->token)->update(['estado' => 'corriendo']);
                $m->estado = 'corriendo';
            }

            $ahora = $this->tiempos->ejecucionMs();
            // Reloj virtual: avanza con el tiempo REAL medido por el reloj monótono de este
            // proceso (no con la hora de Windows) × la velocidad. En pausa no corre. Si el
            // equipo estuvo suspendido, el salto se limita (no se «recupera» ese tiempo).
            if ($m->estado === 'corriendo') {
                $delta = min($ahora - $ultimoTick, max(10000, 2 * (int) ($this->intervaloForzado ?? $m->intervalo_ms)));
                if ($delta >= 200) {
                    RelojVirtual::tick($delta);
                    $ultimoTick = $ahora;
                }
            } else {
                $ultimoTick = $ahora;
            }
            if ($m->estado === 'corriendo' && $ahora >= $proximoCiclo) {
                $paso = PasoSimulacion::ejecutar($this->token);
                foreach ($paso['ciclos'] as $r) {
                    $ciclos++;
                    $this->informar($r['resultado'] === 'fallido' ? 'error' : 'info', sprintf('Ciclo %d: %s%s (%d ms) · hora virtual %s%s', $r['numero'], $r['resultado'],
                        $r['operacion'] ? ' — '.$r['operacion'] : '', $r['duracion_ms'], $r['instante'] ?: '—', $r['error'] ? ' — '.mb_substr($r['error'], 0, 200) : ''));
                }
                if ($paso['vencimientos'] > 0) {
                    $this->informar('info', "Vencimientos procesados: {$paso['vencimientos']}");
                }
                if (! empty($paso['punto'])) {
                    $this->informar('info', 'Punto de control: '.$paso['punto']);
                }
                $proximoCiclo = $this->tiempos->ejecucionMs() + max(50, (int) ($this->intervaloForzado ?? $m->intervalo_ms));
                $despues = SimulacionMotor::actual();
                if ($despues->fallos_consecutivos >= $maxFallos) {
                    $this->finalizar('error', "Se detuvo tras {$despues->fallos_consecutivos} fallos seguidos. Último: ".mb_substr((string) $despues->ultimo_error, 0, 150));
                    $this->codigo = self::SALIDA_ERROR;

                    return;
                }
                if ($this->maxCiclos > 0 && $ciclos >= $this->maxCiclos) {
                    $this->finalizar('detenida', "Completó los {$this->maxCiclos} ciclos pedidos");

                    return;
                }
                $this->latir();
                $proximoLatido = $this->tiempos->ejecucionMs() + $latidoMs;
                gc_collect_cycles();
            } elseif ($ahora >= $proximoLatido) {
                $this->latir();
                $proximoLatido = $ahora + $latidoMs;
            }

            $limite = $m->estado === 'corriendo' ? min($proximoCiclo, $proximoLatido) : $proximoLatido;
            usleep(1000 * max(50, min(1000, $limite - $this->tiempos->ejecucionMs())));
        }
    }

    /** Hora actual con milisegundos (las actualizaciones directas no pasan por el modelo). */
    private static function ahora(): string
    {
        return RelojNegocio::realTexto();
    }

    private function latir(): void
    {
        SimulacionMotor::query()->where('token', $this->token)->update(['latido_at' => self::ahora(), 'memoria_kb' => (int) (memory_get_usage(true) / 1024)]);
    }

    /** Termina este motor dejando constancia (solo si la fila sigue siendo suya). */
    private function finalizar(string $estado, string $motivo, ?string $error = null): void
    {
        $cambios = ['estado' => $estado, 'token' => null, 'pid' => null, 'detenido_at' => self::ahora(), 'latido_at' => self::ahora(), 'motivo_detencion' => mb_substr($motivo, 0, 200)];
        if ($error !== null) {
            $cambios += ['ultimo_error' => $error, 'ultimo_error_at' => self::ahora()];
        }
        $propia = SimulacionMotor::query()->where('token', $this->token)->update($cambios) === 1;
        if ($propia) {
            RegistroEventos::motor($estado === 'error' ? 'El motor se detuvo por un error' : 'Motor detenido', $motivo, $estado === 'error' ? 'error' : 'motor', $error);
        }
        $this->informar($estado === 'error' ? 'error' : 'info', ($estado === 'error' ? 'Motor detenido con error: ' : 'Motor detenido: ').$motivo);
    }

    /** Error que detiene el motor. Solo se escribe en la demo si se verificó que ES la demo. */
    private function fatal(string $mensaje, bool $demoConfiable): void
    {
        if ($demoConfiable) {
            try {
                $this->finalizar('error', 'Error: '.mb_substr($mensaje, 0, 180), $mensaje);

                return;
            } catch (Throwable $e) {
                $mensaje .= ' (no se pudo registrar en la base demo: '.mb_substr($e->getMessage(), 0, 150).')';
            }
        }
        $this->informar('error', 'Motor detenido con error (sin escribir en ninguna base): '.$mensaje);
    }

    private function informarTitular(): void
    {
        $m = SimulacionMotor::actual();
        $t = CandadoMotor::titular();
        $latido = $m->latido_at ? (int) floor($m->latido_at->diffInMilliseconds(RelojNegocio::real()) / 1000).' s' : 'nunca';
        $texto = "Ya hay un motor activo en esta base demo: PID {$m->pid} en {$m->host}, estado «{$m->estado}», último latido hace {$latido}";
        if ($t !== null) {
            $texto .= " (sesión de base de datos {$t['sesion']}, «{$t['aplicacion']}», conectada desde {$t['desde']})";
        }
        $texto .= '. No se inicia otro motor.';
        $vencido = $m->latido_at === null || $m->latido_at->diffInMilliseconds(RelojNegocio::real()) > SupervisorMotor::umbralSinRespuestaMs($m->intervalo_ms);
        if ($vencido) {
            $texto .= ' Su latido está vencido: si el proceso está colgado, recuperalo con «php artisan simulacion:control recuperar».';
        }
        $this->informar('warn', $texto);
    }

    private function salir(int $codigo, string $nivel, string $mensaje): int
    {
        $this->codigo = $codigo;
        $this->informar($nivel, $mensaje);

        return $codigo;
    }

    private function informar(string $nivel, string $mensaje): void
    {
        ($this->salida)($nivel, $mensaje);
        $contexto = ['pid' => getmypid()];
        match ($nivel) {
            'error' => $this->registro->error($mensaje, $contexto),
            'warn' => $this->registro->warning($mensaje, $contexto),
            default => $this->registro->info($mensaje, $contexto),
        };
    }

    /** Ctrl+C en la consola: termina el ciclo en curso y se detiene limpio. */
    private function escucharInterrupciones(): void
    {
        try {
            if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_set_ctrl_handler') && PHP_SAPI === 'cli') {
                sapi_windows_set_ctrl_handler(function () {
                    $this->interrumpido = true;
                });
            } elseif (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
                foreach ([SIGINT, SIGTERM] as $senal) {
                    pcntl_signal($senal, function () {
                        $this->interrumpido = true;
                    });
                }
            }
        } catch (Throwable) {
            // Sin consola (proceso oculto): se detiene desde el panel o con simulacion:control detener.
        }
    }

    private function dejarDeEscuchar(): void
    {
        try {
            if (PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_set_ctrl_handler') && PHP_SAPI === 'cli') {
                sapi_windows_set_ctrl_handler(null, false);
            }
        } catch (Throwable) {
        }
    }
}
