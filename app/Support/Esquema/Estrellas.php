<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/** ¿La base en uso tiene las estrellas del taller (2027_01_05_100000)? Sin la migración, el taller sigue sin estrellas. */
final class Estrellas
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('orden_estrellas');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
