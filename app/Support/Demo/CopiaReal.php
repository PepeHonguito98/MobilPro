<?php

namespace App\Support\Demo;

use App\Models\Auditoria;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Simulacion\Corridas\VolcadoDemo;
use App\Support\Simulacion\Motor\EntornoProcesos;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Base PRUEBA: copia completa de la real, para ensayar sin riesgo (botón de Preferencias o «php artisan prueba:copiar»).
 *
 * - La real solo se lee: pg_dump y el conteo de filas usan la misma foto de los datos, sin frenar el trabajo.
 * - Se restaura en una base provisoria, se comparan las cantidades y recién entonces reemplaza a la anterior: si algo
 *   falla, la copia anterior sigue como estaba.
 * - Solo se borra una base que lleva la MARCA de este programa; cualquier otra con ese nombre detiene la copia.
 * - Fotos y comprobantes se copian aparte (carpeta()) y en PRUEBA el disco «local» apunta ahí: borrar una foto en la copia
 *   no borra la real, aunque la ruta guardada sea la misma.
 */
final class CopiaReal
{
    public const CONEXION = 'prueba';

    /** Comentario de la base en PostgreSQL: identifica las que creó este programa. */
    private const MARCA = 'MobilPro: base PRUEBA (copia de la real)';

    /** Fila de datos_demo de la copia, con la fecha y su carpeta de archivos (ref). */
    private const TIPO = 'copia_prueba';

    /** Carpeta del disco «local» con los archivos de cada copia. */
    private const CARPETA = 'prueba';

    /** Carpetas del disco «local» con archivos de las operaciones. */
    private const ARCHIVOS = ['ordenes', 'inventario', 'finanzas', 'clini'];

