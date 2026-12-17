<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ¿La base en uso tiene la migración 2027_01_02_100000 (cargas de stock leídas por Clini)? Sin ella la sección avisa
 * que falta la actualización y el resto trabaja como antes.
 */
final class Clini
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        // La última tabla que crea la migración: si está, está todo.
        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('clini_renglones');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages([
                'migracion' => 'Esta función necesita la actualización de la base de datos (Clini), que todavía no se aplicó en esta base.',
            ]);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
