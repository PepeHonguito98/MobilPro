<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso tiene la migración 2027_01_21_100000 (pedidos a importadores)? Sin ella la página
 * avisa que falta la actualización.
 */
final class PedidosImportador
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('pedidos_importador');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
