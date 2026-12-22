<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** ¿La base en uso tiene la lista de precios de reparaciones (O4)? Migración 2027_01_15. */
final class PreciosReparacion
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(): bool
    {
        $conexion = DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('precios_reparacion');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages(['precio' => 'Esta base todavía no tiene la lista de precios de reparaciones: falta aplicar la migración.']);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
