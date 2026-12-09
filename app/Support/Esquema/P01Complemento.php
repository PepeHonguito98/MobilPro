<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene la migración del complemento de P01 (2026_12_19_100000: categorías del
 * inventario, línea «Otro» en ventas y proveedor del repuesto)? Sin ella todo funciona como antes:
 * no hay filtro ni selector de categoría, la venta no ofrece «Otro» y el repuesto no guarda proveedor.
 */
final class P01Complemento
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasColumn('orden_repuestos', 'proveedor_id');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
