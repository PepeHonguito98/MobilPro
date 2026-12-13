<?php

namespace App\Support\Finanzas\Contabilizadores;

use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Support\Facades\DB;

/**
 * Asientos de las compras, devoluciones y notas de crédito de proveedores. Los pagos y cobros
 * salen por la caja (ContabilizadorCaja). Una reversión del movimiento revierte su asiento.
 */
final class ContabilizadorProveedores
{
    public static function ejecutar(ContextoSincronizacion $c): void
    {
        foreach (DB::table('proveedor_movimientos as m')->join('proveedores as p', 'p.id', '=', 'm.proveedor_id')->orderBy('m.id')
            ->get(['m.id', 'm.tipo', 'm.fecha', 'm.importe', 'm.revierte_id', 'p.nombre']) as $m) {
            $imp = Dinero::normalizar((string) $m->importe);
            if (in_array($m->tipo, ['compra', 'devolucion', 'nota_credito'], true)) {
                $lineas = $m->tipo === 'compra'
                    ? [[Contabilidad::cuenta('mercaderias'), $imp, '0'], [Contabilidad::cuenta('proveedores'), '0', $imp]]
                    : [[Contabilidad::cuenta('proveedores'), $imp, '0'], [Contabilidad::cuenta('mercaderias'), '0', $imp]];
                $c->crear("proveedor:{$m->id}", $c->dia($m->fecha), ucfirst(str_replace('_', ' ', $m->tipo))." · {$m->nombre}", $lineas);
            } elseif ($m->tipo === 'reversion') {
                $c->revertir("proveedor:{$m->revierte_id}", "proveedor:{$m->id}", "Reversión en la cuenta de {$m->nombre}", $c->dia($m->fecha));
            }
        }
    }
}
