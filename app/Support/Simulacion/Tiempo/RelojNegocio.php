<?php

namespace App\Support\Simulacion\Tiempo;

use App\Models\SimulacionReloj;
use App\Support\Demo\ModoDemo;
use Carbon\Carbon as CarbonBase;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Hora de negocio (etapa R1): la abstracción central que decide qué hora usa una operación.
 *
 * - Fuera de la simulación (MobilPro real, el panel, el propio motor): la hora REAL.
 * - Dentro de una operación simulada (congelar): la hora VIRTUAL del reloj de la corrida.
 *   Mientras dura la operación, now() / Carbon::now() devuelven ese instante, así los
 *   servicios de negocio existentes (órdenes, ventas, stock, caja, cuenta corriente,
 *   actividad) fechan todo en tiempo virtual sin duplicar su lógica ni tocar su código.
 *   Al terminar (también si falla) se restaura la hora anterior.
 *
 * real() nunca depende de la hora congelada: la usan los registros técnicos (ciclos,
 * latidos, eventos de motor) aunque se llamen en medio de una operación simulada.
 */
final class RelojNegocio
{
    private static ?CarbonImmutable $virtual = null;

    /** Hora real del servidor (ignora cualquier hora congelada). */
    public static function real(): Carbon
    {
        return Carbon::instance(new DateTimeImmutable('now', new DateTimeZone((string) config('app.timezone', 'UTC'))));
    }

    /** Hora real formateada con milisegundos, para actualizaciones directas. */
    public static function realTexto(): string
    {
        return self::real()->format('Y-m-d H:i:s.v');
    }

    public static function enSimulacion(): bool
    {
        return self::$virtual !== null;
    }

    /**
     * Hora operativa (correcciones funcionales, integración con R1) para registros del taller
     * como la toma de una orden y el reloj de trabajo:
     * - dentro de una operación simulada: la hora virtual congelada;
     * - con el usuario trabajando sobre la base demo y una corrida activa: el instante del
     *   reloj virtual de esa corrida (las órdenes simuladas no mezclan relojes);
     * - en MobilPro real: now() (la hora real; respeta Carbon::setTestNow en las pruebas).
     */
    public static function operativo(): Carbon
    {
        if (self::$virtual !== null) {
            return Carbon::instance(self::$virtual);
        }
        // Sin la tabla del reloj (base demo sin migrar) se usa la hora real. Se pregunta al
        // esquema en lugar de capturar el error: en PostgreSQL una consulta fallida anula la
        // transacción en curso.
        $corrida = self::instanteCorrida();

        // now() puede devolver CarbonImmutable (fechas inmutables o dentro de congelar()): se
        // normaliza al tipo declarado.
        return Carbon::instance($corrida ?? now());
    }

    /** ¿La hora operativa es virtual (operación simulada o corrida activa en la base demo)? */
    public static function operativoVirtual(): bool
    {
        return self::$virtual !== null || self::instanteCorrida() !== null;
    }

    /** Instante del reloj virtual de la corrida activa, si se trabaja sobre la base demo. */
    private static function instanteCorrida(): ?\DateTimeInterface
    {
        if (config('simulacion.personas') && ModoDemo::activo() && Schema::hasTable('simulacion_reloj')) {
            $reloj = SimulacionReloj::query()->first();
            if ($reloj?->instante !== null && $reloj->corrida_id !== null) {
                return $reloj->instante;
            }
        }

        return null;
    }

    /** La hora de negocio vigente: virtual dentro de una operación simulada, real fuera. */
    public static function ahora(): Carbon
    {
        return self::$virtual !== null ? Carbon::instance(self::$virtual) : self::real();
    }

    /**
     * Ejecuta una operación simulada con la hora de negocio fijada en $instante.
     *
     * @template T
     *
     * @param  callable(): T  $operacion
     * @return T
     */
    public static function congelar(CarbonInterface $instante, callable $operacion): mixed
    {
        $fijo = CarbonImmutable::instance($instante)->utc();
        $anteriorVirtual = self::$virtual;
        $anterior = CarbonBase::getTestNow();
        $anteriorInmutable = CarbonImmutable::getTestNow();
        self::$virtual = $fijo;
        CarbonBase::setTestNow($fijo);
        CarbonImmutable::setTestNow($fijo);
        try {
            // Defensa: si algo impidiera fijar la hora, la operación NO corre con la real.
            if (abs(now()->getTimestamp() - $fijo->getTimestamp()) > 1) {
                throw new RuntimeException('No se pudo fijar la hora virtual de la operación simulada.');
            }

            return $operacion();
        } finally {
            self::$virtual = $anteriorVirtual;
            CarbonBase::setTestNow($anterior);
            CarbonImmutable::setTestNow($anteriorInmutable);
        }
    }
}
