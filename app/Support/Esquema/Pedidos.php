<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/** ¿La base en uso tiene los pedidos (2027_01_04_100000)? Sin la migración, Nueva venta sigue solo con ventas. */
final class Pedidos
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('pedido_items');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
