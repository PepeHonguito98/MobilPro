<?php

namespace App\Support\Simulacion\Corridas;

use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Motor\EntornoProcesos;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pdo\Pgsql;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Copia y restauración de los DATOS de la base demo para los puntos de control (etapa R2).
 *
 * Qué se copia: todas las tablas de la demo menos las que no son estado del negocio
 * (EXCLUIDAS): usuarios, migraciones, sesiones, caché, colas y las tablas propias del
 * simulador que guardan HISTORIA (corridas, puntos, eventos, ciclos, motor, reloj). Así
 * recuperar un punto vuelve los datos de negocio a ese instante sin borrar el historial de
 * ninguna corrida.
 *
 * PostgreSQL: pg_dump con el snapshot exportado por la transacción que crea el punto (los
 * datos y el estado del reloj/motor/corrida son del MISMO instante, aunque el motor siga
 * escribiendo). La restauración es una sola transacción en la conexión demo: vacía las
 * tablas copiadas, carga los datos con COPY, ajusta las secuencias, verifica la cantidad
 * de filas de cada tabla y recién entonces confirma. Si algo falla, no queda nada a medias.
 *
 * SQLite (solo pruebas): la misma interfaz con un archivo JSON.
 */
final class VolcadoDemo
{
    public const EXCLUIDAS = [
        'migrations', 'users', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'usuario_presencias',
        'simulacion_motor', 'simulacion_reloj', 'simulacion_corridas', 'simulacion_puntos_control', 'simulacion_eventos', 'simulacion_ciclos', 'simulacion_estado',
        // Bloque 3: configuración (perfiles, escenarios) e historia de intervenciones; las pendientes viajan en el punto.
        'simulacion_intervenciones', 'simulacion_escenarios', 'simulacion_perfiles_cliente',
    ];

    public static function conexion(): Connection
    {
        return DB::connection(ModoDemo::CONEXION);
    }

    public static function esPostgres(): bool
    {
        return self::conexion()->getDriverName() === 'pgsql';
    }

    public static function formato(): string
    {
        return self::esPostgres() ? 'pg_dump' : 'json';
    }

    /** @return list<string> tablas de negocio que entran en un punto de control */
    public static function tablas(): array
    {
        $todas = array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::connection(ModoDemo::CONEXION)->getTableListing(schemaQualified: false));
        $t = array_values(array_diff($todas, self::EXCLUIDAS));
        sort($t);

