<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene el alias y el CBU de las cuentas financieras (2026_12_29_100000) y su titular
 * (2026_12_29_110000)? En una base sin migrar las cuentas funcionan como antes, sin esos datos.
 */
final class CuentasAliasCbu
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= Etapa1Tesoreria::migrada($conexion)
            && DB::connection($conexion)->getSchemaBuilder()->hasColumn('cuentas_financieras', 'cbu');
    }

    /** ¿Tiene también el titular de la cuenta (2026_12_29_110000)? */
    public static function conTitular(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = 'titular|'.$conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= self::migrada($conexion)
            && DB::connection($conexion)->getSchemaBuilder()->hasColumn('cuentas_financieras', 'titular');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
