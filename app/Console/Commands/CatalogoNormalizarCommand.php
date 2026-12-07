<?php

namespace App\Console\Commands;

use App\Support\Catalogo\ConstructorCatalogo;
use App\Support\Catalogo\Csv;
use App\Support\Catalogo\ParserWikipediaIphone;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Normaliza las fuentes descargadas por catalogo:descargar y genera el catálogo
 * de importación en archivos CSV. No lee ni escribe la base de datos.
 */
#[Signature('catalogo:normalizar')]
#[Description('Genera el catálogo de importación (CSV) desde las fuentes descargadas; no toca la base')]
class CatalogoNormalizarCommand extends Command
{
    public const CARPETA = 'catalogo-dispositivos';

    public function handle(): int
    {
        $registroRuta = CatalogoDescargarCommand::CARPETA.'/checksums.json';
        if (! Storage::exists($registroRuta)) {
            $this->error('Primero ejecutá php artisan catalogo:descargar');

            return self::FAILURE;
        }
        $registro = json_decode(Storage::get($registroRuta), true);

        // Se verifica que los originales no hayan cambiado desde la descarga.
        foreach ($registro as $fuente => $r) {
            if (hash('sha256', Storage::get($r['archivo'])) !== $r['sha256']) {
                $this->error("El archivo de {$fuente} no coincide con su SHA-256 registrado.");

                return self::FAILURE;
            }
        }

        // Se cargan las dos fuentes en el constructor, que agrupa, separa y detecta conflictos.
        $constructor = new ConstructorCatalogo;

        $google = $registro['google_play'];
        $constructor->agregarGoogle(
            Csv::leerGooglePlay(Storage::get($google['archivo'])),
            now()->parse($google['last_modified'])->toDateString(),
        );

        $wiki = $registro['wikipedia_iphone'];
        $wikitext = json_decode(Storage::get($wiki['archivo']), true)['parse']['wikitext'];
        $iphone = ParserWikipediaIphone::parsear($wikitext);
        foreach ($iphone['avisos'] as $aviso) {
            $this->warn('Wikipedia: '.$aviso);
        }
        $constructor->agregarWikipedia($iphone['modelos'], 'revid '.$wiki['revid']);

        // Resultado → un CSV por tipo de información (ver docs/catalogo-dispositivos.md).
        $r = $constructor->resultado();
        $c = self::CARPETA;

        Csv::escribir("{$c}/catalogo-modelos.csv", ['marca', 'modelo_comercial', 'clave', 'nombres_en_fuente', 'codenames', 'cantidad_codigos', 'fuente', 'fecha_fuente', 'estado', 'observaciones'], $r['modelos']);
        Csv::escribir("{$c}/catalogo-codigos.csv", ['marca', 'modelo_comercial', 'clave', 'codigo', 'region', 'estado', 'fuente', 'fila_origen', 'fecha_fuente'], $r['codigos']);
        Csv::escribir("{$c}/no-telefonos.csv", ['marca', 'nombre', 'device', 'model', 'fuente', 'fila_origen'], $r['no_telefonos']);
        Csv::escribir("{$c}/duplicados.csv", ['tipo', 'marca', 'clave_o_codigo', 'valores', 'detalle'], $r['duplicados']);
        Csv::escribir("{$c}/incompletos.csv", ['marca_fuente', 'marketing_name', 'device', 'model', 'fuente', 'fila_origen', 'motivo'], $r['incompletos']);
        Storage::put("{$c}/totales-normalizacion.json", json_encode($r['totales'] + ['avisos_wikipedia' => $iphone['avisos']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $this->table(['Concepto', 'Cantidad'], collect($r['totales'])->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info("Archivos en storage/app/private/{$c}/");

        return self::SUCCESS;
    }
}
