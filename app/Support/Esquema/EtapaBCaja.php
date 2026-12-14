<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene las jornadas de caja y los retiros del personal (caja, etapa B)? La migración
 * se aplica base por base; en una base sin migrar todo funciona como antes (sin apertura, cierre
 * por jornada ni bloqueo).
 */
final class EtapaBCaja
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('jornadas_caja');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
