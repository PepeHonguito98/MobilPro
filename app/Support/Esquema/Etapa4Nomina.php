<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene el costo laboral de gestión (plan maestro económico, etapa 4)? La migración
 * se aplica base por base; en una base sin migrar todo funciona como antes.
 */
final class Etapa4Nomina
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('costos_laborales');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
