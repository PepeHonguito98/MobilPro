<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene la migración 2027_01_20_100000 (propuestas de Clini)? Sin ella Clini consulta, pero no ofrece
 * las herramientas que proponen cambios.
 */
final class CliniPropuestas
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('clini_propuestas');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
