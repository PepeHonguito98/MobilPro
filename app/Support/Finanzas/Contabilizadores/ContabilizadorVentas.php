<?php

namespace App\Support\Finanzas\Contabilizadores;

use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa22;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Support\Facades\DB;

/**
 * Asientos de las ventas (reconocimiento, costo y anulación) y de sus devoluciones.
 * Criterio de gestión: la venta se reconoce al registrarse (Clientes contra Ventas); el costo
 * se asienta solo si la línea guardó su costo. No es un criterio fiscal.
 */
final class ContabilizadorVentas
{
    public static function ejecutar(ContextoSincronizacion $c): void
    {
        $etapa22 = Etapa22::migrada();
        // MODO AVATAR: diferencias de importe de cada venta («avatar_venta:{venta}:{azar}»).
        $corregidas = collect(array_keys($c->hechos))->filter(fn ($k) => str_starts_with((string) $k, 'avatar_venta:'))->groupBy(fn ($k) => (int) explode(':', $k)[1]);

        // Ventas, su costo y su anulación.
        foreach (DB::table('ventas')->orderBy('id')->get(['id', 'numero', 'fecha', 'total', 'estado', 'anulada_at']) as $v) {
            $total = Dinero::normalizar((string) $v->total);
            $c->crear("venta:{$v->id}", $c->dia($v->fecha), "Venta {$v->numero}", [[Contabilidad::cuenta('clientes'), $total, '0'], [Contabilidad::cuenta('ventas'), '0', $total]]);
            $costo = $c->hecho("cmv_venta:{$v->id}") ? '0' : ContextoSincronizacion::costoLineas(DB::table('venta_detalles')->where('venta_id', $v->id)->get(['cantidad', 'costo_unitario']));
            $c->crear("cmv_venta:{$v->id}", $c->dia($v->fecha), "Costo de la venta {$v->numero}", [[Contabilidad::cuenta('cmv'), $costo, '0'], [Contabilidad::cuenta('mercaderias'), '0', $costo]]);
            if ($v->estado === 'anulada') {
                $fechaAn = $v->anulada_at ? $c->deUtc($v->anulada_at) : $c->dia($v->fecha);
                $c->revertir("venta:{$v->id}", "venta_anulada:{$v->id}", "Venta {$v->numero} anulada", $fechaAn);
                $c->revertir("cmv_venta:{$v->id}", "cmv_anulada:{$v->id}", "Venta {$v->numero} anulada", $fechaAn);
                // MODO AVATAR: también las diferencias de importe que se le corrigieron.
                foreach ($corregidas[$v->id] ?? [] as $orig) {
                    $c->revertir($orig, str_replace('avatar_venta:', 'avatar_venta_anulada:', $orig), "Venta {$v->numero} anulada", $fechaAn);
                }
            }
        }

        // Devoluciones de ventas (valor devuelto y costo que vuelve a mercaderías).
        foreach (DB::table('venta_devoluciones as d')->join('ventas as v', 'v.id', '=', 'd.venta_id')->orderBy('d.id')
            ->get(['d.id', 'd.importe', 'd.created_at', 'v.numero', 'v.estado', 'v.anulada_at']) as $d) {
            $imp = Dinero::normalizar((string) $d->importe);
            $c->crear("venta_devolucion:{$d->id}", $c->deUtc($d->created_at), "Devolución de la venta {$d->numero}", [[Contabilidad::cuenta('ventas'), $imp, '0'], [Contabilidad::cuenta('clientes'), '0', $imp]]);
            // Etapa 22: solo vuelve a mercaderías el costo de lo que entró al stock (antes se revertía
            // también lo separado para revisión; esas líneas viejas se corrigen abajo, con trazabilidad).
            $costo = $c->hecho("cmv_devolucion:{$d->id}") ? '0' : ContextoSincronizacion::costoLineas(DB::table('venta_devolucion_detalles as dd')->join('venta_detalles as vd', 'vd.id', '=', 'dd.venta_detalle_id')
                ->where('dd.devolucion_id', $d->id)->when($etapa22, fn ($q) => $q->where('dd.destino', 'stock'))->get(['dd.cantidad', 'vd.costo_unitario']));
            $c->crear("cmv_devolucion:{$d->id}", $c->deUtc($d->created_at), "Costo devuelto de la venta {$d->numero}", [[Contabilidad::cuenta('mercaderias'), $costo, '0'], [Contabilidad::cuenta('cmv'), '0', $costo]]);
            // Venta anulada: se revirtió entera (y su costo), así que lo devuelto antes también se revierte para no restarlo dos veces.
            if ($d->estado === 'anulada') {
                $fechaAn = $c->deUtc($d->anulada_at ?? $d->created_at);
                foreach (['venta_devolucion', 'cmv_devolucion'] as $clave) {
                    $c->revertir("{$clave}:{$d->id}", "{$clave}_anulada:{$d->id}", "Venta {$d->numero} anulada", $fechaAn);
                }
            }
        }
        if ($etapa22) {
            // Ítems separados que después se aceptaron para stock: su costo vuelve a mercaderías al resolverlos.
            // Ítems viejos cuyo costo ya se había revertido y luego se descartaron: corrección (vuelve al costo).
            foreach (DB::table('venta_devolucion_detalles as dd')->join('venta_detalles as vd', 'vd.id', '=', 'dd.venta_detalle_id')
                ->join('venta_devoluciones as d', 'd.id', '=', 'dd.devolucion_id')->join('ventas as v', 'v.id', '=', 'd.venta_id')
                ->where('dd.destino', '!=', 'stock')->whereNotNull('dd.resuelto_at')->orderBy('dd.id')
                ->get(['dd.id', 'dd.cantidad', 'dd.estado', 'dd.resuelto_at', 'dd.costo_revertido_historico', 'vd.costo_unitario', 'v.numero', 'v.estado as venta_estado', 'v.anulada_at']) as $x) {
                $costoX = ContextoSincronizacion::costoLineas(collect([(object) ['cantidad' => $x->cantidad, 'costo_unitario' => $x->costo_unitario]]));
                if ($x->estado === 'aceptado' && ! $x->costo_revertido_historico) {
                    $c->crear("cmv_devolucion_detalle:{$x->id}", $c->deUtc($x->resuelto_at), "Costo devuelto (revisado) de la venta {$x->numero}", [[Contabilidad::cuenta('mercaderias'), $costoX, '0'], [Contabilidad::cuenta('cmv'), '0', $costoX]]);
                } elseif ($x->estado === 'descartado' && $x->costo_revertido_historico) {
                    $c->crear("correccion_cmv_devolucion_detalle:{$x->id}", $c->deUtc($x->resuelto_at), "Corrección: producto descartado de la devolución de la venta {$x->numero}", [[Contabilidad::cuenta('cmv'), $costoX, '0'], [Contabilidad::cuenta('mercaderias'), '0', $costoX]]);
                }
                if ($x->venta_estado === 'anulada') {
                    $fechaAn = max($c->deUtc($x->anulada_at ?? $x->resuelto_at), $c->deUtc($x->resuelto_at));
                    foreach (['cmv_devolucion_detalle', 'correccion_cmv_devolucion_detalle'] as $clave) {
                        $c->revertir("{$clave}:{$x->id}", "{$clave}_anulada:{$x->id}", "Venta {$x->numero} anulada", $fechaAn);
                    }
                }
            }
        }
    }
}
