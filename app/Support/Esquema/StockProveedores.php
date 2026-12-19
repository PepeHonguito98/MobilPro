<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene el stock y los precios por proveedor? En una base sin migrar el stock es uno solo por
 * artículo y el precio es el del artículo, como antes.
 */
final class StockProveedores
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('stock_proveedor');
    }

    /** ¿Los renglones de Clini guardan el precio de venta? (migración 2027_01_07). */
    public static function cliniConPrecio(): bool
    {
        $clave = 'clini|'.DB::getDefaultConnection().'|'.DB::connection()->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection()->getSchemaBuilder()->hasColumn('clini_renglones', 'precio_venta');
    }

    /** ¿Los artículos de un pedido guardan el proveedor elegido? (migración 2027_01_08). */
    public static function pedidosConProveedor(): bool
    {
        $clave = 'pedidos|'.DB::getDefaultConnection().'|'.DB::connection()->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection()->getSchemaBuilder()->hasColumn('pedido_items', 'proveedor_id');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
