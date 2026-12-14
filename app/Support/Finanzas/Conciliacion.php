<?php

namespace App\Support\Finanzas;

use App\Models\CajaMovimiento;
use App\Support\Clientes\Dinero;
use Illuminate\Support\Facades\DB;

/**
 * Etapa 21.9: conciliación entre las cuentas corrientes de los clientes y la cuenta
 * contable «Clientes» (1.2.01). Solo lee: no crea asientos ni toca movimientos.
 *
 * Criterio vigente (etapa 19G, de gestión, no fiscal): la cuenta corriente carga una orden
 * al APROBAR la cotización y la contabilidad reconoce el servicio al ENTREGAR. Por eso las
 * dos no tienen por qué coincidir: la diferencia se explica por concepto.
 *
 * Importes en «deuda de los clientes» (positivo = los clientes deben). Por concepto:
 *
 * - ventas: ventas con cliente (cargos, pagos, anulaciones y devoluciones).
 * - ordenes: órdenes de reparación (cargos al aprobar, señas y pagos; servicio al entregar).
 * - cuenta_corriente: movimientos cargados a mano en la ficha (sin operación de origen).
 * - mostrador: ventas sin cliente; no tienen cuenta corriente.
 * - asientos_manuales / otros: asientos manuales u otros orígenes que tocan «Clientes».
 *
 * Cada diferencia se separa en explicaciones conocidas y lo que queda «sin explicar»,
 * que es lo único que indica un problema a revisar.
 */
final class Conciliacion
{
    public const CONCEPTOS = [
        'ventas' => 'Ventas con cliente',
        'ordenes' => 'Órdenes de reparación',
        'cuenta_corriente' => 'Movimientos manuales de cuenta corriente',
        'mostrador' => 'Ventas de mostrador (sin cliente)',
        'asientos_manuales' => 'Asientos manuales',
        'otros' => 'Otros orígenes',
    ];

    public const EXPLICACIONES = [
        'aprobadas_sin_entregar' => 'Órdenes aprobadas y todavía no entregadas: la cuenta corriente ya las cargó; el servicio se reconoce al entregar (criterio vigente).',
        'pendiente_asentar' => 'Operaciones registradas cuyo asiento automático todavía no se generó (se resuelve con «Sincronizar»).',
        'manuales_sin_asiento' => 'Cargos y ajustes cargados a mano en la cuenta corriente: no generan asiento mientras no se elija su contrapartida contable.',
        'mostrador_pendiente' => 'Ventas sin cliente todavía no cobradas: están en «Clientes» pero no tienen cuenta corriente.',
    ];

    private const TIPOS_COBRO = ['cobro_venta', 'cobro_orden', 'cobro_cuenta', 'devolucion_orden', 'devolucion_cuenta', 'reintegro_venta'];

