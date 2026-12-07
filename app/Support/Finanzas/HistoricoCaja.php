<?php

namespace App\Support\Finanzas;

use App\Support\Clientes\CuentaCorriente;
use Illuminate\Database\Connection;
use Illuminate\Support\Carbon;

/**
 * Pasa los registros de dinero anteriores a la etapa 17A al libro de caja, sin inventar:
 *
 * - Pagos de ventas (venta_pagos): con su medio, que siempre se guardó estructurado.
 * - Pagos y señas de órdenes (cuenta corriente con origen orden): el medio solo si quedó
 *   escrito exactamente como «Medio: <nombre>»; si no, queda «sin informar».
 * - Devoluciones de dinero (de órdenes y manuales) y pagos manuales en cuenta corriente:
 *   medio sin informar (nunca se registró).
 * - Reversiones de cualquiera de esos movimientos, como reversión de caja.
 *
 * No pasan: cargos, ajustes y «dinero a favor» manual (no son dinero que entró o salió),
 * ni los reintegros de ventas anuladas sin cliente (nunca se registraron).
 * Idempotente: lo ya importado (por referencia) no se repite.
 */
final class HistoricoCaja
{
    /** @return array{filas: int} */
    public static function importar(Connection $db): array
    {
        if (! $db->getSchemaBuilder()->hasTable('caja_movimientos') || ! $db->getSchemaBuilder()->hasTable('cliente_movimientos')) {
            return ['filas' => 0];
        }
        $medios = $db->table('medios_pago')->pluck('clave', 'nombre')->all(); // nombre => clave
        $claves = array_flip($medios);
        $filas = 0;
        $ahora = now();

        $insertar = function (array $f) use ($db, &$filas, $ahora) {
            $existe = $db->table('caja_movimientos')->where('referencia_type', $f['referencia_type'])->where('referencia_id', $f['referencia_id'])
                ->where('tipo', $f['tipo'])->exists();
            if ($existe) {
                return null;
            }
            $filas++;

            return $db->table('caja_movimientos')->insertGetId($f + [
                'historico' => true, 'observaciones' => null, 'autorizado_por' => null, 'operacion' => null, 'revierte_id' => null,
                'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
        };

        $db->transaction(function () use ($db, $insertar, $claves, $medios) {
            // 1. Pagos de ventas.
            $pagos = $db->table('venta_pagos')->join('ventas', 'ventas.id', '=', 'venta_pagos.venta_id')->orderBy('venta_pagos.id')
                ->get(['venta_pagos.*', 'ventas.numero']);
            foreach ($pagos as $p) {
                $insertar([
                    'fecha' => self::local($p->created_at), 'tipo' => 'cobro_venta', 'sentido' => 1, 'importe' => $p->importe,
                    'medio' => isset($claves[$p->medio]) ? $p->medio : null, 'concepto' => "Pago venta {$p->numero}", 'user_id' => $p->user_id,
                    'origen_type' => 'venta', 'origen_id' => $p->venta_id, 'referencia_type' => 'venta_pago', 'referencia_id' => $p->id,
                    'cliente_movimiento_id' => $p->movimiento_id,
                ]);
            }

            // 2. Movimientos de cuenta corriente que movieron dinero.
            $movs = $db->table('cliente_movimientos')->where('tipo', '!=', 'reversion')->orderBy('id')->get();
            foreach ($movs as $m) {
                $tipo = match (true) {
                    $m->origen_type === 'orden' && in_array($m->tipo, ['pago', 'credito'], true) => 'cobro_orden',
                    $m->origen_type === 'orden' && $m->tipo === 'devolucion' => 'devolucion_orden',
                    $m->origen_type === null && $m->tipo === 'pago' => 'cobro_cuenta',
                    $m->origen_type === null && $m->tipo === 'devolucion' => 'devolucion_cuenta',
                    default => null,
                };
                if ($tipo === null) {
                    continue;
                }
                $medio = null;
                if ($tipo === 'cobro_orden' && is_string($m->observaciones) && preg_match('/^Medio: (.+)$/u', trim($m->observaciones), $x)) {
                    $medio = $medios[$x[1]] ?? null;
                }
                $insertar([
                    'fecha' => $m->fecha, 'tipo' => $tipo, 'sentido' => Caja::TIPOS[$tipo]['sentido'], 'importe' => $m->importe, 'medio' => $medio,
                    'concepto' => $m->concepto, 'user_id' => $m->user_id, 'origen_type' => $m->origen_type ?? 'cliente',
                    'origen_id' => $m->origen_id ?? $m->cliente_id, 'referencia_type' => 'cliente_movimiento', 'referencia_id' => $m->id,
                    'cliente_movimiento_id' => $m->id,
                ]);
            }

            // 3. Reversiones de esos movimientos.
            $reversiones = $db->table('cliente_movimientos')->where('tipo', 'reversion')->orderBy('id')->get();
            foreach ($reversiones as $r) {
                $caja = $db->table('caja_movimientos')->where('cliente_movimiento_id', $r->movimiento_revertido_id)->where('tipo', '!=', 'reversion')->first();
                if (! $caja || $db->table('caja_movimientos')->where('revierte_id', $caja->id)->exists()) {
                    continue;
                }
                $insertar([
                    'fecha' => $r->fecha, 'tipo' => 'reversion', 'sentido' => -$caja->sentido, 'importe' => $caja->importe, 'medio' => $caja->medio,
                    'concepto' => mb_substr("Reversión de #{$caja->id}: {$caja->concepto}", 0, 197), 'user_id' => $r->user_id,
                    'origen_type' => $caja->origen_type, 'origen_id' => $caja->origen_id, 'referencia_type' => 'cliente_movimiento', 'referencia_id' => $r->id,
                    'cliente_movimiento_id' => $r->id, 'revierte_id' => $caja->id,
                ]);
            }
        });

        return ['filas' => $filas];
    }

    /** created_at se guarda en UTC; la fecha de caja va en hora de Argentina. */
    private static function local(?string $utc): string
    {
        return Carbon::parse($utc ?? 'now', 'UTC')->setTimezone(CuentaCorriente::ZONA)->format('Y-m-d H:i:s');
    }
}