    /** Tablas técnicas: se copia su estructura, sin datos. */
    private const SIN_DATOS = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'usuario_presencias'];

    private static ?Filesystem $discoReal = null;

    private static ?Filesystem $discoPrueba = null;

    // ------------------------------------------------------------------ Estado

    /** Fecha de la copia, o null si no hay. */
    public static function fecha(): ?Carbon
    {
        $marca = self::marcaActual();

        return $marca === null ? null : Carbon::parse($marca->created_at);
    }

    /** Fila que identifica la copia, o null si la base no existe o no es una copia. */
    private static function marcaActual(): ?object
    {
        try {
            return DB::connection(self::CONEXION)->table('datos_demo')->where('tipo', self::TIPO)->first();
        } catch (Throwable) {
            return null;
        }
    }

    public static function fechaTexto(): ?string
    {
        return self::fecha()?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i');
    }

    /** La base existe, es una copia hecha por este programa y no es la real ni la demo. */
    public static function verificada(): bool
    {
        if (self::fecha() === null) {
            return false;
        }
        try {
            $prueba = DB::connection(self::CONEXION);
            $real = DB::connection(ModoDemo::conexionReal());
            $motivo = match (true) {
                $prueba->getPdo() === $real->getPdo() => 'comparte la conexión física con la real',
                $real->table('datos_demo')->where('tipo', self::TIPO)->exists() => 'la base real tiene la marca de copia',
                $prueba->getDriverName() === 'pgsql' && ! self::nombreSeguro((string) $prueba->selectOne('select current_database() as base')->base) => 'la base efectiva no es la de prueba',
                default => null,
            };
        } catch (Throwable $e) {
            $motivo = $e->getMessage();
        }
        if ($motivo !== null) {
            // Sin report(): registraría la alerta en la base real.
            Log::critical('Base PRUEBA no verificada: '.$motivo);
        }

        return $motivo === null;
    }

    // ------------------------------------------------------------------ Copia

    /**
     * Crea la copia o reemplaza la anterior (se pierde lo cargado en ella).
     *
     * @return array{filas: int, archivos: int}
     */
    public static function copiar(?User $usuario = null): array
    {
        $candado = Cache::lock('copia-prueba', 1800);
        if (! $candado->get()) {
            throw new RuntimeException('Ya se está haciendo una copia. Esperá a que termine.');
        }
        @set_time_limit(0);
        ignore_user_abort(true);
        try {
            if (Entorno::delSistema() === Entorno::PRUEBA) {
                throw new RuntimeException('PRUEBA es la base de todo el sistema: hay gente trabajando ahí. Elegí otra para todos antes de volver a copiar.');
            }
            $version = now()->format('YmdHis').'-'.Str::lower(Str::random(4));
            $disco = self::$discoReal ?? Storage::disk('local');
            try {
                $archivos = self::copiarArchivos($disco, $version);
                $filas = DB::connection(ModoDemo::conexionReal())->getDriverName() === 'pgsql' ? self::copiarPostgres($version) : self::copiarSqlite($version);
            } catch (Throwable $e) {
                // La copia anterior sigue en uso, con sus archivos: se borran solo los nuevos.
                File::deleteDirectory($disco->path(self::CARPETA.'/'.$version));
                throw $e;
            }
            self::limpiarArchivos($disco, $version);
        } finally {
            $candado->release();
        }
        if ($usuario !== null) {
            Auditoria::registrar('entorno.copia', $usuario, null, ['filas' => $filas, 'archivos' => $archivos]);
        }

        return ['filas' => $filas, 'archivos' => $archivos];
    }

    private static function copiarPostgres(string $version): int
    {
        $destino = (string) config('database.connections.'.self::CONEXION.'.database');
        if (! self::nombreSeguro($destino)) {
            throw new RuntimeException('El nombre de la base PRUEBA no es válido o es el de la base real o el de la demo.');
        }
        $real = DB::connection(ModoDemo::conexionReal());
        $nueva = "{$destino}_nueva";
        $anterior = "{$destino}_anterior";
        self::exigirPropia($real, $destino);
        self::exigirPropia($real, $anterior);
        self::borrarBase($real, $nueva);
        $volcado = (string) tempnam(sys_get_temp_dir(), 'mpc');

        try {
            $cantidades = self::volcar($volcado);
            $real->statement("CREATE DATABASE \"{$nueva}\"");
            $real->statement("COMMENT ON DATABASE \"{$nueva}\" IS '".self::MARCA."'");
            self::ejecutar('pg_restore', ['--exit-on-error', '--no-owner', '--no-privileges', '--dbname='.$nueva, $volcado]);
            self::verificarYMarcar($nueva, $cantidades, $version);

            // Reemplazo: la anterior se conserva con otro nombre hasta que la nueva queda en su lugar.
            DB::purge(self::CONEXION);
            self::borrarBase($real, $anterior);
            $habia = self::existe($real, $destino);
            if ($habia) {
                self::renombrar($real, $destino, $anterior);
            }
            try {
                self::renombrar($real, $nueva, $destino);
            } catch (Throwable $e) {
                if ($habia) {
                    self::renombrar($real, $anterior, $destino);
                }
                throw $e;
            }
        } catch (Throwable $e) {
            try {
                self::borrarBase($real, $nueva);
            } catch (Throwable) {
                // Queda la provisoria, marcada: la próxima copia la borra.
            }
            throw $e;
        } finally {
            @unlink($volcado);
        }
        try {
            self::borrarBase($real, $anterior);
        } catch (Throwable $e) {
            // La nueva ya está en su lugar: la anterior, marcada, la borra la próxima copia.
            report($e);
        }

        return array_sum($cantidades);
    }

    /**
     * Vuelca la real a un archivo y cuenta las filas en la misma foto de los datos, sin escribir nada.
     *
     * @return array<string, int>
     */
    private static function volcar(string $archivo): array
    {
        $real = DB::connection(ModoDemo::conexionReal());

        return $real->transaction(function () use ($real, $archivo) {
            $real->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $foto = $real->selectOne('select pg_export_snapshot() as s')->s;
            self::ejecutar('pg_dump', ['--format=custom', '--no-owner', '--no-privileges', '--encoding=UTF8', '--snapshot='.$foto,
                ...array_map(fn (string $t) => '--exclude-table-data=public.'.$t, self::SIN_DATOS),
                '--dbname='.$real->getDatabaseName(), '--file='.$archivo]);

            return self::contar($real);
        });
    }

    /** @param  array<string, int>  $esperadas */
    private static function verificarYMarcar(string $base, array $esperadas, string $version): void
    {
        $nombre = self::CONEXION.'_nueva';
        config(["database.connections.{$nombre}" => ['database' => $base] + self::configReal()]);
        try {
            $db = DB::connection($nombre);
            $copiadas = self::contar($db);
            foreach ($esperadas as $tabla => $n) {
                if (($copiadas[$tabla] ?? null) !== $n) {
                    throw new RuntimeException("La copia no coincide con la real en «{$tabla}» (".($copiadas[$tabla] ?? 0)." filas en lugar de {$n}). No se reemplazó nada.");
                }
            }
            self::marcar($db, $version);
        } finally {
            // Sin conexiones abiertas: PostgreSQL no renombra una base en uso.
            DB::purge($nombre);
        }
    }

    private static function marcar(Connection $db, string $version): void
    {
        $db->table('datos_demo')->insert(['tipo' => self::TIPO, 'ref' => $version, 'registro_id' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array<string, int> filas por tabla, sin las técnicas */
    private static function contar(Connection $db): array
    {
        $filas = [];
        $tablas = $db->getSchemaBuilder()->getTableListing($db->getDriverName() === 'pgsql' ? 'public' : null, schemaQualified: false);
        foreach (array_diff($tablas, self::SIN_DATOS) as $tabla) {
            $filas[$tabla] = $db->table($tabla)->count();
        }

        return $filas;
    }

    /** Solo en las pruebas automáticas: SQLite en memoria, que al reconectar arranca vacía. */
    private static function copiarSqlite(string $version): int
    {
        DB::purge(self::CONEXION);
        Artisan::call('migrate', ['--database' => self::CONEXION, '--force' => true]);
        $real = DB::connection(ModoDemo::conexionReal());
        $prueba = DB::connection(self::CONEXION);
        $prueba->statement('PRAGMA foreign_keys = OFF');
        $cantidades = self::contar($real);
        foreach (array_keys($cantidades) as $tabla) {
            $prueba->table($tabla)->delete();
            foreach ($real->table($tabla)->get()->map(fn ($f) => (array) $f)->chunk(50) as $lote) {
                $prueba->table($tabla)->insert($lote->values()->all());
            }
        }
        $prueba->statement('PRAGMA foreign_keys = ON');
        self::marcar($prueba, $version);

        return array_sum($cantidades);
    }

    // ------------------------------------------------------------------ Bases de PostgreSQL

    /** Nunca la real ni la demo, tampoco con los nombres provisorios. */
    private static function nombreSeguro(string $nombre): bool
    {
        $ajenas = [DB::connection(ModoDemo::conexionReal())->getDatabaseName(), config('database.connections.'.ModoDemo::CONEXION.'.database')];

        return preg_match('/^[a-z][a-z0-9_]{2,50}$/', $nombre) === 1
            && $nombre === config('database.connections.'.self::CONEXION.'.database')
            && array_intersect([$nombre, "{$nombre}_nueva", "{$nombre}_anterior"], $ajenas) === [];
    }

    private static function existe(Connection $db, string $nombre): bool
    {
        return $db->selectOne('select 1 as ok from pg_database where datname = ?', [$nombre]) !== null;
    }

    /** Una base con ese nombre que no creó este programa no se toca. */
    private static function exigirPropia(Connection $db, string $nombre): void
    {
        $base = $db->selectOne("select shobj_description(oid, 'pg_database') as marca from pg_database where datname = ?", [$nombre]);
        if ($base !== null && $base->marca !== self::MARCA) {
            throw new RuntimeException("Ya existe una base «{$nombre}» que no es una copia hecha por MobilPro: no se tocó nada. Cambiá DB_PRUEBA_DATABASE por otro nombre.");
        }
    }

    private static function borrarBase(Connection $db, string $nombre): void
    {
        self::exigirPropia($db, $nombre);
        if (self::existe($db, $nombre)) {
            self::desconectar($db, $nombre);
            $db->statement("DROP DATABASE \"{$nombre}\"");
        }
    }

    private static function renombrar(Connection $db, string $de, string $a): void
    {
        self::exigirPropia($db, $de);
        self::desconectar($db, $de);
        $db->statement("ALTER DATABASE \"{$de}\" RENAME TO \"{$a}\"");
    }

    private static function desconectar(Connection $db, string $nombre): void
    {
        $db->select('select pg_terminate_backend(pid) from pg_stat_activity where datname = ? and pid <> pg_backend_pid()', [$nombre]);
    }

    /** @return array<string, mixed> configuración efectiva de la conexión real */
    private static function configReal(): array
    {
        return array_diff_key(DB::connection(ModoDemo::conexionReal())->getConfig(), ['name' => 0, 'url' => 0]);
    }

    /** @param  list<string>  $argumentos */
    private static function ejecutar(string $programa, array $argumentos): void
    {
        $c = self::configReal();
        $p = new Process([self::binario($programa), '--host='.$c['host'], '--port='.$c['port'], '--username='.$c['username'], '--no-password', ...$argumentos], base_path(),
            EntornoProcesos::completo(['PGPASSWORD' => (string) ($c['password'] ?? ''), 'PGCLIENTENCODING' => 'UTF8']), null, 1500);
        $p->run();
        if (! $p->isSuccessful()) {
            throw new RuntimeException("{$programa} no pudo hacer la copia: ".EntornoProcesos::textoLegible($p->getErrorOutput() ?: 'código '.$p->getExitCode()));
        }
    }

    /** El servidor web puede no tener PostgreSQL en el PATH: se busca también en sus carpetas habituales. */
    private static function binario(string $nombre): string
    {
        try {
            return VolcadoDemo::binario($nombre);
        } catch (RuntimeException $e) {
            $rutas = glob(PHP_OS_FAMILY === 'Windows' ? "C:/Program Files/PostgreSQL/*/bin/{$nombre}.exe" : "/usr/lib/postgresql/*/bin/{$nombre}") ?: [];
            rsort($rutas, SORT_NATURAL);

            return $rutas[0] ?? throw $e;
        }
    }

    // ------------------------------------------------------------------ Archivos

    /** Carpeta de los archivos de la copia en uso, dentro del disco «local». */
    public static function carpeta(): string
    {
        return self::CARPETA.'/'.(self::marcaActual()->ref ?? 'sin-copia');
    }

    /** Cada copia tiene su carpeta y la base guarda cuál es: base y archivos cambian juntos. @return int archivos copiados */
    private static function copiarArchivos(Filesystem $disco, string $version): int
    {
        $destino = $disco->path(self::CARPETA.'/'.$version);
        File::ensureDirectoryExists($destino);
        foreach (self::ARCHIVOS as $carpeta) {
            if (File::isDirectory($disco->path($carpeta)) && ! File::copyDirectory($disco->path($carpeta), "{$destino}/{$carpeta}")) {
                throw new RuntimeException("No se pudieron copiar los archivos de «{$carpeta}». No se reemplazó nada.");
            }
        }

        return count(File::allFiles($destino));
    }

    /** Borra las carpetas de las copias anteriores. Si alguna está ocupada, la borra la próxima copia. */
    private static function limpiarArchivos(Filesystem $disco, string $version): void
    {
        foreach ($disco->directories(self::CARPETA) as $carpeta) {
            if (basename($carpeta) !== $version) {
                File::deleteDirectory($disco->path($carpeta));
            }
        }
    }

    /** En PRUEBA el disco «local» es la carpeta de la copia; en las demás, el de siempre. Lo llama ModoDemo al cambiar de base. */
    public static function ajustarDisco(string $conexion): void
    {
        $enPrueba = self::$discoPrueba !== null && Storage::disk('local') === self::$discoPrueba;
        if (($conexion === self::CONEXION) === $enPrueba) {
            return;
        }
        if ($enPrueba) {
            Storage::set('local', self::$discoReal);
            self::$discoReal = self::$discoPrueba = null;

            return;
        }
        self::$discoReal = Storage::disk('local');
        self::$discoPrueba = Storage::build(['root' => self::$discoReal->path(self::carpeta())] + (array) config('filesystems.disks.local'));
        Storage::set('local', self::$discoPrueba);
    }
}
