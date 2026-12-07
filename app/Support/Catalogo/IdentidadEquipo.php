<?php

namespace App\Support\Catalogo;

use App\Models\Dispositivo;
use Illuminate\Support\Collection;

/**
 * Cómo se identifica un modelo del catálogo al recibir un equipo (etapa 15).
 *
 * Tipo (celular, tablet, reloj inteligente, otro): el catálogo no tiene la columna, se
 * infiere de su nombre comercial (Tab, Pad, Watch, Band, TV…). Todo lo demás es celular.
 *
 * Variante de conectividad, solo con respaldo del catálogo (nunca se adivina):
 * - el nombre comercial dice 5G, o 4G/LTE;
 * - o el catálogo tiene el mismo modelo con «5G» como entrada aparte (con otros códigos
 *   técnicos): entonces el que no lo dice es la versión 4G. Ej.: «Galaxy A17» (SM-A175F)
 *   frente a «Galaxy A17 5G» (SM-A176B).
 * Si no hay forma de saberlo, la variante queda sin confirmar (null).
 *
 * Correcciones funcionales: si además existe «X 4G» (o «X LTE») como entrada propia, el
 * genérico «X» NO es la versión 4G (sería un duplicado de «X 4G»): queda sin variante y
 * se muestra con su propio nombre. Ej.: Redmi Note 11 / Redmi Note 11 4G / Redmi Note 11 5G.
 */
final class IdentidadEquipo
{
    public const TIPOS = ['celular', 'tablet', 'reloj', 'otro'];

    public static function tipo(string $modelo): string
    {
        $m = mb_strtolower($modelo);

        return match (true) {
            (bool) preg_match('/\b(smart)?watch|\bband\b|\bgalaxy fit\b|\bgear s\d?\b/u', $m) => 'reloj',
            (bool) preg_match('/\b(ipad|tab|tablet|pad|matepad|mediapad|mipad)\b|\btab\s?[a-z]?\d/u', $m) => 'tablet',
            (bool) preg_match('/\b(tv|box|stick|projector|chromebook|chromecast)\b/u', $m) => 'otro',
            default => 'celular',
        };
    }

    /** Variante explícita en el nombre comercial, o null. */
    public static function varianteDelNombre(string $modelo): ?string
    {
        return match (true) {
            (bool) preg_match('/\b5G\b/i', $modelo) => '5G',
            (bool) preg_match('/\b(4G|LTE)\b/i', $modelo) => '4G',
            default => null,
        };
    }

    /**
     * Variantes de varios dispositivos con una sola consulta (para el buscador).
     *
     * @param  Collection<int, Dispositivo>  $dispositivos
     * @return array<int, ?string> id => variante
     */
    public static function variantes(Collection $dispositivos): array
    {
        $sinNombre = $dispositivos->filter(fn (Dispositivo $d) => self::varianteDelNombre($d->modelo) === null);
        $hermanos = $sinNombre->isEmpty() ? collect() : Dispositivo::query()
            ->whereIn('modelo', $sinNombre->flatMap(fn (Dispositivo $d) => [$d->modelo.' 5G', $d->modelo.' 4G', $d->modelo.' LTE'])->unique()->values())
            ->get(['marca_id', 'modelo'])
            ->map(fn (Dispositivo $d) => $d->marca_id.'|'.mb_strtolower($d->modelo))
            ->flip();
        $tiene = fn (Dispositivo $d, string $sufijo) => $hermanos->has($d->marca_id.'|'.mb_strtolower($d->modelo.' '.$sufijo));

        return $dispositivos->mapWithKeys(fn (Dispositivo $d) => [
            $d->id => self::varianteDelNombre($d->modelo)
                ?? ($tiene($d, '5G') && ! $tiene($d, '4G') && ! $tiene($d, 'LTE') ? '4G' : null),
        ])->all();
    }

    public static function variante(Dispositivo $d): ?string
    {
        return self::variantes(collect([$d]))[$d->id];
    }

    /** Nombre comercial con la variante si no la dice: «Galaxy A17 4G». */
    public static function etiqueta(string $modelo, ?string $variante): string
    {
        return $variante !== null && self::varianteDelNombre($modelo) === null ? "{$modelo} {$variante}" : $modelo;
    }
}
