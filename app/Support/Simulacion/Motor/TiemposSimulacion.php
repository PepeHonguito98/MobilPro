<?php

namespace App\Support\Simulacion\Motor;

use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Los tiempos del simulador, separados:
 *
 * - servidor(): la hora real del servidor (registros técnicos: ciclos, latidos, eventos de
 *   motor). Nunca depende de la hora virtual.
 * - ejecucionMs(): cuánto lleva corriendo el proceso del motor, con el reloj MONÓTONO
 *   (hrtime: no se altera si cambia la hora de Windows). De acá sale el tiempo real que
 *   hace avanzar el reloj virtual.
 * - negocio(): la hora virtual del reloj de la corrida (etapa R1). Las operaciones
 *   simuladas la usan a través de RelojNegocio::congelar().
 */
final class TiemposSimulacion
{
    private float $inicioMonotonico;

    public function __construct()
    {
        $this->inicioMonotonico = hrtime(true) / 1e6;
    }

    public static function servidor(): Carbon
    {
        return RelojNegocio::real();
    }

    public function ejecucionMs(): int
    {
        return (int) round(hrtime(true) / 1e6 - $this->inicioMonotonico);
    }

    public static function negocio(): ?CarbonImmutable
    {
        return RelojVirtual::instante();
    }
}
