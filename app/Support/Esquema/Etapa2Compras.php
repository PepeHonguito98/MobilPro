<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene los gastos recurrentes (plan maestro económico, etapa 2)? La migración
 * se aplica base por base; en una base sin migrar todo funciona como antes.
 */
final class Etapa2Compras
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('gastos_recurrentes');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
