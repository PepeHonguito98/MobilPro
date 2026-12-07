<?php

namespace App\Support\Simulacion\Motor;

use App\Models\SimulacionMotor;
use App\Support\Demo\ModoDemo;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Exclusión mutua del motor (etapa R0): un solo motor activo por base de demostración.
 *
 * PostgreSQL: bloqueo consultivo de SESIÓN (pg_try_advisory_lock) sobre la conexión demo.
 * - Lo tiene la conexión del proceso: si el proceso muere (cierre, Stop-Process, corte),
 *   PostgreSQL lo libera solo. Un bloqueo «vencido» se recupera sin intervención.
 * - Es por base de datos: la demo real y una copia de pruebas no se bloquean entre sí.
 * - Nunca se libera un bloqueo ajeno: pg_advisory_unlock solo suelta el de esta sesión.
 * - Cualquiera puede ver quién lo tiene (pg_locks + pg_stat_activity), y el motor se
 *   identifica en application_name.
 *
 * SQLite (solo tests): la fila del motor hace de candado (token + latido vencido).
 */
final class CandadoMotor
{
    /** Claves del bloqueo consultivo: «MP» y el número del motor. */
    public const CLAVE_A = 19792;

    public const CLAVE_B = 7013;

    public function __construct(private readonly string $token) {}

    private static function conexion(): Connection
    {
        return DB::connection(ModoDemo::CONEXION);
    }

    public static function esPostgres(): bool
    {
        return self::conexion()->getDriverName() === 'pgsql';
    }

    /** Intenta tomar el candado sin esperar. */
    public function adquirir(): bool
    {
        if (self::esPostgres()) {
            return (bool) self::conexion()->selectOne('select pg_try_advisory_lock(?, ?) as ok', [self::CLAVE_A, self::CLAVE_B])->ok;
        }

        // SQLite: se toma si nadie lo tiene o si el latido del titular venció.
        $motor = SimulacionMotor::actual();
        $vencido = now()->subMilliseconds(SupervisorMotor::umbralSinRespuestaMs($motor->intervalo_ms));

        return SimulacionMotor::query()->whereKey($motor->id)
            ->where(fn ($q) => $q->whereNull('token')->orWhere('token', $this->token)->orWhereNull('latido_at')->orWhere('latido_at', '<', $vencido))
            ->update(['token' => $this->token, 'latido_at' => now()]) === 1;
    }

    /** ¿Esta instancia sigue teniendo el candado? (la conexión pudo haberse reconectado). */
    public function sigueSiendoMio(): bool
    {
        if (self::esPostgres()) {
            return (bool) self::conexion()->selectOne(
                "select exists(select 1 from pg_locks where locktype = 'advisory' and classid = ? and objid = ? and objsubid = 2 and granted and pid = pg_backend_pid()) as mio",
                [self::CLAVE_A, self::CLAVE_B]
            )->mio;
        }

        return SimulacionMotor::actual()->token === $this->token;
    }

    /** Suelta el candado de ESTA sesión (nunca el de otro proceso). */
    public function liberar(): void
    {
        if (self::esPostgres()) {
            self::conexion()->select('select pg_advisory_unlock(?, ?)', [self::CLAVE_A, self::CLAVE_B]);
        }
    }

    /**
     * Quién tiene el candado ahora (solo PostgreSQL): sesión de base de datos, nombre
     * de la aplicación y desde cuándo. Null si nadie lo tiene o no se puede saber.
     *
     * @return array{sesion: int, aplicacion: string, desde: string|null, estado: string|null}|null
     */
    public static function titular(): ?array
    {
        if (! self::esPostgres()) {
            return null;
        }
        $fila = self::conexion()->selectOne(
            "select l.pid, a.application_name, a.backend_start, a.state
               from pg_locks l left join pg_stat_activity a on a.pid = l.pid
              where l.locktype = 'advisory' and l.classid = ? and l.objid = ? and l.objsubid = 2 and l.granted
                and l.database = (select oid from pg_database where datname = current_database())
              limit 1",
            [self::CLAVE_A, self::CLAVE_B]
        );

        return $fila ? ['sesion' => (int) $fila->pid, 'aplicacion' => (string) $fila->application_name, 'desde' => $fila->backend_start, 'estado' => $fila->state] : null;
    }

    /** true / false con PostgreSQL; null si no se puede saber (SQLite). */
    public static function ocupado(): ?bool
    {
        return self::esPostgres() ? self::titular() !== null : null;
    }

    /**
     * Recuperación manual de un motor COLGADO (vivo pero sin latido): termina la sesión de
     * base de datos que tiene el candado, lo que lo libera. Solo PostgreSQL. El proceso,
     * al perder la conexión, detecta que ya no tiene el candado y se detiene.
     */
    public static function terminarTitular(): bool
    {
        $t = self::titular();
        if ($t === null) {
            return false;
        }

        return (bool) self::conexion()->selectOne('select pg_terminate_backend(?) as ok', [$t['sesion']])->ok;
    }
}
