<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** ¿La base en uso tiene la lista de precios de reparaciones (O4)? Migración 2027_01_15. */
final class PreciosReparacion
{
    /** @var array<string, bool> */
    private static array $cache = [];

    /** @var array<string, bool> */
    private static array $manoObra = [];

    public static function migrada(): bool
    {
        $conexion = DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('precios_reparacion');
    }

    /** ¿Tiene además la mano de obra (columna «concepto», migración 2027_01_25)? */
    public static function conManoObra(): bool
    {
        $conexion = DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$manoObra[$clave] ??= self::migrada() && DB::connection($conexion)->getSchemaBuilder()->hasColumn('precios_reparacion', 'concepto');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages(['precio' => 'Esta base todavía no tiene la lista de precios de reparaciones: falta aplicar la migración.']);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
        self::$manoObra = [];
    }
}
