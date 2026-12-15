<?php

namespace App\Support\Inventario\Planilla;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Escribe las listas de clientes en sus planillas de Google con una cuenta de servicio (sin dependencias: JWT firmado con
 * openssl y el cliente HTTP de Laravel). Cada documento se envía en UN solo pedido: Google aplica todo o nada, así un cliente
 * nunca ve una lista a medias. Reescribe únicamente las hojas de ListaClientes; las demás de la planilla no se tocan.
 *
 * Los mensajes de error no incluyen la clave ni el permiso de acceso.
 *
 * @phpstan-import-type Hoja from ListaClientes
 */
final class GoogleSheets
{
    /** Cada lista va en su documento, con la misma cuenta de servicio. Equipos se envía primero (ver hojasViejas). */
    public const DOCUMENTOS = [
        'equipos' => ['nombre' => 'Equipos', 'config' => 'planilla_equipos', 'variable' => 'GOOGLE_SHEETS_PLANILLA_EQUIPOS'],
        'repuestos' => ['nombre' => 'Repuestos', 'config' => 'planilla', 'variable' => 'GOOGLE_SHEETS_PLANILLA'],
    ];

    private const API = 'https://sheets.googleapis.com/v4/spreadsheets/';

    private const URL_PERMISO = 'https://oauth2.googleapis.com/token';

    /** Así empieza una hoja del formato anterior: reconoce las que creó MobilPro y no borra una ajena con el mismo nombre. */
    private const INICIO_FORMATO_ANTERIOR = 'Actualizado: ';

    /** La hoja con la que Google crea una planilla: en la de equipos se quita si quedó sin usar. */
    private const HOJA_INICIAL = 'Hoja 1';

    private ?string $permiso = null;

    private int $venceEn = 0;

    /** Identificador de la planilla (admite que se haya pegado el enlace entero), o null sin configurar. */
    public static function planillaId(string $documento): ?string
    {
        $valor = trim((string) config('services.google_sheets.'.self::DOCUMENTOS[$documento]['config']));
        if (preg_match('~/spreadsheets/d/([\w-]+)~', $valor, $m)) {
            return $m[1];
        }

        return preg_match('/^[\w-]+$/', $valor) ? $valor : null;
    }

    public static function url(string $documento): ?string
    {
        $id = self::planillaId($documento);

        return $id === null ? null : "https://docs.google.com/spreadsheets/d/{$id}";
    }

    /**
     * @param  array<string, Hoja>  $hojas
     * @param  list<string>  $viejas  hojas del formato anterior que ya no se usan: se borran
     */
    public function escribir(string $documento, array $hojas, string $local, string $actualizado, array $viejas = []): void
    {
        $variable = self::DOCUMENTOS[$documento]['variable'];
        $id = self::planillaId($documento) ?? throw new RuntimeException("Falta configurar el enlace de la planilla ({$variable}).");
        $respuesta = $this->pedir(fn (PendingRequest $h) => $h->get(self::API.$id, ['fields' => 'sheets(properties(sheetId,title),conditionalFormats.ranges.sheetId,bandedRanges.bandedRangeId)']),
            'La planilla no está compartida con MobilPro: compartila como Editor con', $variable);
        $actuales = collect($respuesta->json('sheets', []))->keyBy('properties.title');
        $existentes = $actuales->map(fn (array $h) => $h['properties']['sheetId'])->all();

        $pedidos = [];
        $usados = array_values($existentes);
        foreach (array_keys($hojas) as $posicion => $nombre) {
            $hojaId = $existentes[$nombre] ?? null;
            if ($hojaId === null) {
                $hojaId = 1;
                while (in_array($hojaId, $usados, true)) {
                    $hojaId++;
                }
                $usados[] = $hojaId;
                $pedidos[] = ['addSheet' => ['properties' => ['sheetId' => $hojaId, 'title' => $nombre, 'index' => $posicion]]];
            }
            array_push($pedidos, ...EstiloPlanilla::pedidos($hojaId, $hojas[$nombre], $local, $actualizado,
                count($actuales[$nombre]['conditionalFormats'] ?? []), array_column($actuales[$nombre]['bandedRanges'] ?? [], 'bandedRangeId')));
        }
        foreach ($viejas as $nombre) {
            if (isset($existentes[$nombre]) && $this->esDelFormatoAnterior($id, $nombre)) {
                $pedidos[] = ['deleteSheet' => ['sheetId' => $existentes[$nombre]]];
            }
        }

        if ($documento === 'equipos' && isset($existentes[self::HOJA_INICIAL]) && $this->valores($id, self::HOJA_INICIAL) === []) {
            $pedidos[] = ['deleteSheet' => ['sheetId' => $existentes[self::HOJA_INICIAL]]];
        }

        $this->pedir(fn (PendingRequest $h) => $h->post(self::API.$id.':batchUpdate', ['requests' => $pedidos, 'includeSpreadsheetInResponse' => false]),
            'MobilPro puede ver la planilla pero no editarla: en Compartir, poné como Editor a', $variable);
    }

