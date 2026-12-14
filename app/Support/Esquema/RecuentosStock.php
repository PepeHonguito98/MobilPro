<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene los recuentos de stock (2026_12_29_140000)? Sin la migración no se ofrece
 * el recuento y las ventas no piden conteo.
 */
final class RecuentosStock
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('recuento_stock_items');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
