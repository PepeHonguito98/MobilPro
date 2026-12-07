<?php

namespace App\Support\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Base de demostración (conexión "demo", etapa 13).
 *
 * El modo simulación de un usuario cambia la conexión por defecto a "demo" en sus
 * pedidos del panel (middleware AplicarModoSimulacion). Toda la lógica de negocio
 * (stock, numeración, cuenta corriente) corre igual, pero sobre la copia: la base
 * real no se toca. Usuarios, permisos y ajustes se leen siempre de la base real.
 */
final class ModoDemo
{
    public const CONEXION = 'demo';

    public static function activo(): bool
    {
        return DB::getDefaultConnection() === self::CONEXION;
    }

    public static function conexionReal(): string
    {
        return (string) config('database.real');
    }

    /**
     * Pasa la conexión por defecto a la demo (y deja caché y colas en la real).
     *
     * Etapa R0: en modo demo los trabajos en cola se ejecutan EN LÍNEA (sync), dentro del
     * mismo pedido y sobre la demo. Antes iban a la cola de la base real y un worker los
     * habría ejecutado contra la base real. Las claves de caché que dependen de la base ya
     * incluyen su nombre (contabilidad), así que real y demo no se pisan.
     */
    public static function entrar(): void
    {
        $real = self::conexionReal();
        config([
            'cache.stores.database.connection' => config('cache.stores.database.connection') ?? $real,
            'cache.stores.database.lock_connection' => config('cache.stores.database.lock_connection') ?? $real,
            'queue.connections.database.connection' => config('queue.connections.database.connection') ?? $real,
            'queue.default' => 'sync',
        ]);
        DB::setDefaultConnection(self::CONEXION);
    }

    public static function salir(): void
    {
        DB::setDefaultConnection(self::conexionReal());
    }

    /**
     * Ejecuta algo sobre la base demo y vuelve a la conexión anterior.
     *
     * @template T
     *
     * @param  callable(): T  $accion
     * @return T
     */
    public static function usar(callable $accion): mixed
    {
        $anterior = DB::getDefaultConnection();
        $cola = config('queue.default');
        self::entrar();
        try {
            return $accion();
        } finally {
            DB::setDefaultConnection($anterior);
            config(['queue.default' => $cola]);
        }
    }

    /** La base demo existe y tiene la estructura y los datos de referencia copiados. */
    public static function disponible(): bool
    {
        try {
            $schema = Schema::connection(self::CONEXION);

            return $schema->hasTable('simulacion_eventos')
                && DB::connection(self::CONEXION)->table('datos_demo')->where('tipo', 'preparacion')->exists();
        } catch (Throwable) {
            return false;
        }
    }
}
