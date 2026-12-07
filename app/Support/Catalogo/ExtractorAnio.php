<?php

namespace App\Support\Catalogo;

/**
 * Saca el AÑO DE LANZAMIENTO COMERCIAL de un texto de fecha de una fuente
 * (campo "released" de la ficha de Wikipedia, fila "Released" de la tabla de iPhone).
 *
 * Reglas (no se inventa ni se adivina):
 * - Solo se usa texto de lanzamiento; si menciona "announced" se descarta,
 *   para no confundir anuncio con lanzamiento.
 * - "TBA", "upcoming", "cancelled", "unreleased" → sin dato.
 * - Un año futuro (posterior al actual) → sin dato (todavía no se lanzó).
 * - Un solo modelo con varias fechas (ej. "16 GB: 2015; 32 GB: 2016" o lanzamientos
 *   por región): el lanzamiento comercial del modelo es la PRIMERA → año más antiguo.
 * - Varios modelos en la misma ficha con fechas de años distintos: no se sabe cuál
 *   corresponde a cuál → sin dato (conflicto).
 */
class ExtractorAnio
{
    /** Primer año aceptado (no había smartphones antes). */
    public const MINIMO = 1990;

    /**
     * @param  bool  $unSoloModelo  true si el texto describe un único modelo comercial
     * @return array{anio: ?int, motivo: string}
     */
    public static function deTexto(string $texto, bool $unSoloModelo, ?int $anioActual = null): array
    {
        $anioActual ??= (int) now()->format('Y');
        $plano = mb_strtolower(trim($texto));

        if ($plano === '') {
            return ['anio' => null, 'motivo' => 'la fuente no informa fecha de lanzamiento'];
        }
        if (str_contains($plano, 'announc')) {
            return ['anio' => null, 'motivo' => 'el texto mezcla anuncio y lanzamiento'];
        }
        if (preg_match('/\b(tba|tbd|upcoming|cancel+ed|unreleased|not released|never released)\b/', $plano)) {
            return ['anio' => null, 'motivo' => 'no lanzado o fecha sin confirmar'];
        }

        // Años de 4 cifras plausibles (19xx/20xx).
        preg_match_all('/(?<!\d)(19[89]\d|20[0-9]\d)(?!\d)/', $plano, $m);
        $anios = array_values(array_unique(array_map('intval', $m[1])));
        $anios = array_values(array_filter($anios, fn ($a) => $a >= self::MINIMO));

        if ($anios === []) {
            return ['anio' => null, 'motivo' => 'la fecha no tiene un año reconocible'];
        }

        sort($anios);
        $primero = $anios[0];

        if (count($anios) > 1 && ! $unSoloModelo) {
            return ['anio' => null, 'motivo' => 'la ficha cubre varios modelos con años distintos ('.implode(', ', $anios).')'];
        }
        if ($primero > $anioActual) {
            return ['anio' => null, 'motivo' => "fecha futura ({$primero}): todavía no lanzado"];
        }

        return ['anio' => $primero, 'motivo' => count($anios) > 1 ? 'primera de varias fechas del mismo modelo' : 'fecha de lanzamiento'];
    }
}
