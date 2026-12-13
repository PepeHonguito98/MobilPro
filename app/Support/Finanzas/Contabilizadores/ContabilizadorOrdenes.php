<?php

namespace App\Support\Finanzas\Contabilizadores;

use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Support\Facades\DB;

/**
 * Asientos de las entregas de órdenes de reparación: el servicio se reconoce al entregar
 * (Clientes contra Servicios de reparación), decisión del propietario. Los repuestos del
 * inventario con costo guardado salen de mercaderías.
 */
final class ContabilizadorOrdenes
{
    public static function ejecutar(ContextoSincronizacion $c): void
    {
        foreach (DB::table('orden_entregas as e')->join('ordenes_reparacion as o', 'o.id', '=', 'e.orden_id')->orderBy('e.id')
            ->get(['e.id', 'e.orden_id', 'e.fecha', 'e.importe_final', 'o.numero']) as $e) {
            $imp = Dinero::normalizar((string) ($e->importe_final ?? '0'));
            $c->crear("entrega:{$e->id}", $c->deUtc($e->fecha), "Servicio de reparación {$e->numero}", [[Contabilidad::cuenta('clientes'), $imp, '0'], [Contabilidad::cuenta('servicios'), '0', $imp]]);
            // P01 v3: solo los repuestos del inventario salen de mercaderías. Los externos (sin
            // artículo) son costo de la reparación (Costos::margenOrden) pero no de este asiento;
            // los libres viejos no tienen costo, así que las órdenes históricas no cambian.
            $costo = $c->hecho("cmv_orden:{$e->id}") ? '0' : ContextoSincronizacion::costoLineas(DB::table('orden_repuestos')->where('orden_id', $e->orden_id)->where('estado', 'usado')
                ->whereNotNull('articulo_inventario_id')->get(['cantidad', 'costo_unitario']));
            $c->crear("cmv_orden:{$e->id}", $c->deUtc($e->fecha), "Repuestos usados en {$e->numero}", [[Contabilidad::cuenta('cmv_reparaciones'), $costo, '0'], [Contabilidad::cuenta('mercaderias'), '0', $costo]]);
        }
    }
}
