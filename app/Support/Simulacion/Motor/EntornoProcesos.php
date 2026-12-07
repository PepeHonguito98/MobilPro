<?php

namespace App\Support\Simulacion\Motor;

/**
 * Entorno y salida de los procesos que lanza el simulador (motor, pg_dump).
 *
 * Causa del error de lanzamiento de R0: dentro del servidor web (php artisan serve →
 * php -S), Symfony Process arma el entorno del hijo cruzando getenv() con $_SERVER, y en
 * un pedido web $_SERVER solo trae las variables del pedido. PowerShell arrancaba SIN
 * SystemRoot y fallaba con «No se pudo cargar Windows PowerShell administrado. Error:
 * 8009001d». Ese mensaje lo emite en UTF-16, y por eso se veía con caracteres corruptos.
 *
 * completo() pasa SIEMPRE el entorno completo del proceso (y lo indispensable de Windows si
 * faltara); textoLegible() convierte la salida de Windows (UTF-16, OEM 850 o ANSI 1252) a
 * UTF-8 sin cortar caracteres.
 */
final class EntornoProcesos
{
    /** @param  array<string, string>  $extra */
    public static function completo(array $extra = []): array
    {
        $env = [];
        foreach ((array) getenv() as $k => $v) {
            if (is_string($k) && $k !== '' && ! str_starts_with($k, '=') && is_string($v)) {
                $env[$k] = $v;
            }
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $raiz = self::buscar($env, 'SystemRoot') ?? self::buscar($env, 'windir') ?? (is_dir('C:\\Windows') ? 'C:\\Windows' : null);
            if ($raiz !== null) {
                $env[self::clave($env, 'SystemRoot')] = $raiz;
                $env[self::clave($env, 'windir')] = self::buscar($env, 'windir') ?? $raiz;
                $env[self::clave($env, 'ComSpec')] = self::buscar($env, 'ComSpec') ?? $raiz.'\\System32\\cmd.exe';
            }
            $tmp = self::buscar($env, 'TEMP') ?? sys_get_temp_dir();
            $env[self::clave($env, 'TEMP')] = $tmp;
            $env[self::clave($env, 'TMP')] = self::buscar($env, 'TMP') ?? $tmp;
            $env[self::clave($env, 'PATHEXT')] = self::buscar($env, 'PATHEXT') ?? '.COM;.EXE;.BAT;.CMD';
        }
        foreach ($extra as $k => $v) {
            $env[self::clave($env, $k)] = $v;
        }

        return $env;
    }

    /** Texto de la salida de un proceso de Windows en UTF-8 legible (máximo $max caracteres). */
    public static function textoLegible(string $bytes, int $max = 600): string
    {
        if ($bytes === '') {
            return '';
        }
        if (str_starts_with($bytes, "\xFF\xFE") || (strlen($bytes) > 3 && substr_count($bytes, "\0") >= strlen($bytes) / 4)) {
            $bytes = mb_convert_encoding(preg_replace('/^\xFF\xFE/', '', $bytes), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            // Consola de Windows en español: página OEM 850; si no, ANSI 1252.
            $bytes = @mb_convert_encoding($bytes, 'UTF-8', 'CP850') ?: mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        $texto = trim((string) preg_replace('/\s+/u', ' ', str_replace("\0", '', $bytes)));

        return mb_strlen($texto) > $max ? mb_substr($texto, 0, $max - 1).'…' : $texto;
    }

    /** ¿Existe el proceso? true / false; null si no se puede saber. */
    public static function procesoExiste(int $pid): ?bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $salida = [];
            $codigo = 1;
            @exec('tasklist /FI "PID eq '.$pid.'" /FO CSV /NH 2>NUL', $salida, $codigo);
            if ($codigo !== 0) {
                return null;
            }

            return str_contains(implode("\n", $salida), '"'.$pid.'"');
        }
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }

        return is_dir('/proc') ? is_dir('/proc/'.$pid) : null;
    }

    private static function buscar(array $env, string $nombre): ?string
    {
        foreach ($env as $k => $v) {
            if (strcasecmp($k, $nombre) === 0 && $v !== '') {
                return $v;
            }
        }

        return null;
    }

    private static function clave(array $env, string $nombre): string
    {
        foreach (array_keys($env) as $k) {
            if (strcasecmp($k, $nombre) === 0) {
                return $k;
            }
        }

        return $nombre;
    }
}
