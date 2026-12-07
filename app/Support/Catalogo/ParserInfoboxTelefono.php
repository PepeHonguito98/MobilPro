<?php

namespace App\Support\Catalogo;

/**
 * Lee los parámetros de la ficha "{{Infobox mobile phone | ... }}" de un artículo de Wikipedia.
 *
 * Ejemplo de wikitext:
 *   {{Infobox mobile phone
 *   | name     = Samsung Galaxy A13
 *   | brand    = [[Samsung Electronics|Samsung]]
 *   | released = {{Start date|2022|03|25}}
 *   }}
 * → ['name' => 'Samsung Galaxy A13', 'brand' => '[[Samsung Electronics|Samsung]]', 'released' => '{{Start date|2022|03|25}}']
 *
 * Separa los parámetros por "|" solo en el primer nivel: los "|" dentro de
 * {{plantillas}} y [[enlaces]] no cortan el valor.
 */
class ParserInfoboxTelefono
{
    /** @return array<string, string>|null null si el artículo no tiene la ficha */
    public static function parametros(string $wikitext): ?array
    {
        if (! preg_match('/\{\{\s*Infobox[ _]mobile[ _]phone\b/i', $wikitext, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        // Recorre desde "{{Infobox" hasta su "}}" de cierre, contando niveles.
        $inicio = $m[0][1] + 2;
        $nivelPlantilla = 1;
        $nivelEnlace = 0;
        $partes = [];
        $actual = '';
        $largo = strlen($wikitext);

        for ($i = $inicio; $i < $largo; $i++) {
            $dos = substr($wikitext, $i, 2);

            if ($dos === '{{') {
                $nivelPlantilla++;
                $actual .= $dos;
                $i++;
            } elseif ($dos === '}}') {
                $nivelPlantilla--;
                if ($nivelPlantilla === 0) {
                    $partes[] = $actual;
                    break;
                }
                $actual .= $dos;
                $i++;
            } elseif ($dos === '[[') {
                $nivelEnlace++;
                $actual .= $dos;
                $i++;
            } elseif ($dos === ']]') {
                $nivelEnlace = max(0, $nivelEnlace - 1);
                $actual .= $dos;
                $i++;
            } elseif ($wikitext[$i] === '|' && $nivelPlantilla === 1 && $nivelEnlace === 0) {
                $partes[] = $actual; // fin de un parámetro de la ficha
                $actual = '';
            } else {
                $actual .= $wikitext[$i];
            }
        }

        // La primera parte es el nombre de la plantilla; el resto "clave = valor".
        $parametros = [];
        foreach (array_slice($partes, 1) as $parte) {
            if (! str_contains($parte, '=')) {
                continue;
            }
            [$clave, $valor] = explode('=', $parte, 2);
            $clave = mb_strtolower(trim($clave));
            $valor = trim(preg_replace('/<!--.*?-->/s', '', $valor)); // sin comentarios HTML
            if ($clave !== '' && $valor !== '') {
                $parametros[$clave] = $valor;
            }
        }

        return $parametros;
    }

    /**
     * Texto legible de un valor de la ficha: quita referencias, plantillas de formato
     * y enlaces. Las fechas en {{Start date|2022|3|25}} quedan como "2022 3 25"
     * (se conserva el año, que es lo que se usa).
     */
    public static function texto(string $valor): string
    {
        $t = preg_replace('/<ref[^>]*\/>|<ref[^>]*>.*?<\/ref>/is', '', $valor);
        // Plantillas de fecha: {{Start date and age|2022|3|25|df=y}} → "2022 3 25"
        $t = preg_replace_callback('/\{\{\s*(start date|start date and age|release date|release date and age|dts|date)\s*\|([^{}]*)\}\}/i',
            fn ($m) => ' '.implode(' ', array_filter(explode('|', $m[2]), fn ($p) => ! str_contains($p, '='))).' ', $t);
        // Listas: {{ubl|a|b}}, {{plainlist|...}}, {{flatlist|...}} → se conserva el contenido.
        $t = preg_replace('/\{\{\s*(ubl|unbulleted list|plainlist|flatlist|hlist|collapsible list)\s*\|/i', ' ', $t);
        $t = preg_replace('/\{\{[^{}]*\}\}/', ' ', $t);   // otras plantillas (banderas, etc.)
        $t = str_replace(['{{', '}}'], ' ', $t);
        $t = preg_replace('/\[\[(?:[^|\]]*\|)?([^\]]*)\]\]/', '$1', $t);
        $t = preg_replace('/<br\s*\/?>/i', '; ', $t);
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $t));
    }
}
