<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Descarga la fuente de AÑOS DE LANZAMIENTO y la guarda SIN MODIFICAR en
 * storage/app/private/catalogo-dispositivos/original/, con SHA-256 en checksums.json.
 * No toca la base de datos.
 *
 * Fuente: artículos de Wikipedia (en inglés) que usan la ficha
 * "Infobox mobile phone", vía la API oficial de MediaWiki (CC BY-SA 4.0).
 * De cada ficha se usa el campo "released" (lanzamiento), nunca "announced".
 *
 * Los iPhone ya están en wikipedia-iphone-*.json (fila "Released"), que baja catalogo:descargar.
 *
 * La API limita la velocidad: se piden lotes de 25 artículos cada 5 segundos y,
 * si responde 429 (demasiadas solicitudes), se espera lo que indique. Tarda unos 10 minutos.
 */
#[Signature('catalogo:descargar-anios {--ca-bundle= : Archivo PEM de autoridades certificantes si PHP no tiene uno configurado}')]
#[Description('Descarga las fichas de Wikipedia con la fecha de lanzamiento de cada celular (solo archivos)')]
class CatalogoDescargarAniosCommand extends Command
{
    public const API = 'https://en.wikipedia.org/w/api.php';

    public const PLANTILLA = 'Template:Infobox mobile phone';

    /** Artículos por pedido y pausa entre pedidos (para respetar los límites de la API). */
    private const LOTE = 25;

    private const PAUSA_SEGUNDOS = 5;

    public function handle(): int
    {
        $ca = $this->caBundle();
        $http = fn (): PendingRequest => Http::withUserAgent('MobilPro-catalogo/1.0 (uso interno; consultas lentas por lotes)')
            ->withOptions($ca ? ['verify' => $ca] : [])
            ->timeout(90)
            ->asForm();

        // 1. Lista de artículos que usan la ficha de teléfono (de a 500, con "continue").
        $titulos = [];
        $continuar = [];
        do {
            $r = $this->pedir($http, ['action' => 'query', 'list' => 'embeddedin', 'eititle' => self::PLANTILLA,
                'einamespace' => 0, 'eilimit' => 500] + $continuar);
            $titulos = [...$titulos, ...array_column($r['query']['embeddedin'], 'title')];
            $continuar = $r['continue'] ?? [];
        } while ($continuar !== []);
        $this->line(count($titulos).' artículos con ficha de teléfono.');

        // 2. Texto (wikitext) de cada artículo, en lotes.
        $paginas = [];
        $barra = $this->output->createProgressBar((int) ceil(count($titulos) / self::LOTE));
        foreach (array_chunk($titulos, self::LOTE) as $lote) {
            sleep(self::PAUSA_SEGUNDOS);
            $r = $this->pedir($http, ['action' => 'query', 'prop' => 'revisions', 'rvprop' => 'content|ids',
                'rvslots' => 'main', 'titles' => implode('|', $lote)]);
            foreach ($r['query']['pages'] as $p) {
                if (isset($p['revisions'][0])) {
                    $paginas[] = [
                        'titulo' => $p['title'],
                        'pageid' => $p['pageid'],
                        'revid' => $p['revisions'][0]['revid'],
                        'wikitext' => $p['revisions'][0]['slots']['main']['content'],
                    ];
                }
            }
            $barra->advance();
        }
        $barra->finish();
        $this->newLine();

        // 3. Guardar el original y registrar su SHA-256.
        $contenido = json_encode($paginas, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $archivo = CatalogoDescargarCommand::CARPETA.'/wikipedia-infobox-telefonos-'.now()->format('Ymd').'.json';
        Storage::put($archivo, $contenido);

        $rutaRegistro = CatalogoDescargarCommand::CARPETA.'/checksums.json';
        $registro = Storage::exists($rutaRegistro) ? json_decode(Storage::get($rutaRegistro), true) : [];
        $registro['wikipedia_infobox'] = [
            'archivo' => $archivo,
            'url' => self::API.' (list=embeddedin '.self::PLANTILLA.' + prop=revisions)',
            'articulos' => count($paginas),
            'bytes' => strlen($contenido),
            'sha256' => hash('sha256', $contenido),
            'descargado' => now()->toIso8601String(),
            'licencia' => 'CC BY-SA 4.0',
        ];
        Storage::put($rutaRegistro, json_encode($registro, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $this->info(count($paginas)." artículos guardados en {$archivo}");

        return self::SUCCESS;
    }

    /**
     * Un pedido a la API (POST, porque la lista de títulos es larga), con reintentos:
     * - 429 / 5xx: espera lo que pida el servidor (Retry-After) o cada vez más.
     * - "maxlag": los servidores están ocupados → espera y reintenta.
     */
    private function pedir(callable $http, array $parametros): array
    {
        $parametros += ['format' => 'json', 'formatversion' => 2, 'maxlag' => 5];

        for ($intento = 1; $intento <= 8; $intento++) {
            $respuesta = $http()->post(self::API, $parametros);

            if ($respuesta->successful() && ($respuesta->json('error.code') !== 'maxlag')) {
                return $respuesta->json();
            }

            $espera = (int) ($respuesta->header('Retry-After') ?: 15 * $intento);
            $this->warn("La API pidió esperar ({$respuesta->status()}); reintento en {$espera} s.");
            sleep($espera);
        }

        throw new \RuntimeException('La API de Wikipedia no respondió después de varios reintentos.');
    }

    /** Mismo criterio que catalogo:descargar: nunca se desactiva la verificación SSL. */
    private function caBundle(): ?string
    {
        if ($ruta = $this->option('ca-bundle')) {
            return $ruta;
        }
        if (ini_get('curl.cainfo') || ini_get('openssl.cafile')) {
            return null;
        }
        foreach (['C:/Program Files/Git/ucrt64/etc/ssl/certs/ca-bundle.crt', 'C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt'] as $ruta) {
            if (is_file($ruta)) {
                return $ruta;
            }
        }

        return null;
    }
}
