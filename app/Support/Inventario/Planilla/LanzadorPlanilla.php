<?php

namespace App\Support\Inventario\Planilla;

use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Motor\EntornoProcesos;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Inicia en segundo plano el proceso que mantiene al día las planillas de clientes (inventario:planilla --seguir), con la
 * misma técnica que el motor del simulador: en Windows, PowerShell con ventana oculta; en los demás, nohup. Sigue en marcha
 * aunque se cierre el navegador y se apaga desde el panel.
 */
final class LanzadorPlanilla
{
    /** En las pruebas nunca se lanzan procesos: se cuenta el pedido. */
    public static int $lanzamientosFingidos = 0;

    /** Candado del proceso: se suelta solo si se cierra la ventana o se apaga la PC. */
    public static function candado(): string
    {
        return storage_path('app/private/inventario-planilla.lock');
    }

    /** ¿Hay un proceso manteniendo las planillas? */
    public static function ocupado(): bool
    {
        $f = @fopen(self::candado(), 'c');
        if ($f === false) {
            return false;
        }
        $libre = flock($f, LOCK_EX | LOCK_NB);
        fclose($f);

        return ! $libre;
    }

    /** @return string|null null si se lanzó; si no, el motivo */
    public static function lanzar(): ?string
    {
        if (app()->runningUnitTests()) {
            self::$lanzamientosFingidos++;

            return null;
        }
        try {
            @mkdir(dirname(self::archivo('out')), 0775, true);
            $argumentos = ['artisan', 'inventario:planilla', '--seguir', '--desde-panel'];
            $entorno = EntornoProcesos::completo(self::base());
            if (PHP_OS_FAMILY === 'Windows') {
                $q = fn (string $v) => "'".str_replace("'", "''", $v)."'";
                $script = '$ErrorActionPreference = "Stop"; Start-Process -FilePath '.$q(self::php()).' -ArgumentList @('.implode(',', array_map($q, $argumentos)).')'
                    .' -WorkingDirectory '.$q(base_path()).' -WindowStyle Hidden -RedirectStandardOutput '.$q(self::archivo('out'))
                    .' -RedirectStandardError '.$q(self::archivo('err'));
                $p = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', $script], base_path(), $entorno, null, 30);
            } else {
                $p = Process::fromShellCommandline('nohup '.implode(' ', array_map(escapeshellarg(...), [self::php(), ...$argumentos]))
                    .' > '.escapeshellarg(self::archivo('out')).' 2> '.escapeshellarg(self::archivo('err')).' &', base_path(), $entorno, null, 30);
            }
            $p->run();

            return $p->isSuccessful() ? null : (EntornoProcesos::textoLegible($p->getErrorOutput()) ?: 'código de salida '.$p->getExitCode());
        } catch (Throwable $e) {
            return EntornoProcesos::textoLegible($e->getMessage());
        }
    }

    /**
     * Espera hasta 10 segundos a que el proceso confirme que está en marcha.
     *
     * @param  callable(): bool  $enMarcha
     */
    public static function esperar(callable $enMarcha): bool
    {
        if (app()->runningUnitTests()) {
            return true;
        }
        $hasta = microtime(true) + 10;
        do {
            if ($enMarcha()) {
                return true;
            }
            usleep(200_000);
        } while (microtime(true) < $hasta);

        return false;
    }

    /** Lo que escribió el proceso antes de terminar (errores primero). */
    public static function salida(): string
    {
        foreach (['err', 'out'] as $tipo) {
            $f = self::archivo($tipo);
            if (is_file($f) && filesize($f) > 0) {
                return EntornoProcesos::textoLegible((string) file_get_contents($f, false, null, max(0, filesize($f) - 4000)), 300);
            }
        }

        return '';
    }

    private static function archivo(string $tipo): string
    {
        return storage_path("logs/planillas/proceso.{$tipo}.log");
    }

    private static function php(): string
    {
        $php = (string) ((new PhpExecutableFinder)->find(false) ?: PHP_BINARY);
        // Detrás de un servidor CGI el binario puede ser php-cgi: se usa el de consola.
        $cli = preg_replace('/php-cgi(\.exe)?$/i', 'php$1', $php);

        return is_file($cli) ? $cli : $php;
    }

    /**
     * La misma base real que usa este servidor.
     *
     * @return array<string, string>
     */
    private static function base(): array
    {
        $real = 'database.connections.'.ModoDemo::conexionReal();

        return config("{$real}.driver") === 'pgsql' ? ['DB_DATABASE' => (string) config("{$real}.database")] : [];
    }
}
