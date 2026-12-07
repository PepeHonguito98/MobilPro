<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Descarga las fuentes del catálogo de dispositivos y las guarda SIN MODIFICAR
 * en storage/app/private/catalogo-dispositivos/original/, con fecha y SHA-256.
 * No toca la base de datos.
 *
 * Fuentes:
 * - Google Play "Supported devices" (CSV público, UTF-16): Android.
 * - Wikipedia "List of iPhone models" vía API MediaWiki (CC BY-SA 4.0): iPhone.
 */
#[Signature('catalogo:descargar {--ca-bundle= : Archivo PEM de autoridades certificantes si PHP no tiene uno configurado}')]
#[Description('Descarga las fuentes públicas del catálogo de dispositivos (solo archivos, no toca la base)')]
class CatalogoDescargarCommand extends Command
{
    public const CARPETA = 'catalogo-dispositivos/original';

    public const GOOGLE_URL = 'https://storage.googleapis.com/play_public/supported_devices.csv';

    public const WIKIPEDIA_URL = 'https://en.wikipedia.org/w/api.php';

    public const WIKIPEDIA_PAGINA = 'List_of_iPhone_models';

    /** Bundles conocidos (Git para Windows). Nunca se desactiva la verificación SSL. */
    private const CA_CANDIDATOS = [
        'C:/Program Files/Git/ucrt64/etc/ssl/certs/ca-bundle.crt',
        'C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt',
        'C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt',
    ];

    public function handle(): int
    {
        $fecha = now()->format('Ymd');
        $agente = 'MobilPro-catalogo/1.0 (uso interno)';
        $registro = [];

        $ca = $this->caBundle();
        if ($ca === false) {
            $this->error('No se encontró un CA bundle. Indicalo con --ca-bundle=RUTA.');

            return self::FAILURE;
        }
        $opciones = $ca === null ? [] : ['verify' => $ca];
        if ($ca !== null) {
            $this->line("Usando CA bundle: {$ca}");
        }

        // 1. Google Play
        $this->line('Descargando Google Play supported devices…');
        $google = Http::withUserAgent($agente)->withOptions($opciones)->timeout(120)->get(self::GOOGLE_URL)->throw();
        $archivoGoogle = self::CARPETA."/google-play-supported-devices-{$fecha}.csv";
        Storage::put($archivoGoogle, $google->body());
        $registro['google_play'] = [
            'archivo' => $archivoGoogle,
            'url' => self::GOOGLE_URL,
            'last_modified' => $google->header('Last-Modified'),
            'bytes' => strlen($google->body()),
            'sha256' => hash('sha256', $google->body()),
            'descargado' => now()->toIso8601String(),
            'codificacion' => 'UTF-16LE (tal cual la publica Google)',
        ];

        // 2. Wikipedia (API oficial, no scraping)
        $this->line('Descargando Wikipedia "List of iPhone models" (API)…');
        $wiki = Http::withUserAgent($agente)->withOptions($opciones)->timeout(60)->get(self::WIKIPEDIA_URL, [
            'action' => 'parse',
            'page' => self::WIKIPEDIA_PAGINA,
            'prop' => 'wikitext|revid',
            'format' => 'json',
            'formatversion' => 2,
        ])->throw();
        $archivoWiki = self::CARPETA."/wikipedia-iphone-{$fecha}.json";
        Storage::put($archivoWiki, $wiki->body());
        $registro['wikipedia_iphone'] = [
            'archivo' => $archivoWiki,
            'url' => 'https://en.wikipedia.org/wiki/'.self::WIKIPEDIA_PAGINA,
            'revid' => $wiki->json('parse.revid'),
            'bytes' => strlen($wiki->body()),
            'sha256' => hash('sha256', $wiki->body()),
            'descargado' => now()->toIso8601String(),
            'licencia' => 'CC BY-SA 4.0',
        ];

        Storage::put(self::CARPETA.'/checksums.json', json_encode($registro, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $this->table(['Fuente', 'Archivo', 'Bytes', 'SHA-256'], collect($registro)->map(fn ($r, $k) => [
            $k, $r['archivo'], $r['bytes'], substr($r['sha256'], 0, 16).'…',
        ])->values()->all());

        return self::SUCCESS;
    }

    /** null = PHP ya tiene CA configurado; string = ruta a usar; false = ninguno disponible. */
    private function caBundle(): string|false|null
    {
        if ($opcion = $this->option('ca-bundle')) {
            return is_file($opcion) ? $opcion : false;
        }
        if (ini_get('curl.cainfo') || ini_get('openssl.cafile')) {
            return null;
        }
        foreach (self::CA_CANDIDATOS as $ruta) {
            if (is_file($ruta)) {
                return $ruta;
            }
        }

        return false;
    }
}
