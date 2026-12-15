<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso admite dinero en divisas (2026_12_29_200000): cuentas en divisa, movimientos de caja y gastos en
 * divisa y la cuenta «Diferencia de cambio»? Sin la migración, todo sigue solo en pesos.
 */
final class DivisasDinero
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= Divisas::migrada($conexion) && Etapa1Tesoreria::migrada($conexion)
            && DB::connection($conexion)->getSchemaBuilder()->hasColumn('caja_movimientos', 'importe_libro');
    }

    /**
     * Solo el dinero en pesos (sin los movimientos en divisa) para el efectivo esperado, los saldos por medio y los totales
     * de Caja: ahí las divisas se informan aparte en su moneda. Los gráficos sí las convierten (Balances, Informes).
     *
     * @template T of \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     *
     * @param  T  $consulta
     * @return T
     */
    public static function soloPesos(mixed $consulta, string $prefijo = ''): mixed
    {
        return self::migrada() ? $consulta->whereNull($prefijo.'moneda') : $consulta;
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
