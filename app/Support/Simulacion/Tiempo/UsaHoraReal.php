<?php

namespace App\Support\Simulacion\Tiempo;

use Illuminate\Support\Carbon;

/**
 * Para los modelos técnicos del simulador (ciclos, eventos, motor, reloj, corridas,
 * puntos de control): sus created_at/updated_at son hora REAL aunque se escriban en
 * medio de una operación simulada con la hora virtual congelada.
 */
trait UsaHoraReal
{
    public function freshTimestamp(): Carbon
    {
        return RelojNegocio::real();
    }
}
