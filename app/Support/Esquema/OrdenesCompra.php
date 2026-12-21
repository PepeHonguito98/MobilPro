<?php

namespace App\Support\Esquema;

use App\Support\Demo\ModoDemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** ¿La base en uso tiene las órdenes de compra (la listita)? Migración 2027_01_10. */
final class OrdenesCompra
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('ordenes_compra');
    }

    /** ¿Tiene la lista de compras (pedidos de clientes en la lista y medio de pago al tomarla)? Migración 2027_01_11. */
    public static function listaCompras(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = 'lista|'.$conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= self::migrada($conexion) && DB::connection($conexion)->getSchemaBuilder()->hasColumn('ordenes_compra', 'medio');
    }

    /** ¿Los proveedores tienen su categoría (local o importador)? Migración 2027_01_12. */
    public static function categoriaProveedores(): bool
    {
        $conexion = DB::getDefaultConnection();
        $clave = 'categoria|'.$conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasColumn('proveedores', 'categoria');
    }

    /** ¿Las notificaciones pueden apuntar a una orden de compra? Migración 2027_01_13. */
    public static function notificacionesCompras(): bool
    {
        $conexion = DB::getDefaultConnection();
        $clave = 'notificaciones|'.$conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasColumn('notificaciones', 'orden_compra_id');
    }

    /** ¿Los usuarios (siempre en la base real) tienen su WhatsApp? */
    public static function whatsappUsuarios(): bool
    {
        $real = ModoDemo::conexionReal();
        $clave = 'whatsapp|'.$real.'|'.DB::connection($real)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($real)->getSchemaBuilder()->hasColumn('users', 'whatsapp');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages(['orden_compra' => 'Esta base todavía no tiene las órdenes de compra: falta aplicar la migración.']);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
