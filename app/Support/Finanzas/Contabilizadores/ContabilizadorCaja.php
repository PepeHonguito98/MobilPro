<?php

namespace App\Support\Finanzas\Contabilizadores;

use App\Models\RetiroRendicion;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Esquema\EtapaBCaja;
use App\Support\Esquema\RetirosMercaderia;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Support\Facades\DB;

/**
 * Asientos de cada movimiento de caja (cobros, ingresos, gastos, pagos a proveedores,
 * ajustes y transferencias entre medios). La contrapartida depende del tipo de movimiento.
 * Una reversión de caja revierte el asiento del movimiento original.
 *
 * Divisas: el lado de la cuenta financiera usa los pesos de su libro (importe_libro: al salir divisa, el promedio al que
 * entró); la contrapartida, los pesos a la cotización del movimiento. La diferencia va a «Diferencia de cambio».
 */
final class ContabilizadorCaja
{
    public static function ejecutar(ContextoSincronizacion $c): void
    {
        $tesoreria = Etapa1Tesoreria::migrada();
        $acreditaciones = $tesoreria ? DB::table('acreditaciones')->get()->keyBy('operacion') : collect();
        $socios = $tesoreria ? DB::table('movimientos_socios')->pluck('cuenta_contrapartida_id', 'caja_movimiento_id') : collect();
        $gastos = DB::table('gastos as g')->join('gasto_categorias as cat', 'cat.id', '=', 'g.categoria_id')->pluck('cat.cuenta_id', 'g.id');
        foreach (DB::table('caja_movimientos')->orderBy('id')->get() as $m) {
            $imp = Dinero::normalizar((string) $m->importe);
            $libro = self::libro($m);
            $caja = $c->cuentaCaja($m);
            $fecha = $c->dia($m->fecha);
            $par = fn (int $contra) => self::cuadrar($m->sentido > 0 ? [[$caja, $libro, '0'], [$contra, '0', $imp]] : [[$contra, $imp, '0'], [$caja, '0', $libro]]);
            switch ($m->tipo) {
                case 'cobro_venta': case 'cobro_orden': case 'cobro_cuenta':
                case 'devolucion_orden': case 'devolucion_cuenta': case 'reintegro_venta':
                    $c->crear("caja:{$m->id}", $fecha, $m->concepto, $par(Contabilidad::cuenta('clientes')));
                    break;
                case 'ingreso':
                    $c->crear("caja:{$m->id}", $fecha, $m->concepto, $par(Contabilidad::cuenta('otros_ingresos')));
                    break;
                case 'gasto':
                    $cuenta = ($m->referencia_type === 'gasto' ? ($gastos[$m->referencia_id] ?? null) : null) ?? Contabilidad::cuenta('faltantes');
                    $c->crear("caja:{$m->id}", $fecha, $m->concepto, $par((int) $cuenta));
                    break;
                case 'pago_proveedor': case 'cobro_proveedor':
                    $c->crear("caja:{$m->id}", $fecha, $m->concepto, $par(Contabilidad::cuenta('proveedores')));
                    break;
                case 'retiro_personal': case 'rendicion_fondos':
                    // Caja, etapa B: lo retirado por el personal queda en «Fondos a rendir» hasta que se rinde.
                    $c->crear("caja:{$m->id}", $fecha, $m->concepto, $par(Contabilidad::cuenta('fondos_a_rendir')));
                    break;
                case 'ajuste':
                    $c->crear("caja:{$m->id}", $fecha, $m->concepto, $par(Contabilidad::cuenta($m->sentido > 0 ? 'sobrantes' : 'faltantes')));
                    break;
                case 'transferencia':
                    if ($m->operacion && $m->sentido > 0) {
                        $filas = DB::table('caja_movimientos')->where('operacion', $m->operacion)->where('tipo', 'transferencia')->get();
                        $c->crear("transferencia:{$m->operacion}", $fecha, $m->concepto, self::cuadrar($filas->map(fn ($f) => [$c->cuentaCaja($f),
                            $f->sentido > 0 ? self::libro($f) : '0', $f->sentido < 0 ? self::libro($f) : '0'])->all()));
                    }
                    break;
                case 'aporte': case 'retiro':
                    // La contrapartida la eligió quien registró el movimiento (criterio del contador).
                    if (isset($socios[$m->id])) {
                        $c->crear("caja:{$m->id}", $fecha, $m->concepto, $par((int) $socios[$m->id]));
                    }
                    break;
                case 'acreditacion':
                    // Una sola fila de la operación genera el asiento: sale el bruto de la cuenta de origen y
                    // entran el neto al destino, la comisión y las retenciones a las cuentas que se eligieron.
                    $a = $m->operacion ? $acreditaciones->get($m->operacion) : null;
                    if ($a && $m->sentido > 0) {
                        $origen = DB::table('caja_movimientos')->where('operacion', $m->operacion)->where('sentido', -1)->where('tipo', 'acreditacion')->first();
                        $lineas = [[$caja, Dinero::normalizar((string) $a->neto), '0']];
                        if (Dinero::esPositivo(Dinero::normalizar((string) $a->comision))) {
                            $lineas[] = [(int) $a->cuenta_comision_id, Dinero::normalizar((string) $a->comision), '0'];
                        }
                        if (Dinero::esPositivo(Dinero::normalizar((string) $a->retenciones))) {
                            $lineas[] = [(int) $a->cuenta_retencion_id, Dinero::normalizar((string) $a->retenciones), '0'];
                        }
                        if ($origen) {
                            $lineas[] = [$c->cuentaCaja($origen), '0', Dinero::normalizar((string) $a->bruto)];
                            $c->crear("acreditacion:{$m->operacion}", $fecha, $m->concepto, $lineas);
                        }
                    }
                    break;
                case 'reversion':
                    $orig = DB::table('caja_movimientos')->where('id', $m->revierte_id)->first();
                    if ($orig && $orig->tipo === 'acreditacion') {
                        // Se revierten las dos filas: el asiento se revierte una sola vez (ya hecho = se omite).
                        $c->revertir("acreditacion:{$orig->operacion}", "acreditacion_rev:{$orig->operacion}", (string) ($m->observaciones ?? 'Reversión de acreditación'), $fecha);
                    } elseif ($orig && $orig->tipo === 'transferencia') {
                        // Se revierten las dos filas: un asiento con ambas reversiones, cuando estén las dos.
                        $revs = DB::table('caja_movimientos as r')->join('caja_movimientos as o', 'o.id', '=', 'r.revierte_id')
                            ->where('o.operacion', $orig->operacion)->where('r.tipo', 'reversion')->get(['r.*']);
                        if ($revs->count() === 2) {
                            $c->crear("transferencia_rev:{$orig->operacion}", $fecha, $m->concepto, self::cuadrar($revs->map(fn ($f) => [$c->cuentaCaja($f),
                                $f->sentido > 0 ? self::libro($f) : '0', $f->sentido < 0 ? self::libro($f) : '0'])->all()));
                        }
                    } elseif ($orig) {
                        $c->revertir("caja:{$orig->id}", "caja:{$m->id}", (string) ($m->observaciones ?? 'Reversión de caja'), $fecha);
                        // Divisas: si la reversión movió otros pesos de libro que el original (vació la cuenta), la diferencia.
                        $dif = Dinero::restar(self::libro($m), self::libro($orig));
                        if (($m->moneda ?? null) !== null && Dinero::comparar($dif, '0') !== 0) {
                            $efecto = $m->sentido > 0 ? $dif : Dinero::negar($dif);
                            $c->crear("caja_dif:{$m->id}", $fecha, "Diferencia de cambio: {$m->concepto}", self::cuadrar(Dinero::esPositivo($efecto)
                                ? [[$caja, $efecto, '0']] : [[$caja, '0', Dinero::negar($efecto)]]));
                        }
                    }
                    break;
            }
        }
        self::rendicionesGasto($c);
    }

