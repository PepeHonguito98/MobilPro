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

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= EtapaBCaja::migrada($conexion)
            && DB::connection($conexion)->getSchemaBuilder()->hasColumn('retiro_rendiciones', 'revierte_id');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