        return $t;
    }

    /** @return array<string, int> filas por tabla (en el snapshot de la transacción actual) */
    public static function conteos(array $tablas): array
    {
        $c = [];
        foreach ($tablas as $t) {
            $c[$t] = (int) self::conexion()->table($t)->count();
        }

        return $c;
    }

    public static function esquema(): string
    {
        return (string) self::conexion()->table('migrations')->orderByDesc('id')->value('migration');
    }

    /** Exporta el snapshot de la transacción en curso (PostgreSQL, REPEATABLE READ). */
    public static function exportarSnapshot(): ?string
    {
        if (! self::esPostgres()) {
            return null;
        }
        self::conexion()->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

        return (string) self::conexion()->selectOne('select pg_export_snapshot() as s')->s;
    }

    /** Escribe el archivo del punto. Debe llamarse dentro de la transacción que exportó el snapshot. */
    public static function volcar(string $archivo, ?string $snapshot, array $tablas): void
    {
        @mkdir(dirname($archivo), 0775, true);
        if (! self::esPostgres()) {
            $datos = [];
            foreach ($tablas as $t) {
                $datos[$t] = array_map(fn ($f) => (array) $f, self::conexion()->table($t)->get()->all());
            }
            if (file_put_contents($archivo, gzencode((string) json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 6)) === false) {
                throw new RuntimeException('No se pudo escribir el archivo del punto de control.');
            }

            return;
        }

        $cfg = config('database.connections.'.ModoDemo::CONEXION);
        $esquema = self::esquemaActual();
        $args = [self::binario('pg_dump'), '--data-only', '--no-owner', '--no-privileges', '--format=plain', '--compress=gzip:6', '--encoding=UTF8',
            '--host='.$cfg['host'], '--port='.$cfg['port'], '--username='.$cfg['username'], '--dbname='.self::conexion()->getDatabaseName(), '--file='.$archivo];
        if ($snapshot !== null) {
            $args[] = '--snapshot='.$snapshot;
        }
        foreach (array_diff(array_map(fn ($t) => is_array($t) ? $t['name'] : $t, Schema::connection(ModoDemo::CONEXION)->getTableListing(schemaQualified: false)), $tablas) as $fuera) {
            $args[] = '--exclude-table='.$esquema.'.'.$fuera;
        }
        $p = new Process($args, base_path(), EntornoProcesos::completo(['PGPASSWORD' => (string) ($cfg['password'] ?? ''), 'PGCLIENTENCODING' => 'UTF8']), null, 300);
        $p->run();
        if (! $p->isSuccessful() || ! is_file($archivo)) {
            @unlink($archivo);
            throw new RuntimeException('pg_dump no pudo crear el punto de control: '.EntornoProcesos::textoLegible($p->getErrorOutput() ?: 'código '.$p->getExitCode()));
        }
    }

    /**
     * Restaura el archivo en una sola transacción y ejecuta $despues dentro de ella (para que
     * los datos y el estado del reloj/corrida cambien juntos o no cambien).
     *
     * @param  array<string, int>  $conteosEsperados
     */
    public static function restaurar(string $archivo, string $formato, array $conteosEsperados, callable $despues): void
    {
        if ($formato !== self::formato()) {
            throw new RuntimeException("El punto se creó con otro motor de base ({$formato}).");
        }
        $tablas = array_keys($conteosEsperados);
        if ($tablas !== self::tablas()) {
            throw new RuntimeException('Las tablas de la base demo ya no coinciden con las del punto de control.');
        }
        self::esPostgres() ? self::restaurarPostgres($archivo, $tablas, $conteosEsperados, $despues) : self::restaurarJson($archivo, $tablas, $conteosEsperados, $despues);
    }

    private static function restaurarPostgres(string $archivo, array $tablas, array $esperados, callable $despues): void
    {
        $demo = self::conexion();
        if (! $demo->selectOne('select rolsuper from pg_roles where rolname = current_user')->rolsuper) {
            throw new RuntimeException('Para recuperar un punto de control el usuario de la base demo necesita poder desactivar los disparadores durante la carga (superusuario). No se modificó nada.');
        }
        $esquema = self::esquemaActual();
        $permitidas = array_fill_keys(array_map(fn ($t) => $esquema.'.'.$t, $tablas), true);
        $secuencias = self::secuenciasDe($tablas, $esquema);

        $demo->transaction(function () use ($demo, $archivo, $tablas, $esperados, $despues, $permitidas, $secuencias, $esquema) {
            // Sin disparadores durante la carga: no se recalcula nada ni se bloquean los movimientos
            // inmutables (se restaura exactamente lo guardado). Solo dura esta transacción.
            $demo->statement('SET LOCAL session_replication_role = replica');
            // Sin CASCADE: si otra tabla dependiera de estas, falla y no se borra nada.
            $demo->statement('TRUNCATE TABLE '.implode(', ', array_map(fn ($t) => '"'.$esquema.'"."'.str_replace('"', '', $t).'"', $tablas)));

            $pdo = $demo->getPdo();
            $f = gzopen($archivo, 'rb');
            if ($f === false) {
                throw new RuntimeException('No se pudo abrir el archivo del punto de control.');
            }
            try {
                $copia = null;
                $filas = [];
                while (($linea = gzgets($f)) !== false) {
                    $linea = rtrim($linea, "\r\n");
                    if ($copia !== null) {
                        if ($linea === '\\.') {
                            self::copiar($pdo, $copia, $filas);
                            $copia = null;
                            $filas = [];
                        } else {
                            $filas[] = $linea;
                            if (count($filas) >= 5000) {
                                self::copiar($pdo, $copia, $filas);
                                $filas = [];
                            }
                        }

                        continue;
                    }
                    if ($linea === '' || str_starts_with($linea, '--') || str_starts_with($linea, 'SET ') || str_starts_with($linea, '\\')
                        || str_starts_with($linea, 'SELECT pg_catalog.set_config(')) {
                        continue;
                    }
                    if (preg_match('/^COPY ([\w."]+) \((.*)\) FROM stdin;$/', $linea, $m)) {
                        $tabla = str_replace('"', '', $m[1]);
                        if (! isset($permitidas[$tabla])) {
                            throw new RuntimeException("El punto de control trae datos de una tabla no esperada ({$tabla}).");
                        }
                        $copia = ['tabla' => $m[1], 'columnas' => $m[2]];

                        continue;
                    }
                    if (preg_match("/^SELECT pg_catalog\\.setval\\('([^']+)', (\\d+), (true|false)\\);$/", $linea, $m)) {
                        if (isset($secuencias[str_replace('"', '', $m[1])])) {
                            $demo->statement($linea);
                        }

                        continue;
                    }
                    throw new RuntimeException('Contenido inesperado en el punto de control: '.mb_substr($linea, 0, 80));
                }
                if ($copia !== null) {
                    throw new RuntimeException('El archivo del punto de control está incompleto.');
                }
            } finally {
                gzclose($f);
            }

            self::verificarConteos($tablas, $esperados);
            $despues();
        });
    }

    private static function restaurarJson(string $archivo, array $tablas, array $esperados, callable $despues): void
    {
        $datos = json_decode((string) gzdecode((string) file_get_contents($archivo)), true, 512, JSON_THROW_ON_ERROR);
        $demo = self::conexion();
        $demo->statement('PRAGMA foreign_keys = OFF');
        try {
            $demo->transaction(function () use ($demo, $datos, $tablas, $esperados, $despues) {
                // SQLite no permite desactivar disparadores: se quitan y se vuelven a crear
                // dentro de la misma transacción (si algo falla, vuelven solos).
                $disparadores = $demo->select("select name, sql from sqlite_master where type = 'trigger' and sql is not null");
                foreach ($disparadores as $d) {
                    $demo->statement('DROP TRIGGER "'.str_replace('"', '', $d->name).'"');
                }
                foreach ($tablas as $t) {
                    $demo->table($t)->delete();
                    foreach (array_chunk($datos[$t] ?? [], 200) as $lote) {
                        $demo->table($t)->insert($lote);
                    }
                }
                foreach ($disparadores as $d) {
                    $demo->statement($d->sql);
                }
                self::verificarConteos($tablas, $esperados);
                $despues();
            });
        } finally {
            $demo->statement('PRAGMA foreign_keys = ON');
        }
    }

    private static function verificarConteos(array $tablas, array $esperados): void
    {
        $reales = self::conteos($tablas);
        foreach ($esperados as $t => $n) {
            if (($reales[$t] ?? -1) !== $n) {
                throw new RuntimeException("Verificación fallida: la tabla {$t} quedó con ".($reales[$t] ?? 0)." filas y el punto tenía {$n}. Se deshizo la recuperación.");
            }
        }
    }

    private static function copiar(object $pdo, array $copia, array $filas): void
    {
        if ($filas === []) {
            return;
        }
        $ok = $pdo instanceof Pgsql
            ? $pdo->copyFromArray($copia['tabla'], $filas, "\t", '\\\\N', $copia['columnas'])
            : $pdo->pgsqlCopyFromArray($copia['tabla'], $filas, "\t", '\\\\N', $copia['columnas']);
        if (! $ok) {
            throw new RuntimeException('No se pudieron cargar los datos de '.$copia['tabla'].'.');
        }
    }

    /** @return array<string, true> secuencias (esquema.nombre) que pertenecen a las tablas copiadas */
    private static function secuenciasDe(array $tablas, string $esquema): array
    {
        $filas = self::conexion()->select("select n.nspname || '.' || s.relname as seq, t.relname as tabla
            from pg_class s join pg_namespace n on n.oid = s.relnamespace
            join pg_depend d on d.objid = s.oid and d.classid = 'pg_class'::regclass and d.refclassid = 'pg_class'::regclass and d.deptype in ('a', 'i')
            join pg_class t on t.oid = d.refobjid where s.relkind = 'S' and n.nspname = ?", [$esquema]);
        $permitidas = array_flip($tablas);
        $out = [];
        foreach ($filas as $f) {
            if (isset($permitidas[$f->tabla])) {
                $out[$f->seq] = true;
            }
        }

        return $out;
    }

    private static function esquemaActual(): string
    {
        return (string) self::conexion()->selectOne('select current_schema() as s')->s;
    }

    /** Ruta de un binario de PostgreSQL (config SIMULACION_PG_BIN o el PATH). */
    public static function binario(string $nombre): string
    {
        $dir = (string) config('simulacion.pg_bin');
        if ($dir !== '') {
            $ruta = rtrim($dir, '\\/').DIRECTORY_SEPARATOR.$nombre.(PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
            if (is_file($ruta)) {
                return $ruta;
            }
        }
        $ruta = (new ExecutableFinder)->find($nombre);
        if ($ruta === null) {
            throw new RuntimeException("No se encontró {$nombre}. Configurá SIMULACION_PG_BIN con la carpeta bin de PostgreSQL.");
        }

        return $ruta;
    }
}