    /**
     * @return array{cuenta_corriente: string, contable: string, diferencia: string, sin_explicar: string,
     *     conceptos: list<array{clave: string, nombre: string, cuenta_corriente: string, contable: string, diferencia: string,
     *     explicaciones: list<array{clave: string, texto: string, importe: string, cantidad: int}>, sin_explicar: string}>}
     */
    public static function clientes(): array
    {
        $cero = fn () => array_fill_keys(array_keys(self::CONCEPTOS), '0.00');
        $cc = $cero();
        $cont = $cero();
        $exp = [];
        $sumarExp = function (string $concepto, string $clave, string $importe) use (&$exp) {
            $exp[$concepto][$clave] ??= ['importe' => '0.00', 'cantidad' => 0];
            $exp[$concepto][$clave]['importe'] = Dinero::sumar($exp[$concepto][$clave]['importe'], $importe);
            $exp[$concepto][$clave]['cantidad']++;
        };

        // --- Datos base (una consulta por tabla; los cruces se hacen en memoria).
        $ventas = DB::table('ventas')->get(['id', 'cliente_id', 'total', 'estado'])->keyBy('id');
        $ventaDePago = DB::table('venta_pagos')->pluck('venta_id', 'id');
        $ventaDeDevolucion = DB::table('venta_devoluciones')->pluck('venta_id', 'id');
        $movs = DB::table('cliente_movimientos')->get(['id', 'tipo', 'signo', 'importe', 'origen_type', 'origen_id', 'movimiento_revertido_id'])->keyBy('id');
        $caja = DB::table('caja_movimientos')->get(['id', 'tipo', 'sentido', 'importe', 'cliente_movimiento_id', 'referencia_type', 'referencia_id', 'revierte_id'])->keyBy('id');
        $entregas = DB::table('orden_entregas')->get(['id', 'orden_id', 'importe_final'])->keyBy('id');
        $ordenesEntregadas = $entregas->pluck('orden_id')->flip();
        $claves = DB::table('asientos')->whereNotNull('origen_clave')->pluck('origen_clave')->flip();
        $clientes = Contabilidad::cuenta('clientes');

        $conceptoMov = fn ($m) => match ($m?->origen_type) {
            'venta' => 'ventas',
            // Etapa 22: contrapartida de un saldo aplicado (su par tiene origen en la venta).
            'venta_pago' => 'ventas',
            'orden' => 'ordenes',
            null => 'cuenta_corriente',
            default => 'otros',
        };
        $conceptoVenta = fn ($ventaId) => ($v = $ventas->get($ventaId)) === null ? 'otros' : ($v->cliente_id ? 'ventas' : 'mostrador');
        $tipoCaja = (new CajaMovimiento)->getMorphClass();
        $conceptoCaja = function ($c, int $nivel = 0) use (&$conceptoCaja, $caja, $movs, $conceptoMov, $conceptoVenta, $ventaDePago, $tipoCaja) {
            if ($c === null || $nivel > 3) {
                return 'otros';
            }
            if ($c->cliente_movimiento_id && $movs->has($c->cliente_movimiento_id)) {
                return $conceptoMov($movs[$c->cliente_movimiento_id]);
            }
            if ($c->referencia_type === 'venta_pago' && $ventaDePago->has($c->referencia_id)) {
                return $conceptoVenta($ventaDePago[$c->referencia_id]);
            }
            if ($c->revierte_id) {
                return $conceptoCaja($caja->get($c->revierte_id), $nivel + 1);
            }
            // MODO AVATAR: un cobro pasado a otra cuenta tiene por referencia el movimiento que reemplaza.
            if ($c->referencia_type === $tipoCaja && $caja->has($c->referencia_id)) {
                return $conceptoCaja($caja->get($c->referencia_id), $nivel + 1);
            }

            return 'otros';
        };
        $tipoBaseCaja = fn ($c) => $c->tipo === 'reversion' && $c->revierte_id ? ($caja->get($c->revierte_id)?->tipo ?? 'reversion') : $c->tipo;

        // --- Lado cuenta corriente: deuda = −(importe × signo).
        $esCargoManual = function ($m) use ($movs) {
            $base = $m->tipo === 'reversion' ? $movs->get($m->movimiento_revertido_id) : $m;

            return $base !== null && in_array($base->tipo, ['cargo', 'ajuste'], true);
        };
        $esCargo = function ($m) use ($movs) {
            $base = $m->tipo === 'reversion' ? $movs->get($m->movimiento_revertido_id) : $m;

            return $base !== null && ($base->tipo === 'cargo' || ($base->tipo === 'ajuste' && (int) $base->signo < 0));
        };
        $cuentaManual = Contabilidad::cuentaCargosManuales();
        foreach ($movs as $m) {
            $deuda = Dinero::normalizar((string) $m->importe);
            $deuda = (int) $m->signo > 0 ? Dinero::negar($deuda) : $deuda;
            $k = $conceptoMov($m);
            $cc[$k] = Dinero::sumar($cc[$k], $deuda);
            if ($k === 'ordenes' && ! $ordenesEntregadas->has($m->origen_id) && $esCargo($m)) {
                $sumarExp('ordenes', 'aprobadas_sin_entregar', $deuda);
            }
            if ($k === 'cuenta_corriente' && $esCargoManual($m)) {
                if ($cuentaManual === null) {
                    $sumarExp('cuenta_corriente', 'manuales_sin_asiento', $deuda);
                } elseif (! $claves->has("cc_manual:{$m->id}")) {
                    $sumarExp('cuenta_corriente', 'pendiente_asentar', $deuda);
                }
            }
        }

        // --- Lado contable: líneas de «Clientes» por origen del asiento.
        $lineas = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')
            ->where('l.cuenta_id', $clientes)
            ->selectRaw('a.origen_clave, a.tipo, SUM(l.debe) as debe, SUM(l.haber) as haber')
            ->groupBy('a.origen_clave', 'a.tipo')->get();
        foreach ($lineas as $l) {
            $saldo = Dinero::restar(Dinero::normalizar((string) $l->debe), Dinero::normalizar((string) $l->haber));
            [$pref, $id] = array_pad(explode(':', (string) $l->origen_clave, 2), 2, null);
            $k = match (true) {
                $l->origen_clave === null => 'asientos_manuales',
                in_array($pref, ['venta', 'venta_anulada', 'avatar_venta', 'avatar_venta_anulada'], true) => $conceptoVenta((int) $id),
                $pref === 'venta_devolucion' => $conceptoVenta($ventaDeDevolucion[(int) $id] ?? 0),
                in_array($pref, ['entrega', 'avatar_orden'], true) => 'ordenes',
                $pref === 'caja' => $conceptoCaja($caja->get((int) $id)),
                $pref === 'cc_manual' => 'cuenta_corriente',
                default => 'otros',
            };
            $cont[$k] = Dinero::sumar($cont[$k], $saldo);
        }

        // --- Operaciones sin su asiento: lo que sumarán a «Clientes» al sincronizar.
        foreach ($ventas as $v) {
            $total = Dinero::normalizar((string) $v->total);
            $k = $v->cliente_id ? 'ventas' : 'mostrador';
            if (Dinero::esPositivo($total) && ! $claves->has("venta:{$v->id}")) {
                $sumarExp($k, 'pendiente_asentar', $total);
            }
            if ($v->estado === 'anulada' && $claves->has("venta:{$v->id}") && ! $claves->has("venta_anulada:{$v->id}")) {
                $sumarExp($k, 'pendiente_asentar', Dinero::negar($total));
            }
        }
        foreach (DB::table('venta_devoluciones')->get(['id', 'venta_id', 'importe']) as $d) {
            if (! $claves->has("venta_devolucion:{$d->id}") && Dinero::esPositivo(Dinero::normalizar((string) $d->importe))) {
                $sumarExp($conceptoVenta($d->venta_id), 'pendiente_asentar', Dinero::negar(Dinero::normalizar((string) $d->importe)));
            }
        }
        foreach ($entregas as $e) {
            $imp = Dinero::normalizar((string) ($e->importe_final ?? '0'));
            if (Dinero::esPositivo($imp) && ! $claves->has("entrega:{$e->id}")) {
                $sumarExp('ordenes', 'pendiente_asentar', $imp);
            }
        }
        foreach ($caja as $c) {
            if (! in_array($tipoBaseCaja($c), self::TIPOS_COBRO, true) || $claves->has("caja:{$c->id}")) {
                continue;
            }
            $imp = Dinero::normalizar((string) $c->importe);
            $sumarExp($conceptoCaja($c), 'pendiente_asentar', (int) $c->sentido > 0 ? Dinero::negar($imp) : $imp);
        }

        // --- Mostrador: lo vendido sin cliente y no cobrado queda en «Clientes» (asentado).
        $pagadoVenta = DB::table('venta_pagos')->selectRaw('venta_id, SUM(importe) as total')->groupBy('venta_id')->pluck('total', 'venta_id');
        foreach ($ventas as $v) {
            if ($v->cliente_id || $v->estado === 'anulada') {
                continue;
            }
            $pendiente = Dinero::restar(Dinero::normalizar((string) $v->total), Dinero::normalizar((string) ($pagadoVenta[$v->id] ?? '0')));
            if (Dinero::esPositivo($pendiente)) {
                // Deuda en «Clientes» sin cuenta corriente: diferencia negativa.
                $sumarExp('mostrador', 'mostrador_pendiente', Dinero::negar($pendiente));
            }
        }

        // --- Armado por concepto.
        $conceptos = [];
        $totales = ['cuenta_corriente' => '0.00', 'contable' => '0.00', 'sin_explicar' => '0.00'];
        foreach (self::CONCEPTOS as $k => $nombre) {
            $dif = Dinero::restar($cc[$k], $cont[$k]);
            $explicaciones = [];
            $explicado = '0.00';
            foreach ($exp[$k] ?? [] as $clave => $e) {
                $explicaciones[] = ['clave' => $clave, 'texto' => self::EXPLICACIONES[$clave], 'importe' => $e['importe'], 'cantidad' => $e['cantidad']];
                $explicado = Dinero::sumar($explicado, $e['importe']);
            }
            $sinExplicar = Dinero::restar($dif, $explicado);
            $totales['cuenta_corriente'] = Dinero::sumar($totales['cuenta_corriente'], $cc[$k]);
            $totales['contable'] = Dinero::sumar($totales['contable'], $cont[$k]);
            $totales['sin_explicar'] = Dinero::sumar($totales['sin_explicar'], $sinExplicar);
            if (Dinero::comparar($cc[$k], '0') === 0 && Dinero::comparar($cont[$k], '0') === 0 && $explicaciones === []) {
                continue;
            }
            $conceptos[] = ['clave' => $k, 'nombre' => $nombre, 'cuenta_corriente' => $cc[$k], 'contable' => $cont[$k], 'diferencia' => $dif,
                'explicaciones' => $explicaciones, 'sin_explicar' => $sinExplicar];
        }

        return $totales + ['diferencia' => Dinero::restar($totales['cuenta_corriente'], $totales['contable']), 'conceptos' => $conceptos];
    }
}
