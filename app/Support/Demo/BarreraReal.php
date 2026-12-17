<?php

namespace App\Support\Demo;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use WeakMap;

/**
 * Barrera de las bases DEMO y PRUEBA: mientras se atiende un pedido en una de ellas, cualquier escritura en
 * la base real se rechaza ANTES de ejecutarse. Solo pasan las tablas técnicas de la cuenta
 * (sesión, caché, presencia) y la auditoría, que viven siempre en la real. Las lecturas
 * siguen permitidas: usuarios, roles y ajustes se leen de ahí.
 */
final class BarreraReal
{
    private const TABLAS_PERMITIDAS = ['sessions', 'cache', 'cache_locks', 'usuario_presencias'];

    private static bool $activa = false;

    /** @var WeakMap<Connection, true>|null */
    private static ?WeakMap $registradas = null;

    /**
     * @template T
     *
     * @param  callable(): T  $accion
     * @return T
     */
    public static function durante(callable $accion): mixed
    {
        self::registrar();
        $anterior = self::$activa;
        self::$activa = true;
        try {
            return $accion();
        } finally {
            self::$activa = $anterior;
        }
    }

    /**
     * Excepción puntual: preferencias personales de la cuenta (qué columnas o cuántas filas ve).
     *
     * @template T
     *
     * @param  callable(): T  $accion
     * @return T
     */
    public static function salvo(callable $accion): mixed
    {
        $anterior = self::$activa;
        self::$activa = false;
        try {
            return $accion();
        } finally {
            self::$activa = $anterior;
        }
    }

    private static function registrar(): void
    {
        self::$registradas ??= new WeakMap;
        $real = DB::connection(ModoDemo::conexionReal());
        if (isset(self::$registradas[$real])) {
            return;
        }
        self::$registradas[$real] = true;
        $real->beforeExecuting(Closure::fromCallable([self::class, 'controlar']));
    }

    /** @throws EscrituraBloqueada */
    public static function controlar(string $consulta): void
    {
        if (! self::$activa || self::permitida($consulta)) {
            return;
        }
        throw new EscrituraBloqueada('Escritura en la base real bloqueada en una base de prueba.');
    }

    /** Lectura, o escritura en una tabla técnica. Lo que no se reconoce no se permite. */
    public static function permitida(string $consulta): bool
    {
        if (preg_match('/;\s*\S/', $consulta)) {
            return false; // varias sentencias juntas
        }
        if (preg_match('/^\s*(select|show|explain(?!\s+(\(|analyze))|pragma)\b/i', $consulta)) {
            return true;
        }

        if (preg_match('/^\s*insert\s+into\s+"?auditoria"?[\s(]/i', $consulta)) {
            return true; // solo se agrega
        }

        return preg_match('/^\s*(?:insert\s+(?:or\s+ignore\s+)?into|update|delete\s+from)\s+"?([a-z_]+)"?(?=[\s(]|$)/i', $consulta, $m) === 1
            && in_array(strtolower($m[1]), self::TABLAS_PERMITIDAS, true);
    }
}
