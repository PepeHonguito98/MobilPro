<?php

namespace App\Support\Finanzas;

use App\Support\Clientes\Dinero;
use Carbon\CarbonInterface;

/**
 * Horas que abre el local, para estimar lo que cuesta cada persona (decisión del propietario, diciembre de 2026): lunes a
 * viernes ocho horas, sábados cinco. El mes cuenta sus días reales; no descuenta feriados.
 */
final class JornadaLaboral
{
    public const HORAS_DIA = 8;

    public const HORAS_SABADO = 5;

    public const HORAS_SEMANA = 5 * self::HORAS_DIA + self::HORAS_SABADO;

    public static function horasDelMes(CarbonInterface $mes): int
    {
        $horas = 0;
        for ($d = $mes->copy()->startOfMonth(), $n = $mes->daysInMonth; $n > 0; $n--, $d = $d->addDay()) {
            $horas += match (true) {
                $d->isSunday() => 0,
                $d->isSaturday() => self::HORAS_SABADO,
                default => self::HORAS_DIA,
            };
        }

        return $horas;
    }

    /**
     * Costo por jornada, semana y mes. Empleado: por su precio por hora. Socio: por su sueldo mensual, repartido en las
     * horas del mes. Null si no tiene cargado el valor.
     *
     * @return array{jornada: string, semana: string, mes: string}|null
     */
    public static function costos(string $tipo, ?string $precioHora, ?string $sueldo, CarbonInterface $mes): ?array
    {
        $delMes = (string) self::horasDelMes($mes);
        if ($tipo === 'socio') {
            return $sueldo === null ? null : [
                'jornada' => Dinero::prorratear($sueldo, (string) self::HORAS_DIA, $delMes),
                'semana' => Dinero::prorratear($sueldo, (string) self::HORAS_SEMANA, $delMes),
                'mes' => $sueldo,
            ];
        }

        return $precioHora === null ? null : [
            'jornada' => Dinero::multiplicar((string) self::HORAS_DIA, $precioHora),
            'semana' => Dinero::multiplicar((string) self::HORAS_SEMANA, $precioHora),
            'mes' => Dinero::multiplicar($delMes, $precioHora),
        ];
    }
}
