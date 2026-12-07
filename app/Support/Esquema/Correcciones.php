<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ¿La base de la conexión vigente ya tiene la migración de correcciones funcionales?
 *
 * La migración 2026_12_11_100000 se aplica primero en la demo y las copias; la base real
 * solo con autorización. Mientras tanto, las pantallas que leen las tablas nuevas siguen
 * funcionando (sin los datos nuevos) y las operaciones que las necesitan avisan en lugar de
 * fallar con un error de base. Se recuerda por conexión durante la petición.
 */
final class Correcciones
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('orden_controles_calidad');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages([
                'migracion' => 'Esta función necesita la actualización de la base de datos (correcciones funcionales), que todavía no se aplicó.',
            ]);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
