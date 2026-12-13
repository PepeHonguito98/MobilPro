<?php

namespace App\Support\Tesoreria;

use App\Models\CuentaFinanciera;
use App\Models\Extracto;
use App\Models\ExtractoLinea;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Importador genérico de extractos CSV (plan maestro económico, etapa 1). No conoce el formato de
 * ninguna entidad: quien importa indica qué columna es la fecha, la descripción y el importe (una
 * columna con signo, o débito y crédito por separado), el formato de la fecha y el separador
 * decimal. Primero se ve una vista previa; no se importa nada con errores. Un mismo archivo no se
 * importa dos veces y una línea ya importada (de un extracto superpuesto) se omite. Los formatos
 * específicos de cada entidad se ajustan más adelante, con extractos reales.
 */
final class Extractos
{
    public const FORMATOS_FECHA = ['d/m/Y' => 'DD/MM/AAAA', 'd-m-Y' => 'DD-MM-AAAA', 'Y-m-d' => 'AAAA-MM-DD', 'd/m/y' => 'DD/MM/AA', 'd.m.Y' => 'DD.MM.AAAA'];

    public const DELIMITADORES = ['auto' => 'Detectar', ';' => 'Punto y coma (;)', ',' => 'Coma (,)', "\t" => 'Tabulador', '|' => 'Barra vertical (|)'];

    /**
     * Lee el archivo con el mapeo indicado.
     *
     * @param  array<string, mixed>  $mapeo
     * @return array{encabezado: ?list<string>, filas: list<array{fecha: string, descripcion: string, referencia: ?string, importe: string, saldo: ?string}>, errores: list<string>, columnas: int}
     */
    public static function leer(string $contenido, array $mapeo): array
    {
        $m = self::validarMapeo($mapeo);
        $contenido = self::utf8($contenido);
        $delimitador = $m['delimitador'] === 'auto' ? self::detectar($contenido) : $m['delimitador'];
        $flujo = fopen('php://memory', 'r+');
        fwrite($flujo, $contenido);
        rewind($flujo);
        $encabezado = null;
        $filas = [];
        $errores = [];
        $columnas = 0;
        $n = 0;
        while (($c = fgetcsv($flujo, 0, $delimitador, '"', '')) !== false) {
            $n++;
            if ($c === [null] || count(array_filter($c, fn ($x) => trim((string) $x) !== '')) === 0) {
                continue;
            }
            $columnas = max($columnas, count($c));
            if ($m['tiene_encabezado'] && $encabezado === null) {
                $encabezado = array_map(fn ($x) => trim((string) $x), $c);

                continue;
            }
            try {
                $filas[] = self::fila($c, $m);
            } catch (\InvalidArgumentException $e) {
                $errores[] = "Línea {$n}: ".$e->getMessage();
            }
        }
        fclose($flujo);
        if ($filas === [] && $errores === []) {
            $errores[] = 'No se encontraron líneas para importar.';
        }

        return ['encabezado' => $encabezado, 'filas' => $filas, 'errores' => array_slice($errores, 0, 50), 'columnas' => $columnas];
    }

