<?php

namespace App\Support\Simulacion\Motor;

use App\Support\Demo\ModoDemo;
use Illuminate\Support\Str;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Lanza el proceso del motor en segundo plano desde el panel (etapas R0 y R0 estabilización).
 *
 * Windows: PowerShell Start-Process con ventana oculta y -PassThru, que devuelve el PID del
 * proceso PHP lanzado. La salida estándar y de errores del motor se guardan en
 * storage/logs/simulacion/arranque-*.log: si el proceso termina enseguida, el panel
 * muestra POR QUÉ (no un aviso genérico). El proceso queda independiente del servidor web
 * y sigue aunque se cierre el navegador. Linux/macOS: nohup.
 *
 * El hijo recibe el entorno COMPLETO del servidor (ver EntornoProcesos: esa era la causa
 * del error de R0) y explícitamente las MISMAS bases (DB_DATABASE y DB_DEMO_DATABASE).
 * Igual, el motor verifica todo de nuevo antes de operar.
 */
final class LanzadorMotor
{
    /** En los tests nunca se lanzan procesos: se registra el pedido. */
    public static ?int $lanzamientosFingidos = null;

    /** Respuesta fingida para los tests (null = lanzamiento correcto). */
    public static ?array $respuestaFingida = null;

    /** @return array{ok: bool, mensaje: string, pid: ?int, salida: ?string} */
    public static function lanzar(): array
    {
        if (app()->runningUnitTests() || self::$lanzamientosFingidos !== null) {
            self::$lanzamientosFingidos = (self::$lanzamientosFingidos ?? 0) + 1;

            return self::$respuestaFingida ?? ['ok' => true, 'mensaje' => 'Motor lanzado (prueba).', 'pid' => null, 'salida' => null];
        }
        if (! config('simulacion.lanzar_desde_panel')) {
            return ['ok' => false, 'mensaje' => 'El lanzamiento desde el panel está desactivado (SIMULACION_LANZAR_DESDE_PANEL). Iniciá el proceso desde la consola: php artisan simulacion:motor',
                'pid' => null, 'salida' => null];
        }

        try {
            $php = self::php();
            $base = base_path();
            $salida = 'arranque-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(4));
            $dir = storage_path('logs/simulacion');
            @mkdir($dir, 0775, true);
            self::podarSalidas($dir);
            $entorno = EntornoProcesos::completo(self::bases());

            if (PHP_OS_FAMILY === 'Windows') {
                $q = fn (string $v) => "'".str_replace("'", "''", $v)."'";
                $script = implode("\n", [
                    '$ErrorActionPreference = "Stop"',
                    '[Console]::OutputEncoding = [System.Text.Encoding]::UTF8',
                    'try {',
                    '  $p = Start-Process -FilePath '.$q($php)." -ArgumentList @('artisan','simulacion:motor','--desde-panel') -WorkingDirectory ".$q($base)
                        .' -WindowStyle Hidden -RedirectStandardOutput '.$q($dir.DIRECTORY_SEPARATOR.$salida.'.out.log')
                        .' -RedirectStandardError '.$q($dir.DIRECTORY_SEPARATOR.$salida.'.err.log').' -PassThru',
                    '  [Console]::Out.Write([string]$p.Id)',
                    '} catch {',
                    '  [Console]::Error.Write($_.Exception.Message)',
                    '  exit 1',
                    '}',
                ]);
                $p = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-Command', $script], $base, $entorno, null, 30);
            } else {
                $out = escapeshellarg($dir.'/'.$salida.'.out.log');
                $err = escapeshellarg($dir.'/'.$salida.'.err.log');
                $p = Process::fromShellCommandline('nohup '.escapeshellarg($php)." artisan simulacion:motor --desde-panel > {$out} 2> {$err} & echo \$!", $base, $entorno, null, 30);
            }
            $p->run();
            $pid = (int) trim($p->getOutput());
            if (! $p->isSuccessful() || $pid <= 0) {
                $detalle = EntornoProcesos::textoLegible($p->getErrorOutput()) ?: EntornoProcesos::textoLegible($p->getOutput()) ?: 'código de salida '.$p->getExitCode();

                return ['ok' => false, 'mensaje' => 'Windows no pudo lanzar el proceso del motor: '.$detalle, 'pid' => null, 'salida' => $salida];
            }

            return ['ok' => true, 'mensaje' => "Proceso del motor lanzado (PID {$pid}).", 'pid' => $pid, 'salida' => $salida];
        } catch (Throwable $e) {
            return ['ok' => false, 'mensaje' => 'No se pudo lanzar el proceso del motor: '.EntornoProcesos::textoLegible($e->getMessage()), 'pid' => null, 'salida' => null];
        }
    }

    /** Lo que el proceso lanzado escribió antes de terminar (errores primero). */
    public static function leerSalida(?string $salida): string
    {
        if ($salida === null || ! preg_match('/^[\w-]+$/', $salida)) {
            return '';
        }
        $dir = storage_path('logs/simulacion');
        foreach (['.err.log', '.out.log'] as $ext) {
            $f = $dir.DIRECTORY_SEPARATOR.$salida.$ext;
            if (is_file($f) && filesize($f) > 0) {
                $contenido = (string) file_get_contents($f, false, null, max(0, filesize($f) - 4000));

                return EntornoProcesos::textoLegible($contenido, 500);
            }
        }

        return '';
    }

    private static function php(): string
    {
        $php = (string) ((new PhpExecutableFinder)->find(false) ?: PHP_BINARY);
        // Detrás de un servidor CGI el binario puede ser php-cgi: se usa el de consola.
        $cli = preg_replace('/php-cgi(\.exe)?$/i', 'php$1', $php);

        return is_file($cli) ? $cli : $php;
    }

    /** Las bases que usa ESTE servidor, para que el motor use exactamente las mismas. */
    private static function bases(): array
    {
        $real = ModoDemo::conexionReal();
        $e = [];
        if (config("database.connections.{$real}.driver") === 'pgsql') {
            $e['DB_DATABASE'] = (string) config("database.connections.{$real}.database");
        }
        if (config('database.connections.'.ModoDemo::CONEXION.'.driver') === 'pgsql') {
            $e['DB_DEMO_DATABASE'] = (string) config('database.connections.'.ModoDemo::CONEXION.'.database');
        }

        return $e;
    }

    /** Conserva las salidas de los últimos 10 lanzamientos. */
    private static function podarSalidas(string $dir): void
    {
        $archivos = glob($dir.DIRECTORY_SEPARATOR.'arranque-*.log') ?: [];
        rsort($archivos);
        foreach (array_slice($archivos, 20) as $f) {
            @unlink($f);
        }
    }
}
