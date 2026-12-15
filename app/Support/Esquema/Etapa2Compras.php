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

    /** ¿La plantilla guarda la cuenta y el importe habitual en divisa (2026_12_29_210000)? */
    public static function conDivisa(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = 'divisa|'.$conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= self::migrada($conexion) && DB::connection($conexion)->getSchemaBuilder()->hasColumn('gastos_recurrentes', 'importe_moneda');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
