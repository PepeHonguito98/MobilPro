<?php

namespace App\Support\Finanzas\Contabilizadores;

use App\Support\Clientes\Dinero;
use App\Support\Esquema\RetirosMercaderia;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Support\Facades\DB;

/**
 * Asientos de las compras, devoluciones y notas de crédito de proveedores. Los pagos y cobros
 * salen por la caja (ContabilizadorCaja), salvo el pago con un retiro de caja: el dinero ya salió con el retiro, así
 * que cancela la deuda contra «Fondos a rendir». Una reversión del movimiento revierte su asiento.
 */
final class ContabilizadorProveedores
{
    public static function ejecutar(ContextoSincronizacion $c): void
    {
        $pagosConRetiro = RetirosMercaderia::conCuentaProveedor()
            ? DB::table('retiro_rendiciones')->whereNotNull('proveedor_pago_id')->whereNull('revierte_id')->pluck('proveedor_pago_id')->flip()->all() : [];
        foreach (DB::table('proveedor_movimientos as m')->join('proveedores as p', 'p.id', '=', 'm.proveedor_id')->orderBy('m.id')
            ->get(['m.id', 'm.tipo', 'm.fecha', 'm.importe', 'm.revierte_id', 'p.nombre']) as $m) {
            $imp = Dinero::normalizar((string) $m->importe);
            if (in_array($m->tipo, ['compra', 'devolucion', 'nota_credito'], true)) {
                $lineas = $m->tipo === 'compra'
                    ? [[Contabilidad::cuenta('mercaderias'), $imp, '0'], [Contabilidad::cuenta('proveedores'), '0', $imp]]
                    : [[Contabilidad::cuenta('proveedores'), $imp, '0'], [Contabilidad::cuenta('mercaderias'), '0', $imp]];
                $c->crear("proveedor:{$m->id}", $c->dia($m->fecha), ucfirst(str_replace('_', ' ', $m->tipo))." · {$m->nombre}", $lineas);
            } elseif ($m->tipo === 'pago' && isset($pagosConRetiro[$m->id])) {
                $c->crear("proveedor:{$m->id}", $c->dia($m->fecha), "Pago con un retiro de caja · {$m->nombre}",
                    [[Contabilidad::cuenta('proveedores'), $imp, '0'], [Contabilidad::cuenta('fondos_a_rendir'), '0', $imp]]);
            } elseif ($m->tipo === 'reversion') {
                $c->revertir("proveedor:{$m->revierte_id}", "proveedor:{$m->id}", "Reversión en la cuenta de {$m->nombre}", $c->dia($m->fecha));
            }
        }
    }
}
