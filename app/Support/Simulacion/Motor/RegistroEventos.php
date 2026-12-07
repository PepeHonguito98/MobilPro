<?php

namespace App\Support\Simulacion\Motor;

use App\Models\SimulacionEstado;
use App\Models\SimulacionEvento;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Registro de eventos del simulador (etapas R0–R2). Cada evento queda asociado a su ciclo
 * y a su CORRIDA, con tipo (operacion | rechazo | error | motor | reloj | vencimiento |
 * calendario | corrida | punto), código estable para los resultados (venta.confirmada,
 * orden.recibida…), duración y error.
 *
 * «hora» es la hora de NEGOCIO (virtual) en la zona del reloj; created_at es la hora real.
 * Lo que se escribe dentro de la transacción de un ciclo se deshace junto con ella: un
 * evento nunca describe una operación que no quedó hecha.
 */
final class RegistroEventos
{
    private float $marca;

    /** Bloque 4 (R10): empleado virtual y tarea que producen los próximos eventos (espectador). */
    private ?int $empleadoVirtual = null;

    private ?int $tarea = null;

    public function __construct(private readonly ?int $cicloId, private readonly ?SimulacionEstado $estado = null, private readonly ?int $corridaId = null)
    {
        $this->marca = hrtime(true) / 1e6;
    }

    public function registrar(User|string $actor, string $rol, string $categoria, string $accion, ?string $entidad, ?string $referencia, ?string $resultado,
        ?Model $sujeto = null, string $tipo = 'operacion', ?string $error = null, ?string $detalle = null, ?string $codigo = null, ?CarbonInterface $instante = null): SimulacionEvento
    {
        $ahora = hrtime(true) / 1e6;
        $duracion = (int) round($ahora - $this->marca);
        $this->marca = $ahora;
        $reloj = SimulacionReloj::actual();

        return SimulacionEvento::query()->create([
            'ciclo_id' => $this->cicloId,
            'corrida_id' => $this->corridaId ?? $reloj->corrida_id,
            'tipo' => $tipo,
            'codigo' => $codigo,
            'hora' => self::horaNegocio($reloj, $instante),
            'actor' => $actor instanceof User ? $actor->name : $actor,
            'rol' => $rol,
            'categoria' => $categoria,
            'accion' => Str::limit($accion, 155),
            'entidad' => $entidad !== null ? Str::limit($entidad, 155) : null,
            'referencia' => $referencia,
            'resultado' => $resultado !== null ? Str::limit($resultado, 195) : null,
            'detalle' => $detalle,
            'duracion_ms' => $duracion,
            'error' => $error,
            'sujeto_type' => $sujeto?->getMorphClass(),
            'sujeto_id' => $sujeto?->getKey(),
        ] + ($this->tarea !== null ? ['empleado_virtual_id' => $this->empleadoVirtual, 'tarea_id' => $this->tarea] : []));
    }

    /**
     * Vincula los eventos siguientes con el empleado virtual y su tarea (o los desvincula con
     * null): así el espectador reconstruye la actividad sin adivinar por hora.
     */
    public function enTarea(?int $empleadoVirtual, ?int $tarea): void
    {
        $this->empleadoVirtual = $tarea === null ? null : $empleadoVirtual;
        $this->tarea = $tarea;
    }

    /** Evento del propio motor (inicio, pausa, detención, recuperación, error). */
    public static function motor(string $accion, ?string $resultado = null, string $tipo = 'motor', ?string $error = null, ?int $cicloId = null): SimulacionEvento
    {
        return (new self($cicloId))->registrar('Motor', 'sistema', 'sistema', $accion, null, null, $resultado, null, $tipo, $error, null, 'motor.'.$tipo);
    }

    /** Evento del sistema de simulación (reloj, calendario, corrida, punto de control). */
    public static function sistema(string $accion, ?string $resultado, string $tipo, string $codigo, ?CarbonInterface $instante = null, ?Model $sujeto = null,
        ?int $corridaId = null, ?string $detalle = null): SimulacionEvento
    {
        return (new self(null, null, $corridaId))->registrar('Sistema', 'sistema', 'sistema', $accion, null, null, $resultado, $sujeto, $tipo, null, $detalle, $codigo, $instante);
    }

    /**
     * Hora de negocio del evento, en la zona del reloj y sin zona (como el historial
     * anterior): la de la operación simulada en curso, la indicada, o la del reloj.
     */
    private static function horaNegocio(SimulacionReloj $reloj, ?CarbonInterface $instante): string
    {
        $zona = $reloj->zona ?: CuentaCorriente::ZONA;
        $t = $instante !== null ? CarbonImmutable::instance($instante)
            : (RelojNegocio::enSimulacion() ? CarbonImmutable::instance(RelojNegocio::ahora())
                : ($reloj->instante ? CarbonImmutable::instance($reloj->instante) : CarbonImmutable::instance(RelojNegocio::real())));

        return $t->setTimezone($zona)->format('Y-m-d H:i:s');
    }
}
