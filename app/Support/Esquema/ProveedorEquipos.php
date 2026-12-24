<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene la migración 2027_01_24_100000 (proveedor de cada equipo a la venta)? Sin ella el formulario
 * no muestra el proveedor y no se guarda.
 */
final class ProveedorEquipos
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasColumn('equipos_venta', 'proveedor_id');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
