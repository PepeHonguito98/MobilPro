<?php

namespace App\Support\Catalogo;

/**
 * Extrae modelos de iPhone y sus números de modelo (A####) del wikitext de
 * Wikipedia "List of iPhone models".
 *
 * Cada tabla comparativa tiene encabezados `!scope="col"|[[iPhone 14 Pro]] Max`
 * y una fila "Model number" con una celda por columna. Si la cantidad de celdas
 * no coincide con la de encabezados, la tabla NO se interpreta (se avisa):
 * no se adivina qué código va con qué modelo.
 */
class ParserWikipediaIphone
{
    /**
     * @return array{modelos: list<array{modelo: string, codigos: list<string>, tabla: int}>, avisos: list<string>}
     */
    public static function parsear(string $wikitext): array
    {
        $modelos = [];
        $avisos = [];

        preg_match_all('/^\{\|.*?^\|\}/ms', $wikitext, $tablas);

        foreach ($tablas[0] as $n => $tabla) {
            $lineas = preg_split('/\R/', $tabla);

            $encabezados = [];
            foreach ($lineas as $linea) {
                if (str_starts_with($linea, '|-')) {
                    break;
                }
                if (preg_match('/^!\s*scope="col"[^|]*\|(.+)$/', $linea, $m)) {
                    $encabezados[] = self::textoPlano($m[1]);
                }
            }

            $inicio = null;
            foreach ($lineas as $i => $linea) {
                if (preg_match('/^!.*\|\s*Model number\s*$/i', $linea)) {
                    $inicio = $i;
                    break;
                }
            }
            if ($inicio === null || $encabezados === []) {
                continue; // tabla sin números de modelo (no es comparativa)
            }

            $celdas = [];
            for ($i = $inicio + 1; $i < count($lineas); $i++) {
                $linea = $lineas[$i];
                if (str_starts_with($linea, '|-') || str_starts_with($linea, '|}') || str_starts_with($linea, '!')) {
                    break;
                }
                if (str_starts_with($linea, '|')) {
                    if (preg_match('/^\|\s*(colspan|rowspan)/i', $linea)) {
                        $avisos[] = 'Tabla '.($n + 1).': la fila "Model number" tiene celdas combinadas; no se interpreta.';

                        continue 2;
                    }
                    $celdas[] = substr($linea, 1);
                }
            }

            if (count($celdas) !== count($encabezados)) {
                $avisos[] = 'Tabla '.($n + 1).': '.count($encabezados).' modelos y '.count($celdas).' celdas de "Model number"; no se interpreta.';

                continue;
            }

            foreach ($encabezados as $j => $modelo) {
                preg_match_all('/\bA\d{4}\b/', $celdas[$j], $m);
                $modelos[] = [
                    'modelo' => $modelo,
                    'codigos' => array_values(array_unique($m[0])),
                    'tabla' => $n + 1,
                ];
            }
        }

        return ['modelos' => $modelos, 'avisos' => $avisos];
    }

    /**
     * Fecha de lanzamiento comercial de cada iPhone: fila "Released" de las tablas
     * comparativas (NO la fila "Announced", que es la fecha de anuncio).
     *
     * En esa fila una celda puede abarcar varias columnas: "|colspan=2|September 22, 2023"
     * vale para los dos modelos de esas columnas. Si las celdas expandidas no coinciden
     * con la cantidad de modelos, la tabla no se interpreta (no se adivina).
     *
     * @return array{lanzamientos: list<array{modelo: string, texto: string, tabla: int}>, avisos: list<string>}
     */
    public static function lanzamientos(string $wikitext): array
    {
        $resultado = [];
        $avisos = [];

        preg_match_all('/^\{\|.*?^\|\}/ms', $wikitext, $tablas);

        foreach ($tablas[0] as $n => $tabla) {
            $lineas = preg_split('/\R/', $tabla);

            // Encabezados de columna = modelos (igual que en parsear()).
            $encabezados = [];
            foreach ($lineas as $linea) {
                if (str_starts_with($linea, '|-')) {
                    break;
                }
                if (preg_match('/^!\s*scope="col"[^|]*\|(.+)$/', $linea, $m)) {
                    $encabezados[] = self::textoPlano($m[1]);
                }
            }

            $inicio = null;
            foreach ($lineas as $i => $linea) {
                if (preg_match('/^!.*\|\s*Released\s*$/i', $linea)) {
                    $inicio = $i;
                    break;
                }
            }
            if ($inicio === null || $encabezados === []) {
                continue;
            }

            // Celdas de la fila, repitiendo las que tienen colspan=N.
            $celdas = [];
            for ($i = $inicio + 1; $i < count($lineas); $i++) {
                $linea = $lineas[$i];
                if (str_starts_with($linea, '|-') || str_starts_with($linea, '|}') || str_starts_with($linea, '!')) {
                    break;
                }
                if (! str_starts_with($linea, '|')) {
                    continue;
                }
                $contenido = substr($linea, 1);
                $repetir = 1;
                if (preg_match('/^\s*colspan\s*=\s*"?(\d+)"?\s*\|(.*)$/i', $contenido, $m)) {
                    [$repetir, $contenido] = [(int) $m[1], $m[2]];
                } elseif (preg_match('/^\s*rowspan/i', $contenido)) {
                    $avisos[] = 'Tabla '.($n + 1).': la fila "Released" tiene rowspan; no se interpreta.';

                    continue 2;
                }
                array_push($celdas, ...array_fill(0, $repetir, $contenido));
            }

            if (count($celdas) !== count($encabezados)) {
                $avisos[] = 'Tabla '.($n + 1).': '.count($encabezados).' modelos y '.count($celdas).' fechas de "Released"; no se interpreta.';

                continue;
            }

            foreach ($encabezados as $j => $modelo) {
                $resultado[] = ['modelo' => $modelo, 'texto' => self::textoPlano($celdas[$j]), 'tabla' => $n + 1];
            }
        }

        return ['lanzamientos' => $resultado, 'avisos' => $avisos];
    }

    /** "[[iPhone SE (3rd generation)|iPhone SE<br /><small>(3rd generation)</small>]]" → "iPhone SE (3rd generation)". */
    public static function textoPlano(string $wiki): string
    {
        $t = preg_replace('/<ref[^>]*\/>|<ref.*?<\/ref>/s', '', $wiki);
        $t = preg_replace('/\{\{[^}]*\}\}/', '', $t);
        $t = preg_replace('/\[\[(?:[^|\]]*\|)?([^\]]*)\]\]/', '$1', $t);
        $t = preg_replace('/<br\s*\/?>/i', ' ', $t);
        $t = strip_tags($t);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/\s+/u', ' ', $t));
    }
}
