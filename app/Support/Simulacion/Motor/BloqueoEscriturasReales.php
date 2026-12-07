<?php

namespace App\Support\Simulacion\Motor;

use App\Support\Demo\ModoDemo;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Segunda barrera (etapa R0): mientras se ejecuta un ciclo de simulación, la conexión
 * real queda en solo lectura. Si cualquier código (un servicio, un observador, un
 * listener) intenta escribir en la base real, la consulta se rechaza ANTES de ejecutarse
 * y el motor se detiene: la operación entera del ciclo se deshace.
 *
 * Las lecturas siguen permitidas (usuarios, roles y permisos viven en la base real).
 */
final class BloqueoEscriturasReales
{
    private static bool $activo = false;

    /** Conexiones (objetos) que ya tienen el control registrado. */
    private static array $registradas = [];

    /**
     * @template T
     *
     * @param  callable(): T  $accion
     * @return T
     */
    public static function durante(callable $accion): mixed
    {
        self::registrar();
        $anterior = self::$activo;
        self::$activo = true;
        try {
            return $accion();
        } finally {
            self::$activo = $anterior;
        }
    }

    public static function activo(): bool
    {
        return self::$activo;
    }

    private static function registrar(): void
    {
        $real = DB::connection(ModoDemo::conexionReal());
        $id = spl_object_id($real);
        if (isset(self::$registradas[$id])) {
            return;
        }
        self::$registradas[$id] = true;
        $real->beforeExecuting(Closure::fromCallable([self::class, 'controlar']));
    }

    /** @throws AislamientoViolado */
    public static function controlar(string $consulta, array $parametros, ?Connection $conexion = null): void
    {
        if (! self::$activo) {
            return;
        }
        if (! preg_match('/^\s*(select|show|explain)\b/i', $consulta)) {
            throw new AislamientoViolado('Se bloqueó una escritura en la base real durante un ciclo de simulación: '.mb_substr(preg_replace('/\s+/', ' ', $consulta), 0, 120), true);
        }
    }
}
