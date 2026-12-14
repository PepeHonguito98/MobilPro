<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;

/**
 * ¿La base en uso registra si cada transferencia cobrada ya llegó o llega más tarde (2026_12_29_120000)? En una base
 * sin migrar no se pide la elección y los cobros funcionan como antes.
 */
final class TransferenciasConfirmacion
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('transferencias_confirmacion');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
