<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene el color de las cuentas financieras (2026_12_29_160000)? Sin la migración las cuentas usan
 * los colores de la paleta según su orden.
 */
final class CuentasColor
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasColumn('cuentas_financieras', 'color');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
