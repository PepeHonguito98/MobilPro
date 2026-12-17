<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ¿La base en uso tiene la migración 2026_12_30_100000 (pausas, riesgo de apagado, cliente informado, plata apartada
 * por módulo y faltantes)? Sin ella esas funciones no se ofrecen y el resto trabaja como antes.
 */
final class MejorasOrdenes
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        // La última tabla que crea la migración: si está, está todo.
        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('faltantes');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages([
                'migracion' => 'Esta función necesita la actualización de la base de datos (mejoras de órdenes), que todavía no se aplicó en esta base.',
            ]);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
