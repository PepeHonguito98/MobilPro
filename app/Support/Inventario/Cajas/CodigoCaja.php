<?php

namespace App\Support\Inventario\Cajas;

/**
 * Formato del código de caja de un módulo: PREFIJO-NÚMERO[/SUFIJO][-EXTRA].
 *
 *   SAM-001      Galaxy A01 (sin calidad, sin marco)
 *   SAM-001/M    Galaxy A01 C/M
 *   SAM-001/OM   Galaxy A01 OLED C/M
 *   APP-012/O-BLA  si dos artículos del mismo modelo y la misma variante solo cambian de color
 *
 * - El PREFIJO es de la marca (marcas.prefijo_caja).
 * - El NÚMERO es del modelo (dispositivo principal) dentro de la marca: todas sus variantes lo comparten.
 * - El SUFIJO dice la calidad (O = OLED, I = INCELL, G = ORIGINAL) y si es con marco (M).
 * - El EXTRA solo aparece cuando hace falta para que el código no se repita.
 */
final class CodigoCaja
{
    /** Letra de cada calidad en el sufijo. */
    public const LETRAS_CALIDAD = ['OLED' => 'O', 'INCELL' => 'I', 'ORIGINAL' => 'G'];

    /** Letra de «con marco». */
    public const LETRA_MARCO = 'M';

    /** Cifras mínimas del número (001). */
    public const CIFRAS = 3;

    public const PATRON = '/^([A-Z0-9]{2,5})-(\d{3,4})(?:\/([A-Z]{1,2}))?(?:-([A-Z0-9]{1,4}))?$/';

    /** «O», «OM», «M» o «» (sin calidad y sin marco). */
    public static function sufijo(?string $calidad, bool $conMarco): string
    {
        return (self::LETRAS_CALIDAD[$calidad ?? ''] ?? '').($conMarco ? self::LETRA_MARCO : '');
    }

    public static function formato(string $prefijo, int $numero, string $sufijo = '', string $extra = ''): string
    {
        return $prefijo.'-'.str_pad((string) $numero, self::CIFRAS, '0', STR_PAD_LEFT)
            .($sufijo !== '' ? '/'.$sufijo : '')
            .($extra !== '' ? '-'.$extra : '');
    }

    /** Pasa a mayúsculas y quita espacios; null si queda vacío. */
    public static function normalizar(?string $codigo): ?string
    {
        $codigo = mb_strtoupper(preg_replace('/\s+/u', '', (string) $codigo));

        return $codigo === '' ? null : $codigo;
    }

    public static function valido(string $codigo): bool
    {
        return preg_match(self::PATRON, $codigo) === 1;
    }

    /**
     * Partes de un código válido; null si no lo es.
     *
     * @return array{prefijo: string, numero: int, sufijo: string, extra: string}|null
     */
    public static function partes(?string $codigo): ?array
    {
        if ($codigo === null || preg_match(self::PATRON, $codigo, $m) !== 1) {
            return null;
        }

        return ['prefijo' => $m[1], 'numero' => (int) $m[2], 'sufijo' => $m[3] ?? '', 'extra' => $m[4] ?? ''];
    }

    /**
     * Clave para ordenar códigos: prefijo, número, y dentro del número primero sin sufijo, después M, O, OM, I, IM, G, GM.
     */
    public static function claveOrden(string $codigo): string
    {
        $p = self::partes($codigo);
        if ($p === null) {
            return 'ZZZZZ|'.$codigo;
        }
        $orden = ['' => 0, 'M' => 1, 'O' => 2, 'OM' => 3, 'I' => 4, 'IM' => 5, 'G' => 6, 'GM' => 7];

        return sprintf('%s|%06d|%d|%s', $p['prefijo'], $p['numero'], $orden[$p['sufijo']] ?? 9, $p['extra']);
    }
}