    /** Pesos del lado de la cuenta financiera: los de su libro si es un movimiento en divisa; si no, el importe. */
    private static function libro(object $m): string
    {
        return ($m->importe_libro ?? null) !== null ? Dinero::normalizar((string) $m->importe_libro) : Dinero::normalizar((string) $m->importe);
    }

    /**
     * Si las líneas no cuadran (divisa que salió a otra cotización que la de su libro), la diferencia va a «Diferencia de
     * cambio»: ganancia al haber, pérdida al debe.
     *
     * @param  list<array{0: int, 1: string, 2: string}>  $lineas
     * @return list<array{0: int, 1: string, 2: string}>
     */
    private static function cuadrar(array $lineas): array
    {
        $neto = array_reduce($lineas, fn (string $t, array $l) => Dinero::restar(Dinero::sumar($t, $l[1]), $l[2]), '0.00');
        if (Dinero::comparar($neto, '0') !== 0) {
            $lineas[] = Dinero::esPositivo($neto)
                ? [Contabilidad::cuenta('diferencia_cambio'), '0', $neto]
                : [Contabilidad::cuenta('diferencia_cambio'), Dinero::negar($neto), '0'];
        }

        return $lineas;
    }

    /** Caja, etapa B: la parte de un retiro rendida como gasto (categoría contra «Fondos a rendir»; no vuelve a salir de la caja). */
    private static function rendicionesGasto(ContextoSincronizacion $c): void
    {
        if (! EtapaBCaja::migrada()) {
            return;
        }
        $filas = DB::table('retiro_rendiciones as x')->join('gasto_categorias as cat', 'cat.id', '=', 'x.categoria_id')->join('retiros_caja as r', 'r.id', '=', 'x.retiro_id')
            ->where('x.tipo', 'gasto')->orderBy('x.id')->get(['x.id', 'x.importe', 'x.created_at', 'x.retiro_id', 'cat.cuenta_id', 'cat.nombre', 'r.motivo']);
        foreach ($filas as $f) {
            $imp = Dinero::normalizar((string) $f->importe);
            $c->crear("rendicion:{$f->id}", $c->deUtc($f->created_at), "Rendición del retiro #{$f->retiro_id} como {$f->nombre}: {$f->motivo}",
                [[(int) $f->cuenta_id, $imp, '0'], [Contabilidad::cuenta('fondos_a_rendir'), '0', $imp]]);
        }
        if (! RetirosMercaderia::migrada()) {
            return;
        }
        // Mercadería comprada con el retiro: entra al inventario contra «Fondos a rendir». Su reversión (importe negativo), al revés.
        // Si quedó en la cuenta del proveedor, la asientan su compra y su pago (ContabilizadorProveedores): acá no se repite.
        $compras = DB::table('retiro_rendiciones as x')->join('retiros_caja as r', 'r.id', '=', 'x.retiro_id')
            ->where('x.tipo', RetiroRendicion::MERCADERIA)
            ->when(RetirosMercaderia::conCuentaProveedor(), fn ($q) => $q->whereNull('x.proveedor_compra_id'))->orderBy('x.id')->get(['x.id', 'x.importe', 'x.created_at', 'x.retiro_id', 'x.revierte_id', 'r.motivo']);
        foreach ($compras as $f) {
            $imp = Dinero::normalizar((string) $f->importe);
            $positivo = Dinero::esPositivo($imp);
            $abs = $positivo ? $imp : Dinero::negar($imp);
            $lineas = [[Contabilidad::cuenta('mercaderias'), $abs, '0'], [Contabilidad::cuenta('fondos_a_rendir'), '0', $abs]];
            $c->crear("rendicion:{$f->id}", $c->deUtc($f->created_at),
                ($positivo ? "Compra con el retiro #{$f->retiro_id}" : "Reversión de una compra con el retiro #{$f->retiro_id}").": {$f->motivo}",
                $positivo ? $lineas : [[$lineas[1][0], $abs, '0'], [$lineas[0][0], '0', $abs]]);
        }
    }
}
