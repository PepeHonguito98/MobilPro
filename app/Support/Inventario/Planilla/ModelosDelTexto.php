<?php

namespace App\Support\Inventario\Planilla;

/**
 * Separa en modelos el texto de un artículo que todavía no tiene compatibilidades cargadas:
 *
 *   "A02S/A03S (HQ50S-SLC50)"     → "A02S (HQ50S-SLC50)", "A03S (HQ50S-SLC50)"
 *   "IPHONE 12/12 PRO FOXCONN"    → "IPHONE 12 FOXCONN", "IPHONE 12 PRO FOXCONN"
 *   "REDMI NOTE 11 5G/11T (BN5C)" → "REDMI NOTE 11 5G (BN5C)", "REDMI NOTE 11T (BN5C)"
 *
 * Es una lectura del texto: en cuanto al artículo se le cargan los modelos compatibles, se usan esos.
 */
final class ModelosDelTexto
{
    /** Lo que va al final y vale para todos: código de batería, fabricante o marco. */
    private const FINAL = '~\s+(\([^)]*\)|BA\d{3}|FOXCONN|C¦M)$~u';

    /** Líneas que se escriben una sola vez, al principio («REDMI 9A/9C»). */
    private const LINEAS = ['IPHONE', 'XIAOMI', 'REDMI', 'POCO', 'REALME'];

    /** @return list<string> */
    public static function separar(string $texto): array
    {
        $texto = trim((string) preg_replace('/\s+/u', ' ', mb_strtoupper($texto)));
        $base = str_replace('C/M', 'C¦M', $texto); // «con marco» no separa
        $final = '';
        while (preg_match(self::FINAL, $base, $m)) {
            $final = ' '.$m[1].$final;
            $base = mb_substr($base, 0, -mb_strlen($m[0]));
        }
        $partes = array_values(array_filter(array_map('trim', explode('/', $base)), fn (string $p) => $p !== ''));
        // Una parte que es un código («40 SE/TLP049C8») no es otro modelo.
        if (count($partes) < 2 || preg_grep('/^[A-Z]{3,}\d{3,}\w*$/', $partes) !== []) {
            return [$texto];
        }

        $linea = strtok($partes[0], ' ');
        $linea = in_array($linea, self::LINEAS, true) ? $linea : null;
        $modelos = array_map(function (string $p) use ($linea, $partes) {
            $empieza = strtok($p, ' ');
            if ($linea === null || in_array($empieza, self::LINEAS, true)) {
                return $p;
            }
            $nota = ctype_digit($p[0]) && str_starts_with($partes[0], "{$linea} NOTE ") ? 'NOTE ' : '';

            return "{$linea} {$nota}{$p}";
        }, $partes);

        return array_values(array_unique(array_map(fn (string $m) => str_replace('C¦M', 'C/M', $m.$final), $modelos)));
    }
}