    /** Importa el extracto de una cuenta. Sin errores en el archivo; omite las líneas ya importadas. */
    public static function importar(CuentaFinanciera $cuenta, string $nombreArchivo, string $contenido, array $mapeo, ?string $observaciones, User $u): Extracto
    {
        if (! Etapa1Tesoreria::migrada()) {
            throw ValidationException::withMessages(['archivo' => 'Esta base todavía no tiene la tesorería preparada.']);
        }
        $lectura = self::leer($contenido, $mapeo);
        if ($lectura['errores'] !== []) {
            throw ValidationException::withMessages(['archivo' => 'El archivo tiene líneas que no se pudieron leer: revisá el mapeo en la vista previa.']);
        }
        $sha = hash('sha256', $contenido);

        return DB::transaction(function () use ($cuenta, $nombreArchivo, $lectura, $sha, $observaciones, $u) {
            $cuenta = CuentaFinanciera::query()->lockForUpdate()->findOrFail($cuenta->id);
            if (Extracto::query()->where('cuenta_financiera_id', $cuenta->id)->where('sha256', $sha)->exists()) {
                throw ValidationException::withMessages(['archivo' => 'Este archivo ya se importó en esta cuenta.']);
            }
            $vistas = [];
            $nuevas = [];
            foreach ($lectura['filas'] as $f) {
                $base = implode('|', [$cuenta->id, $f['fecha'], $f['importe'], mb_strtolower($f['descripcion']), $f['referencia'] ?? '']);
                $vistas[$base] = ($vistas[$base] ?? 0) + 1;
                $nuevas[] = $f + ['huella' => hash('sha256', $base.'|'.$vistas[$base])];
            }
            $existentes = ExtractoLinea::query()->where('cuenta_financiera_id', $cuenta->id)->whereIn('huella', array_column($nuevas, 'huella'))->pluck('huella')->flip();
            $nuevas = array_values(array_filter($nuevas, fn ($f) => ! isset($existentes[$f['huella']])));
            if ($nuevas === []) {
                throw ValidationException::withMessages(['archivo' => 'Todas las líneas de este archivo ya estaban importadas.']);
            }
            $fechas = array_column($nuevas, 'fecha');
            $extracto = Extracto::create([
                'cuenta_financiera_id' => $cuenta->id, 'nombre_archivo' => mb_substr($nombreArchivo, 0, 190), 'sha256' => $sha, 'lineas' => count($nuevas),
                'desde' => min($fechas), 'hasta' => max($fechas), 'observaciones' => $observaciones, 'importado_por' => $u->id,
            ]);
            foreach (array_chunk($nuevas, 200) as $lote) {
                ExtractoLinea::query()->insert(array_map(fn ($f) => [
                    'extracto_id' => $extracto->id, 'cuenta_financiera_id' => $cuenta->id, 'fecha' => $f['fecha'], 'descripcion' => mb_substr($f['descripcion'], 0, 255),
                    'referencia' => $f['referencia'] === null ? null : mb_substr($f['referencia'], 0, 80), 'importe' => $f['importe'], 'saldo' => $f['saldo'], 'huella' => $f['huella'],
                ], $lote));
            }

            return $extracto;
        });
    }

    /**
     * @param  array<string, mixed>  $mapeo
     * @return array{delimitador: string, tiene_encabezado: bool, col_fecha: int, formato_fecha: string, col_descripcion: int, col_referencia: ?int, col_importe: ?int, col_debito: ?int, col_credito: ?int, col_saldo: ?int, decimales: string}
     */
    public static function validarMapeo(array $mapeo): array
    {
        $col = ['integer', 'between:0,60'];
        $v = validator($mapeo, [
            'delimitador' => ['nullable', 'in:'.implode(',', array_keys(self::DELIMITADORES))],
            'tiene_encabezado' => ['nullable', 'boolean'],
            'col_fecha' => ['required', ...$col],
            'formato_fecha' => ['required', 'in:'.implode(',', array_keys(self::FORMATOS_FECHA))],
            'col_descripcion' => ['required', ...$col],
            'col_referencia' => ['nullable', ...$col],
            'col_importe' => ['nullable', ...$col],
            'col_debito' => ['nullable', ...$col],
            'col_credito' => ['nullable', ...$col],
            'col_saldo' => ['nullable', ...$col],
            'decimales' => ['nullable', 'in:coma,punto'],
        ], ['col_fecha.required' => 'Indicá la columna de la fecha.', 'col_descripcion.required' => 'Indicá la columna de la descripción.']);
        $d = $v->validate();
        $o = fn (string $k) => isset($d[$k]) && $d[$k] !== '' && $d[$k] !== null ? (int) $d[$k] : null;
        if ($o('col_importe') === null && $o('col_debito') === null && $o('col_credito') === null) {
            throw ValidationException::withMessages(['col_importe' => 'Indicá la columna del importe, o las de débito y crédito.']);
        }

        return [
            'delimitador' => (string) ($d['delimitador'] ?? 'auto'), 'tiene_encabezado' => (bool) ($d['tiene_encabezado'] ?? true),
            'col_fecha' => (int) $d['col_fecha'], 'formato_fecha' => $d['formato_fecha'], 'col_descripcion' => (int) $d['col_descripcion'],
            'col_referencia' => $o('col_referencia'), 'col_importe' => $o('col_importe'), 'col_debito' => $o('col_debito'), 'col_credito' => $o('col_credito'),
            'col_saldo' => $o('col_saldo'), 'decimales' => (string) ($d['decimales'] ?? 'coma'),
        ];
    }