    private function esDelFormatoAnterior(string $id, string $hoja): bool
    {
        return str_starts_with((string) ($this->valores($id, $hoja, '!A1')[0][0] ?? ''), self::INICIO_FORMATO_ANTERIOR);
    }

    /** @return list<list<mixed>> vacío si la hoja no tiene nada escrito */
    private function valores(string $id, string $hoja, string $celdas = ''): array
    {
        return $this->pedir(fn (PendingRequest $h) => $h->get(self::API.$id.'/values/'.rawurlencode("'{$hoja}'{$celdas}")))->json('values') ?? [];
    }

    /**
     * @param  callable(PendingRequest): Response  $accion
     * @param  string  $sinAcceso  qué hacer si la cuenta no tiene acceso a la planilla (se completa con su correo)
     */
    private function pedir(callable $accion, string $sinAcceso = '', string $variable = '', bool $conPermiso = true): Response
    {
        $http = Http::timeout(30)->connectTimeout(10)->acceptJson()->withOptions(self::certificados());
        if ($conPermiso) {
            $http = $http->withToken($this->permiso());
        }
        try {
            $r = $accion($http);
        } catch (ConnectionException) {
            throw new RuntimeException('No hay conexión con Google.');
        }
        if ($r->successful()) {
            return $r;
        }
        if ($r->status() === 401) {
            $this->permiso = null; // el próximo intento pide uno nuevo
        }

        throw new RuntimeException(match ($r->status()) {
            403 => self::rechazo($r, $sinAcceso),
            404 => "Google no encuentra la planilla: revisá el enlace configurado ({$variable}).",
            429 => 'Google pidió esperar: demasiados envíos seguidos.',
            default => "Google respondió con el error {$r->status()}: ".self::detalle($r),
        });
    }

    /** Un 403 tiene varias causas. Google agrega un motivo cuando el problema es del proyecto y no de la planilla. */
    private static function rechazo(Response $r, string $sinAcceso): string
    {
        $motivo = collect((array) $r->json('error.details'))->pluck('reason')->filter()->first();

        return match (true) {
            $motivo === 'SERVICE_DISABLED' => 'Falta activar Google Sheets API en el proyecto de Google Cloud donde creaste la clave. Si recién la activaste, esperá unos minutos.',
            $motivo === null && $sinAcceso !== '' => $sinAcceso.' '.self::clave()['client_email'],
            default => 'Google rechazó el acceso: '.self::detalle($r),
        };
    }

    private static function detalle(Response $r): string
    {
        return mb_substr((string) ($r->json('error.message') ?? $r->json('error_description') ?? 'sin detalle'), 0, 200);
    }

    /** Permiso de acceso de una hora, pedido con la clave de la cuenta de servicio. */
    private function permiso(): string
    {
        if ($this->permiso !== null && time() < $this->venceEn) {
            return $this->permiso;
        }
        $clave = self::clave();
        $ahora = time();
        $base64 = fn (string $t) => rtrim(strtr(base64_encode($t), '+/', '-_'), '=');
        $cuerpo = $base64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$base64((string) json_encode([
            'iss' => $clave['client_email'], 'scope' => 'https://www.googleapis.com/auth/spreadsheets',
            'aud' => self::URL_PERMISO, 'iat' => $ahora, 'exp' => $ahora + 3600,
        ]));
        if (! @openssl_sign($cuerpo, $firma, $clave['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('La clave de la cuenta de servicio no es válida: volvé a descargarla de Google Cloud.');
        }
        $r = $this->pedir(fn (PendingRequest $h) => $h->asForm()->post(self::URL_PERMISO, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $cuerpo.'.'.$base64($firma),
        ]), conPermiso: false);
        $this->venceEn = $ahora + (int) $r->json('expires_in', 3600) - 300;

        return $this->permiso = (string) $r->json('access_token');
    }

    /** @return array{client_email: string, private_key: string} */
    private static function clave(): array
    {
        // Solo el nombre: la clave vive siempre en esa carpeta, que no va a Git.
        $ruta = storage_path('app/private/google/'.basename((string) config('services.google_sheets.clave')));
        if (! is_file($ruta)) {
            throw new RuntimeException('Falta la clave de la cuenta de servicio en storage/app/private/google/ (GOOGLE_SHEETS_CLAVE).');
        }
        $datos = json_decode((string) file_get_contents($ruta), true);
        if (! is_array($datos) || ! is_string($datos['client_email'] ?? null) || ! is_string($datos['private_key'] ?? null)) {
            throw new RuntimeException('El archivo de la clave no es el de una cuenta de servicio de Google.');
        }

        return ['client_email' => $datos['client_email'], 'private_key' => $datos['private_key']];
    }

    /**
     * PHP en Windows suele venir sin certificados configurados: se usan los del sistema (la validación sigue activa).
     *
     * @return array<string, mixed>
     */
    private static function certificados(): array
    {
        return PHP_OS_FAMILY === 'Windows' && ! ini_get('curl.cainfo') && ! ini_get('openssl.cafile')
            ? ['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]
            : [];
    }
}
