<?php

namespace App\Support\Ajustes;

/**
 * P02: cálculos de color de la identidad visual (contraste WCAG y ajustes por modo).
 * El mismo algoritmo vive en resources/js/lib/tema.ts para la vista previa: si se cambia
 * uno, se cambia el otro (lo comprueba tests/Feature/P02IdentidadVisualTest.php con
 * valores fijos).
 *
 * - Las mezclas son en sRGB, por pasos de 4 %, para que PHP y TypeScript den el mismo hex.
 * - En modo oscuro, un principal muy oscuro (por ejemplo el azul marino de la marca) se
 *   aclara hasta una luminancia de 0,135: sigue llevando texto blanco con contraste 5,6:1
 *   y se distingue del fondo oscuro (3:1).
 * - El color de acento como texto se oscurece (modo claro) o se aclara (modo oscuro) hasta
 *   llegar a 4,5:1 contra el fondo; como relleno se usa tal cual.
 */
final class ColorMarca
{
    /** Fondo de tarjetas en modo oscuro (--color-superficie de tema-oscuro.css). */
    public const SUPERFICIE_OSCURA = '#101828';

    public const LUMINANCIA_MINIMA_OSCURO = 0.135;

    /** @return array{0: int, 1: int, 2: int} */
    public static function rgb(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    /** @param  array{0: int, 1: int, 2: int}  $rgb */
    public static function hex(array $rgb): string
    {
        return sprintf('#%02x%02x%02x', ...$rgb);
    }

    public static function luminancia(string $hex): float
    {
        $canal = function (int $v): float {
            $c = $v / 255;

            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        [$r, $g, $b] = self::rgb($hex);

        return 0.2126 * $canal($r) + 0.7152 * $canal($g) + 0.0722 * $canal($b);
    }

    public static function contraste(string $a, string $b): float
    {
        $la = self::luminancia($a);
        $lb = self::luminancia($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** Mezcla en sRGB: $t = 0 deja el color, $t = 1 da el destino. */
    public static function mezclar(string $hex, string $destino, float $t): string
    {
        $a = self::rgb($hex);
        $b = self::rgb($destino);

        return self::hex(array_map(fn ($i) => (int) round($a[$i] + ($b[$i] - $a[$i]) * $t), [0, 1, 2]));
    }

    /** Principal para modo oscuro: igual, o aclarado lo justo para distinguirse del fondo. */
    public static function principalOscuro(string $hex): string
    {
        for ($paso = 0; $paso <= 25; $paso++) {
            $color = self::mezclar($hex, '#ffffff', $paso * 0.04);
            if (self::luminancia($color) >= self::LUMINANCIA_MINIMA_OSCURO) {
                return $color;
            }
        }

        return '#ffffff';
    }

    /** Color para escribir con el acento sobre el fondo dado, con 4,5:1 como mínimo. */
    public static function textoLegible(string $hex, string $fondo): string
    {
        $hacia = self::luminancia($fondo) > 0.18 ? '#000000' : '#ffffff';
        for ($paso = 0; $paso <= 25; $paso++) {
            $color = self::mezclar($hex, $hacia, $paso * 0.04);
            if (self::contraste($color, $fondo) >= 4.5) {
                return $color;
            }
        }

        return $hacia;
    }
}
