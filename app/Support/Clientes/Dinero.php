<?php

namespace App\Support\Clientes;

/**
 * Importes exactos como texto decimal con 2 decimales ("15000.00", "-2500.50"),
 * con BCMath: nunca se hacen cuentas de dinero con float.
 */
final class Dinero
{
    /** Valor de la base (texto en PostgreSQL; número en SQLite) → "1234.50". */
    public static function normalizar(mixed $valor): string
    {
        if ($valor === null || $valor === '') {
            return '0.00';
        }
        if (is_int($valor)) {
            return $valor.'.00';
        }
        if (is_float($valor)) { // solo SQLite (tests): importes de 2 decimales, sin pérdida
            return number_format($valor, 2, '.', '');
        }

        return bcadd((string) $valor, '0', 2);
    }

    /** Lo que escribe el usuario ("20000", "20000,5", "20000.50") → "20000.50", o null si no es un importe. */
    public static function desdeEntrada(mixed $valor): ?string
    {
        if ($valor !== null && ! is_scalar($valor)) {
            return null;
        }

        $texto = str_replace(' ', '', trim((string) $valor));
        if (preg_match('/^\d+,\d{1,2}$/', $texto)) {
            $texto = str_replace(',', '.', $texto);
        }

        return preg_match('/^\d{1,12}(\.\d{1,2})?$/', $texto) ? bcadd($texto, '0', 2) : null;
    }

    public static function sumar(string $a, string $b): string
    {
        return bcadd($a, $b, 2);
    }

    public static function restar(string $a, string $b): string
    {
        return bcsub($a, $b, 2);
    }

    /** a × b redondeado a centavos (mitad hacia arriba), ej. cantidad 1.5 × precio 999.99. */
    public static function multiplicar(string $a, string $b): string
    {
        return self::redondear(bcmul($a, $b, 6));
    }

    /** a × b ÷ c redondeado a centavos (prorrateos). */
    public static function prorratear(string $a, string $b, string $c): string
    {
        return bccomp($c, '0', 2) === 0 ? '0.00' : self::redondear(bcdiv(bcmul($a, $b, 6), $c, 6));
    }

    private static function redondear(string $valor): string
    {
        return bcadd($valor, str_starts_with($valor, '-') ? '-0.005' : '0.005', 2);
    }

    public static function comparar(string $a, string $b): int
    {
        return bccomp($a, $b, 2);
    }

    /** El menor de dos importes. */
    public static function minimo(string $a, string $b): string
    {
        return self::comparar($a, $b) <= 0 ? self::normalizar($a) : self::normalizar($b);
    }

    public static function esPositivo(string $a): bool
    {
        return bccomp($a, '0', 2) > 0;
    }

    public static function negar(string $a): string
    {
        return bcsub('0', $a, 2);
    }

    /** "15000.50" → "$ 15.000,50" (para mensajes). */
    public static function formatear(string $importe): string
    {
        $importe = self::normalizar($importe);
        $negativo = str_starts_with($importe, '-');
        [$entero, $decimales] = explode('.', ltrim($importe, '-'));
        $entero = strrev(implode('.', str_split(strrev($entero), 3)));

        return ($negativo ? '-' : '').'$ '.$entero.','.$decimales;
    }
}
