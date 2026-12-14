<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene las divisas y su historial de valores (2026_12_29_130000)? Sin la migración, la página avisa
 * y no deja cargar nada.
 */
final class Divisas
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('divisa_cotizaciones');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
