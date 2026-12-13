<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene la consolidación contable (plan maestro económico, etapa 0):
 * diario y línea de negocio en los asientos y la fecha de inicio? La migración se aplica base
 * por base; en una base sin migrar todo funciona como antes y estas funciones no se usan.
 */
final class Etapa0Contable
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('contabilidad_inicio');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
