<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** ¿La base en uso tiene la cuenta preferida por categoría para cobrar? Migración 2027_01_18. */
final class CuentaPorCategoria
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(): bool
    {
        $conexion = DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('categoria_cuenta');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages(['categoria' => 'Esta base todavía no tiene las cuentas por categoría: falta aplicar la migración.']);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
