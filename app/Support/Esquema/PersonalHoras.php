<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ¿La base en uso tiene la migración 2026_12_31_100000 (sueldos y horas del personal, plata de los socios y apartado de
 * módulos con dinero)? Sin ella Personal y Módulos trabajan como antes.
 */
final class PersonalHoras
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        // La última tabla que crea la migración: si está, está todo.
        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('personal_horas');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages([
                'migracion' => 'Esta función necesita la actualización de la base de datos (horas del personal), que todavía no se aplicó en esta base.',
            ]);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
