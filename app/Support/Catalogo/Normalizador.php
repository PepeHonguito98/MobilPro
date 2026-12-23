<?php

namespace App\Support\Catalogo;

/**
 * Reglas de normalización del catálogo de dispositivos.
 *
 * Principios:
 * - Las marcas solo se unen por alias declarados aquí (nada de "parecidos").
 * - El modelo comercial y el código técnico nunca se intercambian.
 * - La clave sirve para detectar duplicados por escritura; el texto original se conserva.
 */
class Normalizador
{
    /**
     * Patrón para un LIKE de «contiene»: escapa «%», «_» y el propio escape para que lo que escribe
     * el usuario se busque literal. La consulta debe llevar «LIKE ? ESCAPE '!'»: el escape explícito
     * rige igual en PostgreSQL y en SQLite (que no tiene escape por defecto).
     */
    public static function contiene(string $texto): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], self::plano($texto)).'%';
    }

    /**
     * Letras que el buscador no distingue de su vocal o consonante simple. Van también las mayúsculas: el LOWER de
     * SQLite solo pasa a minúsculas las letras ASCII.
     */
    private const SIN_ACENTOS = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u', 'Ü' => 'u', 'Ñ' => 'n',
    ];

    /** Texto para buscar: en minúsculas y sin acentos ni eñes («Cámara» → «camara», «Peña» → «pena»). */
    public static function plano(string $texto): string
    {
        return strtr(mb_strtolower($texto), self::SIN_ACENTOS);
    }

    /**
     * La expresión SQL de una columna (o de una concatenación) llevada al mismo criterio que plano(), para compararla
     * con el patrón de contiene(). Usa REPLACE anidados: igual en PostgreSQL y en SQLite, sin extensiones.
     */
    public static function columna(string $expresion): string
    {
        $sql = "LOWER({$expresion})";
        foreach (self::SIN_ACENTOS as $de => $a) {
            $sql = "REPLACE({$sql}, '{$de}', '{$a}')";
        }

        return $sql;
    }

    /**
     * Marca canónica => nombres exactos de "Retail Branding" en la fuente (sin distinguir mayúsculas).
     * Redmi, POCO y Xiaomi quedan separadas (así están en el inventario y en Google).
     */
    public const MARCAS = [
        'SAMSUNG' => ['samsung'],
        'MOTOROLA' => ['motorola'],
        'XIAOMI' => ['xiaomi'],
        'REDMI' => ['redmi'],
        'POCO' => ['poco'],
        'HUAWEI' => ['huawei'],
        'HONOR' => ['honor'],
        'ZTE' => ['zte'],
        'NUBIA' => ['nubia'],
        'TECNO' => ['tecno'],
        'INFINIX' => ['infinix'],
        'TCL' => ['tcl'],
        'ALCATEL' => ['tct (alcatel)', 'alcatel'],
        'OPPO' => ['oppo'],
        'VIVO' => ['vivo'],
        'REALME' => ['realme'],
        'LG' => ['lge', 'lg_electronics', 'lg electronics'],
        'NOKIA' => ['nokia'],
        'HMD' => ['hmd', 'hmd global'],
        'ONEPLUS' => ['oneplus'],
        'GOOGLE' => ['google'],
        'APPLE' => ['apple'],
    ];

    /** Palabras de marca o serie que se ignoran al comienzo del nombre para armar la clave. */
    public const PREFIJOS = [
        'SAMSUNG' => ['samsung', 'galaxy'],
        'MOTOROLA' => ['motorola', 'moto'],
        'XIAOMI' => ['xiaomi', 'mi'],
        'REDMI' => ['xiaomi', 'redmi'],
        'POCO' => ['xiaomi', 'poco'],
        'HUAWEI' => ['huawei'],
        'HONOR' => ['honor'],
        'ZTE' => ['zte'],
        'NUBIA' => ['zte', 'nubia'],
        'TECNO' => ['tecno'],
        'INFINIX' => ['infinix'],
        'TCL' => ['tcl'],
        'ALCATEL' => ['alcatel'],
        'OPPO' => ['oppo'],
        'VIVO' => ['vivo'],
        'REALME' => ['realme'],
        'LG' => ['lg'],
        'NOKIA' => ['nokia'],
        'HMD' => ['hmd'],
        'ONEPLUS' => ['oneplus'],
        'GOOGLE' => ['google'],
        'APPLE' => ['apple', 'iphone'],
    ];

    /** Marca del inventario => marca canónica del catálogo. */
    public const MARCA_INVENTARIO = [
        'IPHONE' => 'APPLE',
    ];

    /** Marcas relacionadas: una coincidencia en ellas nunca es "segura", solo "probable". */
    public const MARCAS_RELACIONADAS = [
        'HONOR' => ['HUAWEI'],
        'HUAWEI' => ['HONOR'],
        'REDMI' => ['XIAOMI', 'POCO'],
        'XIAOMI' => ['REDMI', 'POCO'],
        'POCO' => ['XIAOMI', 'REDMI'],
        'ZTE' => ['NUBIA'],
        'NUBIA' => ['ZTE'],
        'NOKIA' => ['HMD'],
        'HMD' => ['NOKIA'],
        'TCL' => ['ALCATEL'],
        'ALCATEL' => ['TCL'],
    ];

    /** Palabras que indican que no es un teléfono (tablet, TV, reloj, etc.). */
    private const NO_TELEFONO = '/(\b|[a-z])(tab|pad)\b|\b(tablet|tv|television|watch|chromebook|box|stick|projector|monitor|car|auto|band|dongle|kids)\b/i';

    /** Marca canónica para un "Retail Branding" de la fuente, o null si no está en el alcance. */
    public static function marca(string $retailBranding): ?string
    {
        $buscada = mb_strtolower(trim($retailBranding));

        foreach (self::MARCAS as $canonica => $nombres) {
            if (in_array($buscada, $nombres, true)) {
                return $canonica;
            }
        }

        return null;
    }

    /** Marca del inventario expresada como marca del catálogo. */
    public static function marcaDeInventario(string $marca): string
    {
        $marca = mb_strtoupper(trim($marca));

        return self::MARCA_INVENTARIO[$marca] ?? $marca;
    }

    /**
     * Clave de deduplicación de un modelo comercial dentro de su marca:
     * minúsculas, sin marca/serie al comienzo y sin espacios, guiones ni puntos.
     * "Redmi Note 8 pro" y "Redmi Note 8 Pro" → "note8pro". El "+" se conserva.
     */
    public static function clave(string $marca, string $nombre): string
    {
        $texto = mb_strtolower(trim($nombre));
        $texto = preg_replace('/[\x{00A0}\s]+/u', ' ', $texto);

        $prefijos = self::PREFIJOS[$marca] ?? [mb_strtolower($marca)];
        do {
            $antes = $texto;
            foreach ($prefijos as $p) {
                // Solo como palabra completa y si queda algo después ("Moto G84" sí, "Motorola" solo no).
                if (preg_match('/^'.preg_quote($p, '/').'\s+\S/u', $texto)) {
                    $texto = preg_replace('/^'.preg_quote($p, '/').'\s+/u', '', $texto);
                }
            }
        } while ($texto !== $antes);

        return preg_replace('/[^a-z0-9+]/u', '', $texto);
    }

    /** Variante de la clave para comparar "probables": sin 4G/5G/LTE al final y con "+" = "plus". */
    public static function claveFlexible(string $clave): string
    {
        $clave = str_replace('+', 'plus', $clave);

        return preg_replace('/(4g|5g|lte)$/', '', $clave) ?: $clave;
    }

    /**
     * ¿El campo "Model" de la fuente es un código técnico?
     * Debe tener letras y números, sin espacios, y no ser el nombre comercial ni el codename.
     * "SM-A135F", "JKM-LX1", "XT2347-1", "M1908C3JGG" → sí. "Redmi Note 8", "GINKGO", "moto g84 5G" → no.
     */
    public static function pareceCodigo(string $model, string $marketingName, string $device, string $marca): bool
    {
        $model = trim($model);

        if ($model === '' || preg_match('/\s/u', $model) || mb_strlen($model) < 3 || mb_strlen($model) > 30) {
            return false;
        }
        if (! preg_match('/\d/', $model) || ! preg_match('/[a-z]/i', $model)) {
            return false;
        }

        $plano = fn (string $s) => preg_replace('/[^a-z0-9+]/', '', mb_strtolower($s));
        $m = $plano($model);

        if ($m === $plano($device) || $m === $plano($marketingName) || $m === self::clave($marca, $marketingName)) {
            return false;
        }

        return true;
    }

    /** Código técnico normalizado (mismo criterio que DispositivoCodigo::normalizar). */
    public static function codigo(string $codigo): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', $codigo));
    }

    public static function esNoTelefono(string $nombre): bool
    {
        return (bool) preg_match(self::NO_TELEFONO, $nombre);
    }
}
