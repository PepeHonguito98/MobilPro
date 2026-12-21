<?php

namespace App\Support;

use App\Models\Cliente;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Números comerciales correlativos, sin año (etapa 16B):
 *
 * - OR-F-000001: orden de reparación de un cliente minorista.
 * - OR-M-000001: orden de reparación de un cliente mayorista.
 * - VT-000001: venta.
 * - OC-000001: orden de compra. Convención reservada: el módulo de compras no existe todavía
 *   y esta serie no se usa en ningún lado.
 *
 * Cada serie tiene su propio contador en la tabla "numeradores" de la base en uso. La base
 * real y la de demostración tienen tablas separadas: usan los mismos formatos pero nunca
 * comparten contadores (no hay prefijo DEMO).
 *
 * Garantías:
 * - La fila de la serie se bloquea (SELECT … FOR UPDATE) hasta el final de la transacción de
 *   quien pide el número: dos operaciones simultáneas nunca reciben el mismo.
 * - El contador solo avanza: un número asignado no se reutiliza.
 * - Al crear el contador de una serie (primera vez, o si la fila faltara) arranca desde el
 *   mayor número ya usado con ese prefijo, así nunca repite uno existente.
 * - No depende del id de PostgreSQL, del año ni de la hora del navegador.
 * - Los números son únicos en la base (índices únicos en órdenes, ventas y reservas).
 *
 * Debe llamarse dentro de la transacción que guarda el registro.
 */
final class Numerador
{
    public const ORDEN_MINORISTA = 'OR-F';

    public const ORDEN_MAYORISTA = 'OR-M';

    public const VENTA = 'VT';

    /** Pedidos de clientes (seña por algo que no hay en stock). */
    public const PEDIDO = 'PD';

    /** Órdenes de compra: la lista que alguien se lleva para salir a comprar. */
    public const COMPRA = 'OC';

    /** Series en uso => tablas donde ya pueden existir números de esa serie. */
    public const SERIES = [
        self::ORDEN_MINORISTA => ['ordenes_reparacion', 'orden_reservas'],
        self::ORDEN_MAYORISTA => ['ordenes_reparacion', 'orden_reservas'],
        self::VENTA => ['ventas'],
        self::PEDIDO => ['pedidos'],
        self::COMPRA => ['ordenes_compra'],
    ];

    /** Serie de una orden según la categoría del cliente guardada en la orden. */
    public static function serieDeOrden(?string $categoria): string
    {
        return match ($categoria) {
            'minorista' => self::ORDEN_MINORISTA,
            'mayorista' => self::ORDEN_MAYORISTA,
            default => throw new InvalidArgumentException('La orden necesita la categoría del cliente (minorista o mayorista) para numerarse.'),
        };
    }

    /** ¿La categoría alcanza para numerar una orden? */
    public static function categoriaValida(?string $categoria): bool
    {
        return array_key_exists((string) $categoria, Cliente::CATEGORIAS);
    }

    public static function formato(string $serie, int $numero): string
    {
        return sprintf('%s-%06d', $serie, $numero);
    }

    public static function siguiente(string $serie, ?Connection $db = null): string
    {
        if (! array_key_exists($serie, self::SERIES)) {
            throw new InvalidArgumentException("Serie de numeración desconocida: {$serie}.");
        }
        $db ??= DB::connection();

        return $db->transaction(function () use ($db, $serie) {
            $fila = $db->table('numeradores')->where('clave', $serie)->lockForUpdate()->first();
            if ($fila === null) {
                $db->table('numeradores')->insertOrIgnore([
                    'clave' => $serie, 'ultimo' => self::mayorUsado($serie, $db), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $fila = $db->table('numeradores')->where('clave', $serie)->lockForUpdate()->first();
            }
            $ultimo = (int) $fila->ultimo + 1;
            $db->table('numeradores')->where('clave', $serie)->update(['ultimo' => $ultimo, 'updated_at' => now()]);

            return self::formato($serie, $ultimo);
        });
    }

    /** Mayor número ya usado con el prefijo de la serie (0 si no hay ninguno). */
    public static function mayorUsado(string $serie, ?Connection $db = null): int
    {
        $db ??= DB::connection();
        $patron = '/^'.preg_quote($serie, '/').'-(\d+)$/';
        $mayor = 0;
        foreach (self::SERIES[$serie] ?? [] as $tabla) {
            foreach ($db->table($tabla)->where('numero', 'like', $serie.'-%')->pluck('numero') as $numero) {
                if (preg_match($patron, (string) $numero, $m)) {
                    $mayor = max($mayor, (int) $m[1]);
                }
            }
        }

        return $mayor;
    }

    /**
     * Siguiente número de un contador propio (por ejemplo «CAJA-SAM», los códigos de caja de una marca). Mismas
     * garantías que siguiente(): fila bloqueada hasta el final de la transacción y el contador solo avanza. Si el
     * contador no existe o quedó atrás, arranca desde $mayorUsado (el mayor número que ya existe en los datos).
     */
    public static function siguienteDe(string $clave, int $mayorUsado, ?Connection $db = null): int
    {
        $db ??= DB::connection();

        return $db->transaction(function () use ($db, $clave, $mayorUsado) {
            $ultimo = max(self::bloquear($clave, $mayorUsado, $db), $mayorUsado) + 1;
            $db->table('numeradores')->where('clave', $clave)->update(['ultimo' => $ultimo, 'updated_at' => now()]);

            return $ultimo;
        });
    }

    /** Lleva un contador propio al menos hasta $numero (nunca lo hace retroceder). */
    public static function alcanzar(string $clave, int $numero, ?Connection $db = null): void
    {
        $db ??= DB::connection();

        $db->transaction(function () use ($db, $clave, $numero) {
            if (self::bloquear($clave, $numero, $db) < $numero) {
                $db->table('numeradores')->where('clave', $clave)->update(['ultimo' => $numero, 'updated_at' => now()]);
            }
        });
    }

    /** Bloquea la fila del contador (la crea con $inicial si falta) y devuelve su último número. */
    private static function bloquear(string $clave, int $inicial, Connection $db): int
    {
        $fila = $db->table('numeradores')->where('clave', $clave)->lockForUpdate()->first();
        if ($fila === null) {
            $db->table('numeradores')->insertOrIgnore([
                'clave' => $clave, 'ultimo' => $inicial, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $fila = $db->table('numeradores')->where('clave', $clave)->lockForUpdate()->first();
        }

        return (int) $fila->ultimo;
    }
}
