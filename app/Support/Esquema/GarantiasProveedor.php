<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** ¿La base en uso tiene los repuestos devueltos al proveedor por garantía (D2)? Migración 2027_01_16. */
final class GarantiasProveedor
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(): bool
    {
        $conexion = DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('garantias_proveedor');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages(['garantia' => 'Esta base todavía no tiene las garantías con proveedores: falta aplicar la migración.']);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
