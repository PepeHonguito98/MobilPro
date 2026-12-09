<?php

namespace App\Support\Esquema;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ¿La base en uso tiene la migración de P01 v3 (2026_12_18_100000: tipo de equipo en el catálogo,
 * mensajes al cliente y trabajo informado)? Sin ella la ficha no muestra mensajes, el buscador
 * infiere el tipo solo por el nombre y el resto funciona como antes.
 */
final class P01v3
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('orden_mensajes_cliente');
    }

    public static function exigir(): void
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages([
                'migracion' => 'Los mensajes al cliente necesitan la actualización de la base de datos (P01 v3), que todavía no se aplicó en esta base.',
            ]);
        }
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }
}
