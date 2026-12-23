<?php

namespace App\Support\Clini;

use App\Ai\Agents\LectorCargas;
use App\Models\ArticuloInventario;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Inventario\Planilla\GoogleSheets;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Responses\AgentResponse;
use Throwable;

/**
 * Le pasa a la IA un texto o un PDF y devuelve sus renglones ya validados. No guarda la carga ni toca el stock.
 * Cada llamada queda en clini_usos, también si falla, y cuenta para el límite diario.
 */
final class Lectura
{
    /** @return array{hoy: int, limite: int} */
    public static function cupo(User $u): array
    {
        $hoy = DB::table('clini_usos')->where('user_id', $u->id)->where('created_at', '>=', now(CuentaCorriente::ZONA)->startOfDay()->utc())->count();

        return ['hoy' => $hoy, 'limite' => (int) config('clini.lecturas_por_dia')];
    }

    /** @return array{proveedor: ?string, comprobante: ?string, aviso: ?string, renglones: list<array<string, mixed>>} */
    public static function leer(?string $texto, ?UploadedFile $pdf, User $u, string $consigna = 'Leé la mercadería recibida.'): array
    {
        $cupo = self::cupo($u);
        if ($cupo['hoy'] >= $cupo['limite']) {
            throw ValidationException::withMessages(['texto' => "Ya usaste las {$cupo['limite']} lecturas de hoy. Mañana podés seguir."]);
        }
        $modelo = (string) config('clini.modelo');
        $espera = (int) config('clini.espera');
        @set_time_limit($espera + 30);

        try {
            $r = self::preguntar($texto, $pdf === null ? null : Document::fromUpload($pdf, 'application/pdf')->as('mercaderia.pdf'), $modelo, $espera, $consigna);
        } catch (Throwable $e) {
            report($e);
            self::anotar($u, $modelo, 0, 0, false);
            throw ValidationException::withMessages(['texto' => $e instanceof InsufficientCreditsException || ($e instanceof RequestException && in_array($e->response->status(), [401, 402, 403], true))
                ? 'El servicio de IA rechazó la clave: no tiene saldo o llegó a su límite de gasto. No se cargó nada; avisale al Programador.'
                : 'Clini no pudo leerlo: el servicio de IA no respondió bien. No se cargó nada; probá de nuevo en un rato.']);
        }
        $datos = $r->toArray();
        $filas = is_array($datos['renglones'] ?? null) ? array_values(array_filter($datos['renglones'], 'is_array')) : null;
        self::anotar($u, $modelo, $r->usage->inputTokens, $r->usage->outputTokens, $filas !== null);
        if ($filas === null) {
            throw ValidationException::withMessages(['texto' => 'Clini devolvió una respuesta que no se entiende. No se cargó nada; probá de nuevo.']);
        }
        $filas = array_values(array_filter(array_map(self::renglon(...), $filas)));
        if ($filas === []) {
            throw ValidationException::withMessages(['texto' => 'Clini no encontró productos para cargar. Revisá el texto o el PDF.']);
        }
        $max = (int) config('clini.renglones');
        $leidos = count($filas);

        return [
            'proveedor' => self::texto($datos['proveedor'] ?? null, 100),
            'comprobante' => self::texto($datos['comprobante'] ?? null, 60),
            'aviso' => $leidos > $max ? "Clini leyó {$leidos} renglones y cada carga admite {$max}: faltan los últimos ".($leidos - $max).'. Cargalos aparte.' : null,
            'renglones' => array_slice($filas, 0, $max),
        ];
    }

    /** La llamada a la IA: solo el texto escrito o el PDF, nada del sistema. */
    public static function preguntar(?string $texto, ?Document $pdf, string $modelo, int $espera, string $consigna = 'Leé la mercadería recibida.'): AgentResponse
    {
        // El PHP de Windows viene sin certificados: se usan los del sistema, solo en esta llamada. La validación sigue activa.
        Http::globalOptions(GoogleSheets::certificados());
        try {
            return (new LectorCargas)->prompt(
                "{$consigna}\n\n".($pdf === null ? "Texto:\n{$texto}" : 'Está en el archivo adjunto.'),
                attachments: $pdf === null ? [] : [$pdf],
                model: $modelo,
                timeout: $espera,
            );
        } finally {
            Http::globalOptions([]);
        }
    }

    /**
     * Un renglón limpio: lo que no tiene el formato esperado queda en null, nunca se corrige.
     *
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>|null
     */
    private static function renglon(array $f): ?array
    {
        $texto = self::texto($f['texto'] ?? null, 200);
        $modelo = self::texto($f['modelo'] ?? null, 100);
        $nombre = self::texto($f['nombre'] ?? null, 120);
        if ($texto === null && $modelo === null && $nombre === null) {
            return null;
        }
        $cantidad = filter_var($f['cantidad'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        $costo = is_string($f['costo'] ?? null) && preg_match('/^(?=.*[1-9])\d{1,10}(\.\d{1,2})?$/', $f['costo']) === 1 ? $f['costo'] : null;
        $calidad = mb_strtoupper((string) self::texto($f['calidad'] ?? null, 20));

        return [
            'texto' => $texto ?? $modelo ?? $nombre,
            'marca' => self::texto($f['marca'] ?? null, 60),
            'modelo' => $modelo,
            'nombre' => $nombre,
            'categoria' => is_string($f['categoria'] ?? null) && array_key_exists($f['categoria'], ArticuloInventario::CATEGORIAS) ? $f['categoria'] : null,
            'calidad' => in_array($calidad, ArticuloInventario::CALIDADES, true) ? $calidad : null,
            'con_marco' => is_bool($f['con_marco'] ?? null) ? $f['con_marco'] : null,
            'color' => self::texto($f['color'] ?? null, 50),
            'cantidad' => $cantidad === false ? null : $cantidad,
            'costo' => $costo,
            'moneda' => ($f['moneda'] ?? null) === 'USD' ? 'USD' : 'ARS',
        ];
    }

    private static function texto(mixed $v, int $max): ?string
    {
        $t = is_string($v) ? trim((string) preg_replace('/\s+/u', ' ', $v)) : '';

        return $t === '' || mb_strtolower($t) === 'null' ? null : Str::limit($t, $max, '');
    }

    private static function anotar(User $u, string $modelo, int $entrada, int $salida, bool $ok): void
    {
        DB::table('clini_usos')->insert(['user_id' => $u->id, 'modelo' => $modelo, 'tokens_entrada' => $entrada, 'tokens_salida' => $salida,
            'costo_usd' => self::costo($modelo, $entrada, $salida), 'resultado_ok' => $ok, 'created_at' => now()]);
    }

    /** US$ estimados con los precios de config/clini.php (0 si el modelo no está en la lista). */
    public static function costo(string $modelo, int $entrada, int $salida): string
    {
        [$e, $s] = config('clini.precios')[$modelo] ?? ['0', '0'];

        return bcdiv(bcadd(bcmul((string) $entrada, $e, 6), bcmul((string) $salida, $s, 6), 6), '1000000', 6);
    }
}
