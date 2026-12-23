<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene la migración 2027_01_22_100000 (precios de la competencia)? Sin ella la página
 * avisa que falta la actualización.
 */
final class PreciosCompetencia
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('precios_competencia');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
