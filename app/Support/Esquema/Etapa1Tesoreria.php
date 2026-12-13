<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene la tesorería (plan maestro económico, etapa 1): cuentas financieras,
 * acreditaciones, socios, extractos y cierres de caja? La migración se aplica base por base;
 * en una base sin migrar todo funciona como antes.
 */
final class Etapa1Tesoreria
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('cuentas_financieras');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
