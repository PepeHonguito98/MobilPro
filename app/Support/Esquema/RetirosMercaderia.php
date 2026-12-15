<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso permite rendir un retiro de caja con mercadería que entra al inventario? La migración se aplica base
 * por base; sin ella la rendición sigue siendo solo devolución o gasto.
 */
final class RetirosMercaderia
{
    /** @var array<string, bool> */
    private static array $cache = [];

    /** @var array<string, bool> */
    private static array $cacheProveedor = [];

    /** @var array<string, bool> */
    private static array $cacheCuenta = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= EtapaBCaja::migrada($conexion)
            && DB::connection($conexion)->getSchemaBuilder()->hasColumn('retiro_rendiciones', 'revierte_id');
    }

    /** ¿La compra con el retiro guarda el proveedor? (migración 2026_12_29_180000) */
    public static function conProveedor(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cacheProveedor[$clave] ??= self::migrada($conexion)
            && DB::connection($conexion)->getSchemaBuilder()->hasColumn('retiro_rendiciones', 'proveedor_id');
    }

    /** ¿La compra con proveedor queda también en la cuenta del proveedor? (migración 2026_12_29_190000) */
    public static function conCuentaProveedor(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cacheCuenta[$clave] ??= self::conProveedor($conexion)
            && DB::connection($conexion)->getSchemaBuilder()->hasColumn('retiro_rendiciones', 'proveedor_pago_id');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
        self::$cacheProveedor = [];
        self::$cacheCuenta = [];
    }
}
