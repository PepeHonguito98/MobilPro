<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/** ¿La base en uso tiene la ficha del proveedor (dirección, notas y contactos)? Migración 2027_01_09. */
final class ProveedorFicha
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('proveedor_contactos');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
