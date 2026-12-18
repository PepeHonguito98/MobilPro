<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/** ¿La base en uso tiene los códigos de caja (2027_01_03_100000)? Sin la migración, el inventario sigue sin ellos. */
final class CodigosCaja
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasColumn('articulos_inventario', 'codigo_caja');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
