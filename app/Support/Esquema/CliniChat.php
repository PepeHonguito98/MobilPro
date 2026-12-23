<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene la migración 2027_01_19_100000 (chat de Clini)? Sin ella el chat avisa que falta la
 * actualización y no se muestra el botón.
 */
final class CliniChat
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('clini_mensajes');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
