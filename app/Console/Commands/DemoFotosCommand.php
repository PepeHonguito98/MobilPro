<?php

namespace App\Console\Commands;

use App\Support\Demo\FotosDemo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * Baja las fotos ilustrativas de la demo (etapa 14) desde Wikimedia Commons, en
 * miniaturas de 480 px, a storage/app/private/demo-fotos. No toca ninguna base.
 * La lista (con autor y licencia) está en database/data/etapa-14/fotos-demo.json.
 */
#[Signature('demo:fotos {--forzar : Vuelve a bajar las que ya estaban} {--ca-bundle= : Archivo PEM de autoridades certificantes si PHP no tiene uno configurado}')]
#[Description('Descarga las fotos ilustrativas de la demo (Wikimedia Commons, licencias libres)')]
class DemoFotosCommand extends Command
{
    private const AGENTE = 'MobilProDemo/1.0 (catalogo interno de demostracion)';

    private const CA_CANDIDATOS = [
        'C:/Program Files/Git/ucrt64/etc/ssl/certs/ca-bundle.crt',
        'C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt',
        'C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt',
    ];

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('No se usa en producción.');

            return self::FAILURE;
        }
        $fotos = FotosDemo::manifiesto();
        if ($fotos === []) {
            $this->error('No hay fotos en '.FotosDemo::MANIFIESTO.'.');

            return self::FAILURE;
        }
        $ca = $this->caBundle();
        if ($ca === false) {
            $this->error('No se encontró un CA bundle. Indicalo con --ca-bundle=RUTA.');

            return self::FAILURE;
        }
        $opciones = $ca === null ? [] : ['verify' => $ca];
        File::ensureDirectoryExists(FotosDemo::carpeta());

        $faltan = array_values(array_filter($fotos, fn ($f) => $this->option('forzar') || ! File::exists(FotosDemo::carpeta().'/'.$f['archivo'])));
        if ($faltan === []) {
            $this->info('Las '.count($fotos).' fotos ya estaban descargadas.');

            return self::SUCCESS;
        }

        // Un solo pedido a la API para conocer las miniaturas de todas.
        $urls = [];
        foreach (array_chunk($faltan, 40) as $grupo) {
            $r = Http::withUserAgent(self::AGENTE)->withOptions($opciones)->timeout(30)->get('https://commons.wikimedia.org/w/api.php', [
                'action' => 'query', 'format' => 'json', 'prop' => 'imageinfo', 'iiprop' => 'url', 'iiurlwidth' => 480,
                'titles' => implode('|', array_column($grupo, 'titulo')),
            ]);
            if (! $r->successful()) {
                $this->error('Wikimedia Commons no respondió ('.$r->status().'). Probá más tarde.');

                return self::FAILURE;
            }
            $normalizados = collect($r->json('query.normalized', []))->pluck('from', 'to');
            foreach ($r->json('query.pages', []) as $pagina) {
                $titulo = $normalizados[$pagina['title']] ?? $pagina['title'];
                $urls[$titulo] = $pagina['imageinfo'][0]['thumburl'] ?? null;
            }
        }

        $bajadas = 0;
        foreach ($faltan as $f) {
            $url = $urls[$f['titulo']] ?? null;
            // Solo servidores de imágenes de Wikimedia.
            $esWikimedia = $url && parse_url($url, PHP_URL_SCHEME) === 'https'
                && in_array(parse_url($url, PHP_URL_HOST), ['upload.wikimedia.org', 'thumb.wikimedia.org'], true);
            if (! $esWikimedia) {
                $this->warn("Sin miniatura: {$f['titulo']}");

                continue;
            }
            $r = Http::withUserAgent(self::AGENTE)->withOptions($opciones)->timeout(60)->retry(3, 4000, throw: false)->get($url);
            $tipo = (string) $r->header('Content-Type');
            if (! $r->successful() || ! str_starts_with($tipo, 'image/') || strlen($r->body()) > 400_000) {
                $this->warn("No se pudo bajar: {$f['titulo']} ({$r->status()})");

                continue;
            }
            File::put(FotosDemo::carpeta().'/'.$f['archivo'], $r->body());
            $bajadas++;
            $this->line("  {$f['archivo']} — ".round(strlen($r->body()) / 1024).' KB');
            usleep(1_500_000); // sin apurar al servidor
        }
        $this->info("Listo: {$bajadas} de ".count($faltan).' fotos descargadas.');

        return $bajadas === count($faltan) ? self::SUCCESS : self::FAILURE;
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
