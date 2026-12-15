<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/** ¿La base en uso tiene las fotos de artículos (2026_12_29_220000)? Sin la migración, el inventario sigue sin fotos. */
final class ArticuloFotos
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('articulo_fotos');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