    /** @return array{fecha: string, descripcion: string, referencia: ?string, importe: string, saldo: ?string} */
    private static function fila(array $c, array $m): array
    {
        $celda = fn (?int $i) => $i === null ? null : trim((string) ($c[$i] ?? ''));
        $fecha = self::fecha((string) $celda($m['col_fecha']), $m['formato_fecha']);
        $descripcion = (string) $celda($m['col_descripcion']);
        if ($descripcion === '') {
            throw new \InvalidArgumentException('falta la descripción.');
        }
        if ($m['col_importe'] !== null && $celda($m['col_importe']) !== '') {
            $importe = self::numero((string) $celda($m['col_importe']), $m['decimales']);
        } else {
            $debito = $m['col_debito'] === null || $celda($m['col_debito']) === '' ? null : self::numero((string) $celda($m['col_debito']), $m['decimales']);
            $credito = $m['col_credito'] === null || $celda($m['col_credito']) === '' ? null : self::numero((string) $celda($m['col_credito']), $m['decimales']);
            if ($debito === null && $credito === null) {
                throw new \InvalidArgumentException('no tiene importe.');
            }
            // El débito sale (resta) y el crédito entra (suma), sin importar el signo con que venga escrito.
            $importe = Dinero::restar($credito === null ? '0.00' : self::absoluto($credito), $debito === null ? '0.00' : self::absoluto($debito));
        }
        if (Dinero::comparar($importe, '0') === 0) {
            throw new \InvalidArgumentException('el importe es cero.');
        }
        $saldo = $m['col_saldo'] === null || $celda($m['col_saldo']) === '' ? null : self::numero((string) $celda($m['col_saldo']), $m['decimales']);
        $ref = $celda($m['col_referencia']);

        return ['fecha' => $fecha, 'descripcion' => $descripcion, 'referencia' => $ref === null || $ref === '' ? null : $ref, 'importe' => $importe, 'saldo' => $saldo];
    }

    private static function absoluto(string $n): string
    {
        return str_starts_with($n, '-') ? substr($n, 1) : $n;
    }

    private static function fecha(string $texto, string $formato): string
    {
        $f = DateTimeImmutable::createFromFormat('!'.$formato, $texto);
        $e = DateTimeImmutable::getLastErrors();
        if ($f === false || ($e && ($e['warning_count'] > 0 || $e['error_count'] > 0))) {
            throw new \InvalidArgumentException("la fecha «{$texto}» no tiene el formato ".self::FORMATOS_FECHA[$formato].'.');
        }

        return $f->format('Y-m-d');
    }

    private static function numero(string $texto, string $decimales): string
    {
        $t = trim(str_replace(["\u{00A0}", ' ', '$'], '', $texto));
        $negativo = str_starts_with($t, '-') || str_ends_with($t, '-') || (str_starts_with($t, '(') && str_ends_with($t, ')'));
        $t = preg_replace('/[^0-9,.]/', '', $t) ?? '';
        $t = $decimales === 'coma' ? str_replace(',', '.', str_replace('.', '', $t)) : str_replace(',', '', $t);
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $t)) {
            throw new \InvalidArgumentException("el importe «{$texto}» no es válido (revisá el separador decimal).");
        }
        $n = Dinero::normalizar($t);

        return $negativo ? Dinero::negar($n) : $n;
    }

    private static function utf8(string $c): string
    {
        $c = preg_replace('/^\xEF\xBB\xBF/', '', $c) ?? $c;

        return mb_check_encoding($c, 'UTF-8') ? $c : mb_convert_encoding($c, 'UTF-8', 'ISO-8859-1');
    }

    private static function detectar(string $contenido): string
    {
        $linea = strtok(ltrim($contenido), "\n") ?: '';
        $mejor = ';';
        $max = -1;
        foreach ([';', ',', "\t", '|'] as $d) {
            $n = substr_count($linea, $d);
            if ($n > $max) {
                [$mejor, $max] = [$d, $n];
            }
        }

        return $mejor;
    }
}
