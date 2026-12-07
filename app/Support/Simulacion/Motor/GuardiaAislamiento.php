<?php

namespace App\Support\Simulacion\Motor;

use App\Support\Demo\ModoDemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Protección centralizada del simulador (etapa R0). Antes de cada ciclo (y al arrancar
 * el motor) verifica, contra la base EFECTIVA y no solo contra nombres de configuración:
 *
 * 1. La conexión por defecto es la de demostración ("demo").
 * 2. La conexión demo y la real son conexiones distintas (y en SQLite, bases distintas).
 * 3. PostgreSQL: la base a la que está conectada la demo (current_database()) es la
 *    configurada para la demo y NO es la base real (ni por nombre configurado ni por la
 *    base a la que está conectada la real).
 * 4. La demo tiene la marca de base preparada (datos_demo «preparacion») y la real NO la
 *    tiene: si las dos la tuvieran, la configuración es ambigua y no se opera.
 *
 * Cualquier duda lanza AislamientoViolado y no se ejecuta nada.
 */
final class GuardiaAislamiento
{
    /** @throws AislamientoViolado */
    public static function verificar(): void
    {
        $nombreDemo = ModoDemo::CONEXION;
        $nombreReal = ModoDemo::conexionReal();
        if ($nombreDemo === $nombreReal) {
            throw new AislamientoViolado('La conexión demo y la real tienen el mismo nombre: no se opera.');
        }
        if (DB::getDefaultConnection() !== $nombreDemo) {
            throw new AislamientoViolado('La conexión activa es «'.DB::getDefaultConnection().'», no la de demostración: no se opera.');
        }

        try {
            $demo = DB::connection($nombreDemo);
            $real = DB::connection($nombreReal);
            if ($demo->getPdo() === $real->getPdo()) {
                throw new AislamientoViolado('La conexión demo y la real comparten la misma conexión física: no se opera.');
            }

            if ($demo->getDriverName() === 'pgsql') {
                $efectiva = (string) $demo->selectOne('select current_database() as base')->base;
                $configurada = (string) config("database.connections.{$nombreDemo}.database");
                if ($efectiva !== $configurada) {
                    throw new AislamientoViolado("La base efectiva de la demo ({$efectiva}) no es la configurada ({$configurada}): no se opera.");
                }
                $realConfigurada = (string) config("database.connections.{$nombreReal}.database");
                $realEfectiva = $real->getDriverName() === 'pgsql' ? (string) $real->selectOne('select current_database() as base')->base : null;
                if ($efectiva === $realConfigurada || $efectiva === $realEfectiva) {
                    throw new AislamientoViolado("La base de demostración ({$efectiva}) es la base real: no se opera.");
                }
            }

            if (! Schema::connection($nombreDemo)->hasTable('datos_demo')
                || ! $demo->table('datos_demo')->where('tipo', 'preparacion')->exists()) {
                throw new AislamientoViolado('La base de demostración no tiene la marca de base preparada (demo:preparar): no se opera.');
            }
            if (Schema::connection($nombreReal)->hasTable('datos_demo')
                && $real->table('datos_demo')->where('tipo', 'preparacion')->exists()) {
                throw new AislamientoViolado('La base configurada como real tiene la marca de base demo: la configuración es ambigua y no se opera.');
            }
        } catch (AislamientoViolado $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AislamientoViolado('No se pudo verificar la base de demostración: '.mb_substr($e->getMessage(), 0, 200));
        }
    }

    /** Descripción segura de la base demo efectiva (para la consola y el registro). */
    public static function descripcion(): string
    {
        $demo = DB::connection(ModoDemo::CONEXION);

        return $demo->getDriverName().':'.$demo->getDatabaseName();
    }
}
