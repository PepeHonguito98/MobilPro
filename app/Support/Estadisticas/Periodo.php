<?php

namespace App\Support\Estadisticas;

use App\Support\Clientes\CuentaCorriente;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Período elegido en una pantalla de estadísticas o informes (etapas 17E y 19F): fechas
 * «AAAA-MM-DD» en hora de Argentina. Por defecto, el mes en curso. Como máximo 3 años,
 * para que una consulta no recorra la base entera por error.
 */
final class Periodo
{
    public const MAX_DIAS = 1100;

    /** @return array{0: Carbon, 1: Carbon} */
    public static function desdeRequest(Request $request, ?Carbon $porDefecto = null): array
    {
        $hoy = RelojNegocio::operativo()->setTimezone(CuentaCorriente::ZONA)->startOfDay(); // S9: hora virtual durante una corrida
        $desde = self::fecha($request->query('desde')) ?? ($porDefecto ?? $hoy->copy()->startOfMonth());
        $hasta = self::fecha($request->query('hasta')) ?? $hoy->copy();
        if ($desde->gt($hasta)) {
            [$desde, $hasta] = [$hasta, $desde];
        }
        if ($desde->diffInDays($hasta) > self::MAX_DIAS) {
            $desde = $hasta->copy()->subDays(self::MAX_DIAS);
        }

        return [$desde, $hasta];
    }

    public static function fecha(mixed $valor): ?Carbon
    {
        if (! is_string($valor) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', $valor, CuentaCorriente::ZONA)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /** Variación porcentual (null si el anterior es cero). */
    public static function variacion(float $actual, float $anterior): ?float
    {
        return $anterior == 0.0 ? null : round(($actual - $anterior) / abs($anterior) * 100, 1);
    }
}
