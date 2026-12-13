<?php

namespace Tests\Soporte;

use App\Models\Asiento;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa22;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ORÁCULO DE PRUEBAS (etapa 0 de contabilidad): copia literal de la sincronización de
 * asientos tal como estaba ANTES de separarla en contabilizadores. Solo sirve para comprobar
 * que el código nuevo genera exactamente los mismos asientos. No se usa en producción y
 * puede borrarse cuando se retire la prueba de equivalencia.
 */
final class SincronizarLegado
{
    public static function sincronizar(?User $usuario = null, ?string $soloPeriodo = null): array
    {
        $hechos = Asiento::query()->whereNotNull('origen_clave')->pluck('origen_clave')->flip()->all();
        $res = ['creados' => 0, 'en_periodo_cerrado' => 0];
        $crear = function (string $clave, string $fecha, string $desc, array $lineas, ?int $revierte = null) use (&$hechos, &$res, $usuario, $soloPeriodo) {
            if (isset($hechos[$clave]) || ($soloPeriodo !== null && substr($fecha, 0, 7) > $soloPeriodo)) {
                return;
            }
            if (Contabilidad::periodoCerrado(substr($fecha, 0, 7))) {
                $res['en_periodo_cerrado']++;

                return;
            }
            $lineas = array_values(array_filter($lineas, fn ($l) => Dinero::esPositivo(Dinero::normalizar((string) $l[1])) || Dinero::esPositivo(Dinero::normalizar((string) $l[2]))));
            if (count($lineas) < 2) {
                $hechos[$clave] = true;

                return;
            }
            Contabilidad::registrar($lineas, $fecha, $desc, $revierte ? 'reversion' : 'automatico', $usuario, $clave, $revierte);
            $hechos[$clave] = true;
            $res['creados']++;
        };
        $deUtc = fn ($v) => Carbon::parse($v, 'UTC')->setTimezone(CuentaCorriente::ZONA)->format('Y-m-d');
        $dia = fn ($v) => substr((string) $v, 0, 10);

        $etapa22 = Etapa22::migrada();
        // MODO AVATAR: diferencias de importe de cada venta («avatar_venta:{venta}:{azar}»).
        $corregidas = collect(array_keys($hechos))->filter(fn ($k) => str_starts_with((string) $k, 'avatar_venta:'))->groupBy(fn ($k) => (int) explode(':', $k)[1]);
        // Ventas, su costo y su anulación.
        foreach (DB::table('ventas')->orderBy('id')->get(['id', 'numero', 'fecha', 'total', 'estado', 'anulada_at']) as $v) {
            $total = Dinero::normalizar((string) $v->total);
            $crear("venta:{$v->id}", $dia($v->fecha), "Venta {$v->numero}", [[Contabilidad::cuenta('clientes'), $total, '0'], [Contabilidad::cuenta('ventas'), '0', $total]]);
            $costo = isset($hechos["cmv_venta:{$v->id}"]) ? '0' : self::costoLineas(DB::table('venta_detalles')->where('venta_id', $v->id)->get(['cantidad', 'costo_unitario']));
            $crear("cmv_venta:{$v->id}", $dia($v->fecha), "Costo de la venta {$v->numero}", [[Contabilidad::cuenta('cmv'), $costo, '0'], [Contabilidad::cuenta('mercaderias'), '0', $costo]]);
            if ($v->estado === 'anulada') {
                $fechaAn = $v->anulada_at ? $deUtc($v->anulada_at) : $dia($v->fecha);
                foreach (["venta:{$v->id}" => "venta_anulada:{$v->id}", "cmv_venta:{$v->id}" => "cmv_anulada:{$v->id}"] as $orig => $clave) {
                    if (isset($hechos[$clave])) {
                        continue;
                    }
                    $o = Asiento::query()->where('origen_clave', $orig)->first();
                    if ($o && ! Contabilidad::periodoCerrado(substr($fechaAn, 0, 7)) && ! Asiento::query()->where('revierte_id', $o->id)->exists()) {
                        Contabilidad::revertir($o, "Venta {$v->numero} anulada", $usuario, $fechaAn, $clave);
                        $hechos[$clave] = true;
                        $res['creados']++;
                    }
                }
                // MODO AVATAR: también las diferencias de importe que se le corrigieron.
                foreach ($corregidas[$v->id] ?? [] as $orig) {
                    $clave = str_replace('avatar_venta:', 'avatar_venta_anulada:', $orig);
                    if (isset($hechos[$clave])) {
                        continue;
                    }
                    $o = Asiento::query()->where('origen_clave', $orig)->first();
                    if ($o && ! Contabilidad::periodoCerrado(substr($fechaAn, 0, 7)) && ! Asiento::query()->where('revierte_id', $o->id)->exists()) {
                        Contabilidad::revertir($o, "Venta {$v->numero} anulada", $usuario, $fechaAn, $clave);
                        $hechos[$clave] = true;
                        $res['creados']++;
                    }
                }
            }
        }

        // Devoluciones de ventas (valor devuelto y costo que vuelve a mercaderías).
        foreach (DB::table('venta_devoluciones as d')->join('ventas as v', 'v.id', '=', 'd.venta_id')->orderBy('d.id')
            ->get(['d.id', 'd.importe', 'd.created_at', 'v.numero', 'v.estado']) as $d) {
            $imp = Dinero::normalizar((string) $d->importe);
            $crear("venta_devolucion:{$d->id}", $deUtc($d->created_at), "Devolución de la venta {$d->numero}", [[Contabilidad::cuenta('ventas'), $imp, '0'], [Contabilidad::cuenta('clientes'), '0', $imp]]);
            // Etapa 22: solo vuelve a mercaderías el costo de lo que entró al stock (antes se revertía
            // también lo separado para revisión; esas líneas viejas se corrigen abajo, con trazabilidad).
            $costo = isset($hechos["cmv_devolucion:{$d->id}"]) ? '0' : self::costoLineas(DB::table('venta_devolucion_detalles as dd')->join('venta_detalles as vd', 'vd.id', '=', 'dd.venta_detalle_id')
                ->where('dd.devolucion_id', $d->id)->when($etapa22, fn ($q) => $q->where('dd.destino', 'stock'))->get(['dd.cantidad', 'vd.costo_unitario']));
            $crear("cmv_devolucion:{$d->id}", $deUtc($d->created_at), "Costo devuelto de la venta {$d->numero}", [[Contabilidad::cuenta('mercaderias'), $costo, '0'], [Contabilidad::cuenta('cmv'), '0', $costo]]);
        }
        if ($etapa22) {
            // Ítems separados que después se aceptaron para stock: su costo vuelve a mercaderías al resolverlos.
            // Ítems viejos cuyo costo ya se había revertido y luego se descartaron: corrección (vuelve al costo).
            foreach (DB::table('venta_devolucion_detalles as dd')->join('venta_detalles as vd', 'vd.id', '=', 'dd.venta_detalle_id')
                ->join('venta_devoluciones as d', 'd.id', '=', 'dd.devolucion_id')->join('ventas as v', 'v.id', '=', 'd.venta_id')
                ->where('dd.destino', '!=', 'stock')->whereNotNull('dd.resuelto_at')->orderBy('dd.id')
                ->get(['dd.id', 'dd.cantidad', 'dd.estado', 'dd.resuelto_at', 'dd.costo_revertido_historico', 'vd.costo_unitario', 'v.numero']) as $x) {
                $costoX = self::costoLineas(collect([(object) ['cantidad' => $x->cantidad, 'costo_unitario' => $x->costo_unitario]]));
                if ($x->estado === 'aceptado' && ! $x->costo_revertido_historico) {
                    $crear("cmv_devolucion_detalle:{$x->id}", $deUtc($x->resuelto_at), "Costo devuelto (revisado) de la venta {$x->numero}", [[Contabilidad::cuenta('mercaderias'), $costoX, '0'], [Contabilidad::cuenta('cmv'), '0', $costoX]]);
                } elseif ($x->estado === 'descartado' && $x->costo_revertido_historico) {
                    $crear("correccion_cmv_devolucion_detalle:{$x->id}", $deUtc($x->resuelto_at), "Corrección: producto descartado de la devolución de la venta {$x->numero}", [[Contabilidad::cuenta('cmv'), $costoX, '0'], [Contabilidad::cuenta('mercaderias'), '0', $costoX]]);
                }
            }
        }

        // Entregas de órdenes: servicio realizado y costo de repuestos con costo guardado.
        foreach (DB::table('orden_entregas as e')->join('ordenes_reparacion as o', 'o.id', '=', 'e.orden_id')->orderBy('e.id')
            ->get(['e.id', 'e.orden_id', 'e.fecha', 'e.importe_final', 'o.numero']) as $e) {
            $imp = Dinero::normalizar((string) ($e->importe_final ?? '0'));
            $crear("entrega:{$e->id}", $deUtc($e->fecha), "Servicio de reparación {$e->numero}", [[Contabilidad::cuenta('clientes'), $imp, '0'], [Contabilidad::cuenta('servicios'), '0', $imp]]);
            // P01 v3: solo los repuestos del inventario salen de mercaderías. Los externos (sin
            // artículo) son costo de la reparación (Costos::margenOrden) pero no de este asiento;
            // los libres viejos no tienen costo, así que las órdenes históricas no cambian.
            $costo = isset($hechos["cmv_orden:{$e->id}"]) ? '0' : self::costoLineas(DB::table('orden_repuestos')->where('orden_id', $e->orden_id)->where('estado', 'usado')
                ->whereNotNull('articulo_inventario_id')->get(['cantidad', 'costo_unitario']));
            $crear("cmv_orden:{$e->id}", $deUtc($e->fecha), "Repuestos usados en {$e->numero}", [[Contabilidad::cuenta('cmv_reparaciones'), $costo, '0'], [Contabilidad::cuenta('mercaderias'), '0', $costo]]);
        }

        // Compras, devoluciones y notas de crédito de proveedores (los pagos salen por la caja).
        foreach (DB::table('proveedor_movimientos as m')->join('proveedores as p', 'p.id', '=', 'm.proveedor_id')->orderBy('m.id')
            ->get(['m.id', 'm.tipo', 'm.fecha', 'm.importe', 'm.revierte_id', 'p.nombre']) as $m) {
            $imp = Dinero::normalizar((string) $m->importe);
            if (in_array($m->tipo, ['compra', 'devolucion', 'nota_credito'], true)) {
                $lineas = $m->tipo === 'compra'
                    ? [[Contabilidad::cuenta('mercaderias'), $imp, '0'], [Contabilidad::cuenta('proveedores'), '0', $imp]]
                    : [[Contabilidad::cuenta('proveedores'), $imp, '0'], [Contabilidad::cuenta('mercaderias'), '0', $imp]];
                $crear("proveedor:{$m->id}", $dia($m->fecha), ucfirst(str_replace('_', ' ', $m->tipo))." · {$m->nombre}", $lineas);
            } elseif ($m->tipo === 'reversion' && ($o = Asiento::query()->where('origen_clave', "proveedor:{$m->revierte_id}")->first())) {
                $clave = "proveedor:{$m->id}";
                if (! isset($hechos[$clave]) && ! Contabilidad::periodoCerrado(substr($dia($m->fecha), 0, 7)) && ! Asiento::query()->where('revierte_id', $o->id)->exists()) {
                    Contabilidad::revertir($o, "Reversión en la cuenta de {$m->nombre}", $usuario, $dia($m->fecha), $clave);
                    $hechos[$clave] = true;
                    $res['creados']++;
                }
            }
        }

        // Caja: cada movimiento de dinero.
        $gastos = DB::table('gastos as g')->join('gasto_categorias as c', 'c.id', '=', 'g.categoria_id')->pluck('c.cuenta_id', 'g.id');
        foreach (DB::table('caja_movimientos')->orderBy('id')->get() as $c) {
            $imp = Dinero::normalizar((string) $c->importe);
            $caja = Contabilidad::cuentaMedio($c->medio);
            $fecha = $dia($c->fecha);
            $par = fn (int $contra) => $c->sentido > 0 ? [[$caja, $imp, '0'], [$contra, '0', $imp]] : [[$contra, $imp, '0'], [$caja, '0', $imp]];
            switch ($c->tipo) {
                case 'cobro_venta': case 'cobro_orden': case 'cobro_cuenta':
                case 'devolucion_orden': case 'devolucion_cuenta': case 'reintegro_venta':
                    $crear("caja:{$c->id}", $fecha, $c->concepto, $par(Contabilidad::cuenta('clientes')));
                    break;
                case 'ingreso':
                    $crear("caja:{$c->id}", $fecha, $c->concepto, $par(Contabilidad::cuenta('otros_ingresos')));
                    break;
                case 'gasto':
                    $cuenta = ($c->referencia_type === 'gasto' ? ($gastos[$c->referencia_id] ?? null) : null) ?? Contabilidad::cuenta('faltantes');
                    $crear("caja:{$c->id}", $fecha, $c->concepto, $par((int) $cuenta));
                    break;
                case 'pago_proveedor': case 'cobro_proveedor':
                    $crear("caja:{$c->id}", $fecha, $c->concepto, $par(Contabilidad::cuenta('proveedores')));
                    break;
                case 'ajuste':
                    $crear("caja:{$c->id}", $fecha, $c->concepto, $par(Contabilidad::cuenta($c->sentido > 0 ? 'sobrantes' : 'faltantes')));
                    break;
                case 'transferencia':
                    if ($c->operacion && $c->sentido > 0) {
                        $filas = DB::table('caja_movimientos')->where('operacion', $c->operacion)->where('tipo', 'transferencia')->get();
                        $crear("transferencia:{$c->operacion}", $fecha, $c->concepto, $filas->map(fn ($f) => [Contabilidad::cuentaMedio($f->medio),
                            $f->sentido > 0 ? Dinero::normalizar((string) $f->importe) : '0', $f->sentido < 0 ? Dinero::normalizar((string) $f->importe) : '0'])->all());
                    }
                    break;
                case 'reversion':
                    $orig = DB::table('caja_movimientos')->where('id', $c->revierte_id)->first();
                    if ($orig && $orig->tipo === 'transferencia') {
                        // Se revierten las dos filas: un asiento con ambas reversiones, cuando estén las dos.
                        $revs = DB::table('caja_movimientos as r')->join('caja_movimientos as o', 'o.id', '=', 'r.revierte_id')
                            ->where('o.operacion', $orig->operacion)->where('r.tipo', 'reversion')->get(['r.medio', 'r.importe', 'r.sentido']);
                        if ($revs->count() === 2) {
                            $crear("transferencia_rev:{$orig->operacion}", $fecha, $c->concepto, $revs->map(fn ($f) => [Contabilidad::cuentaMedio($f->medio),
                                $f->sentido > 0 ? Dinero::normalizar((string) $f->importe) : '0', $f->sentido < 0 ? Dinero::normalizar((string) $f->importe) : '0'])->all());
                        }
                    } elseif ($orig && ($o = Asiento::query()->where('origen_clave', "caja:{$orig->id}")->first())) {
                        $clave = "caja:{$c->id}";
                        if (! isset($hechos[$clave]) && ! Contabilidad::periodoCerrado(substr($fecha, 0, 7)) && ! Asiento::query()->where('revierte_id', $o->id)->exists()) {
                            Contabilidad::revertir($o, (string) ($c->observaciones ?? 'Reversión de caja'), $usuario, $fecha, $clave);
                            $hechos[$clave] = true;
                            $res['creados']++;
                        }
                    }
                    break;
            }
        }

        // Etapa 21.9: cargos y ajustes manuales de cuenta corriente, solo si el negocio eligió
        // su contrapartida. Cargo (deuda) → Clientes al debe; a favor → Clientes al haber.
        // Su reversión revierte el asiento. Los movimientos nunca se modifican.
        if (($contra = Contabilidad::cuentaCargosManuales()) !== null) {
            $clientes = Contabilidad::cuenta('clientes');
            $manuales = DB::table('cliente_movimientos')->whereNull('origen_type')->orderBy('id')
                ->get(['id', 'tipo', 'signo', 'importe', 'fecha', 'concepto', 'movimiento_revertido_id'])->keyBy('id');
            foreach ($manuales as $m) {
                $imp = Dinero::normalizar((string) $m->importe);
                if (in_array($m->tipo, ['cargo', 'ajuste'], true)) {
                    $lineas = (int) $m->signo < 0 ? [[$clientes, $imp, '0'], [$contra, '0', $imp]] : [[$contra, $imp, '0'], [$clientes, '0', $imp]];
                    $crear("cc_manual:{$m->id}", $dia($m->fecha), "Cuenta corriente: {$m->concepto}", $lineas);
                } elseif ($m->tipo === 'reversion' && ($orig = $manuales->get($m->movimiento_revertido_id)) && in_array($orig->tipo, ['cargo', 'ajuste'], true)) {
                    $clave = "cc_manual:{$m->id}";
                    $o = isset($hechos[$clave]) ? null : Asiento::query()->where('origen_clave', "cc_manual:{$orig->id}")->first();
                    if ($o && ! Contabilidad::periodoCerrado(substr($dia($m->fecha), 0, 7)) && ! Asiento::query()->where('revierte_id', $o->id)->exists()) {
                        Contabilidad::revertir($o, "Reversión en cuenta corriente: {$m->concepto}", $usuario, $dia($m->fecha), $clave);
                        $hechos[$clave] = true;
                        $res['creados']++;
                    }
                }
            }
        }

        return $res;
    }

    private static function costoLineas($lineas): string
    {
        $t = '0.00';
        foreach ($lineas as $l) {
            if ($l->costo_unitario !== null && (int) $l->cantidad > 0) {
                $t = Dinero::sumar($t, Dinero::normalizar(bcmul((string) $l->costo_unitario, (string) (int) $l->cantidad, 2)));
            }
        }

        return $t;
    }
}
