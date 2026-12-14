<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene las imputaciones de pagos a compras de proveedores (caja, etapa C)? En una base sin
 * migrar las compras y los pagos funcionan como antes, sin el vínculo entre ellos.
 */
final class EtapaCCompras
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('proveedor_imputaciones');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
