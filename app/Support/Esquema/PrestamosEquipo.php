<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** ¿La base en uso tiene los préstamos de equipos (O3)? Migración 2027_01_17. */
final class PrestamosEquipo
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(): bool
    {
        $conexion = DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('prestamos_equipo');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages(['equipo_venta_id' => 'Esta base todavía no tiene los préstamos de equipos: falta aplicar la migración.']);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
