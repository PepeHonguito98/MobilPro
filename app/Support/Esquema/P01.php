<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ¿La base en uso tiene la migración de P01 (checklist opcional del técnico)? En una base sin
 * migrar el checklist queda oculto y todo lo demás de P01 funciona igual.
 */
final class P01
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('orden_checklist_tecnico');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages([
                'migracion' => 'El checklist del técnico necesita la actualización de la base de datos (P01), que todavía no se aplicó en esta base.',
            ]);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
