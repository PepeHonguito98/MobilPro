<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene moneda y gastos de los proveedores (2026_12_29_150000)? Sin la migración los costos
 * se ven como antes (sin conversión).
 */
final class ProveedoresMoneda
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('proveedor_gastos');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
