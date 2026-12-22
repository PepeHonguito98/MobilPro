<?php

namespace App\Support\Clientes;

use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\Pedido;
use App\Models\Venta;
use App\Models\VentaPago;
use App\Support\Finanzas\SeleccionCuentas;
use Illuminate\Support\Facades\DB;

/**
 * Billetera del cliente: el dinero a favor que puede usar para pagar, sin descontarle lo que debe.
 *
 * Es otra lectura del mismo libro (cliente_movimientos); no guarda nada. Por operación:
 * - Pendientes: cada orden o venta con más cargado que pagado. Se muestran aparte y no se descuentan solas.
 * - Señas reservadas: la seña de una orden abierta sin importe aprobado y la de un pedido abierto son de esa
 *   operación; no entran a la billetera.
 * - Billetera = saldo neto + pendientes − señas reservadas. Si da negativo (cargos sueltos, sin operación), queda en 0
 *   y la diferencia se informa como «otras deudas».
 *
 * Se usa con el medio «saldo» (RegistroVentas::MEDIO_SALDO) en ventas y órdenes: un par de movimientos «aplicacion»
 * (+ en la operación pagada, − en el pago) que no cambia el saldo neto ni pasa por la caja.
 */
final class Billetera
{
    /** Estados en los que una orden ya no está abierta (su seña deja de estar reservada). */
    private const ORDEN_CERRADA = ['entregado', 'cancelado', 'abandonada'];

    /**
     * @return array{billetera: string, otras_deudas: string, saldo: string, debe: string, senas_total: string,
     *   pendientes: list<array{tipo: string, id: int, numero: string, cargado: string, pagado: string, debe: string}>,
     *   senas: list<array{tipo: string, id: int, numero: string, importe: string}>}
     */
    public static function de(int $clienteId): array
    {
        $saldo = CuentaCorriente::saldo($clienteId);
        $movimientos = ClienteMovimiento::query()->where('cliente_id', $clienteId)
            ->whereIn('origen_type', ['orden', 'venta', 'pedido'])->with('revertido:id,tipo,signo')->get()
            ->groupBy(fn (ClienteMovimiento $m) => $m->origen_type.':'.$m->origen_id);

        $ids = fn (string $tipo) => $movimientos->keys()->filter(fn ($k) => str_starts_with($k, $tipo.':'))->map(fn ($k) => (int) substr($k, strlen($tipo) + 1))->values();
        $ordenes = $ids('orden')->isEmpty() ? collect() : OrdenReparacion::query()->withoutGlobalScopes()->whereIn('id', $ids('orden'))->get(['id', 'numero', 'estado'])->keyBy('id');
        $ventas = $ids('venta')->isEmpty() ? collect() : Venta::query()->withoutGlobalScopes()->whereIn('id', $ids('venta'))->get(['id', 'numero'])->keyBy('id');
        $pedidos = $ids('pedido')->isEmpty() ? collect() : Pedido::query()->withoutGlobalScopes()->whereIn('id', $ids('pedido'))->get(['id', 'numero', 'estado'])->keyBy('id');

        $pendientes = [];
        $senas = [];
        foreach ($movimientos as $clave => $grupo) {
            [$tipo, $id] = explode(':', $clave);
            $id = (int) $id;
            $t = CuentaCorriente::sumarMovimientos($grupo);
            if ($tipo === 'pedido') {
                $pedido = $pedidos->get($id);
                if ($pedido && $pedido->estado === 'abierto' && Dinero::esPositivo($t['pagado'])) {
                    $senas[] = ['tipo' => 'pedido', 'id' => $id, 'numero' => $pedido->numero, 'importe' => $t['pagado']];
                }

                continue;
            }
            if ($tipo === 'orden' && ! Dinero::esPositivo($t['cargado'])) {
                $orden = $ordenes->get($id);
                if ($orden && ! in_array($orden->estado, self::ORDEN_CERRADA, true) && Dinero::esPositivo($t['pagado'])) {
                    $senas[] = ['tipo' => 'orden', 'id' => $id, 'numero' => $orden->numero, 'importe' => $t['pagado']];
                }

                continue;
            }
            if (Dinero::esPositivo($t['pendiente'])) {
                $numero = $tipo === 'orden' ? $ordenes->get($id)?->numero : $ventas->get($id)?->numero;
                $pendientes[] = ['tipo' => $tipo, 'id' => $id, 'numero' => (string) $numero, 'cargado' => $t['cargado'], 'pagado' => $t['pagado'], 'debe' => $t['pendiente']];
            }
        }

        $suma = fn (array $filas, string $campo) => array_reduce($filas, fn ($s, $f) => Dinero::sumar($s, $f[$campo]), '0.00');
        $billetera = Dinero::restar(Dinero::sumar($saldo, $suma($pendientes, 'debe')), $suma($senas, 'importe'));
        $negativa = Dinero::comparar($billetera, '0') < 0;

        return [
            'billetera' => $negativa ? '0.00' : $billetera,
            'otras_deudas' => $negativa ? Dinero::negar($billetera) : '0.00',
            'saldo' => $saldo,
            'pendientes' => $pendientes,
            'senas' => $senas,
            // Totales para mostrar la cuenta separada (Billetera::resumen).
            'debe' => Dinero::sumar($suma($pendientes, 'debe'), $negativa ? Dinero::negar($billetera) : '0.00'),
            'senas_total' => $suma($senas, 'importe'),
        ];
    }

    /**
     * La plata a favor de todos los clientes (Finanzas → Cuentas): la suma de sus billeteras, lo que pueden usar para
     * pagar. Lo que deben no se descuenta y las señas reservadas no cuentan. Solo lee: no es una cuenta del negocio.
     *
     * @return array{total: string, clientes: list<array{id: int, nombre: string, importe: string}>}
     */
    public static function aFavorDeClientes(): array
    {
        // Sin ningún movimiento a favor no puede haber billetera.
        $ids = ClienteMovimiento::query()->where('signo', '>', 0)->distinct()->pluck('cliente_id');
        $clientes = $ids->isEmpty() ? collect() : Cliente::query()->whereIn('id', $ids)->get();
        $filas = $clientes->map(fn (Cliente $c) => ['id' => $c->id, 'nombre' => $c->nombreCompleto(), 'importe' => self::de($c->id)['billetera']])
            ->filter(fn (array $f) => Dinero::esPositivo($f['importe']))
            ->sort(fn (array $a, array $b) => Dinero::comparar($b['importe'], $a['importe']) ?: strcmp($a['nombre'], $b['nombre']))
            ->values()->all();

        return ['total' => array_reduce($filas, fn ($s, $f) => Dinero::sumar($s, $f['importe']), '0.00'), 'clientes' => $filas];
    }

    /**
     * En qué cuentas está la plata a favor de los clientes (decisión del propietario de diciembre de 2026: «por los
     * cobros»). La billetera es un saldo, no un movimiento: por cada cliente se toman sus entradas de caja vigentes, de
     * la más nueva a la más vieja, hasta cubrir lo que tiene a favor, y se suman por la cuenta en que entró cada cobro
     * (SeleccionCuentas::SIN_CUENTA si no tenía). Lo que no se cubre con cobros (un crédito cargado a mano) va a
     * «sin_cobro». Una transferencia posterior entre cuentas no mueve esa plata. Solo lee.
     *
     * @return array{cuentas: array<int, string>, sin_cobro: string}
     */
    public static function repartoPorCuentas(): array
    {
        $aFavor = self::aFavorDeClientes()['clientes'];
        if ($aFavor === []) {
            return ['cuentas' => [], 'sin_cobro' => '0.00'];
        }
        $clientePorMovimiento = ClienteMovimiento::query()->whereIn('cliente_id', array_column($aFavor, 'id'))->pluck('cliente_id', 'id');
        $entradas = $clientePorMovimiento->isEmpty() ? collect() : DB::table('caja_movimientos as m')
            ->whereIn('m.cliente_movimiento_id', $clientePorMovimiento->keys()->all())
            ->where('m.sentido', 1)->where('m.tipo', '!=', 'reversion')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('caja_movimientos as r')->whereColumn('r.revierte_id', 'm.id'))
            ->orderByDesc('m.fecha')->orderByDesc('m.id')
            ->get(['m.cliente_movimiento_id', 'm.cuenta_financiera_id', 'm.importe'])
            ->groupBy(fn ($m) => (int) $clientePorMovimiento[$m->cliente_movimiento_id]);

        $cuentas = [];
        $sinCobro = '0.00';
        foreach ($aFavor as $c) {
            $resta = $c['importe'];
            foreach ($entradas->get($c['id'], collect()) as $m) {
                if (! Dinero::esPositivo($resta)) {
                    break;
                }
                $parte = Dinero::minimo($resta, Dinero::normalizar((string) $m->importe));
                $clave = $m->cuenta_financiera_id === null ? SeleccionCuentas::SIN_CUENTA : (int) $m->cuenta_financiera_id;
                $cuentas[$clave] = Dinero::sumar($cuentas[$clave] ?? '0.00', $parte);
                $resta = Dinero::restar($resta, $parte);
            }
            if (Dinero::esPositivo($resta)) {
                $sinCobro = Dinero::sumar($sinCobro, $resta);
            }
        }

        return ['cuentas' => $cuentas, 'sin_cobro' => $sinCobro];
    }

    /**
     * Resumen para mostrar la cuenta separada (en lugar del saldo neto): lo que tiene a favor (la billetera), lo que debe
     * (órdenes y ventas pendientes, más otras deudas) y las señas reservadas.
     *
     * @return array{a_favor: string, debe: string, senas: string}
     */
    public static function resumen(int $clienteId): array
    {
        $b = self::de($clienteId);

        return ['a_favor' => $b['billetera'], 'debe' => $b['debe'], 'senas' => $b['senas_total']];
    }

    /**
     * Lo que se puede usar para pagar. Con un pedido abierto suma su propia seña (para usarla al entregarlo).
     * Quien registra el pago debe tener bloqueado al cliente.
     */
    public static function disponible(int $clienteId, ?Pedido $pedido = null): string
    {
        $datos = self::de($clienteId);
        $disponible = $datos['billetera'];
        if ($pedido !== null) {
            foreach ($datos['senas'] as $s) {
                if ($s['tipo'] === 'pedido' && $s['id'] === $pedido->id) {
                    // La seña se suma a la billetera; si había otras deudas sueltas, primero las cubre (no se inventa plata).
                    $disponible = Dinero::sumar($datos['billetera'], $s['importe']);
                    $disponible = Dinero::comparar($datos['otras_deudas'], '0') > 0 ? Dinero::restar($disponible, Dinero::minimo($datos['otras_deudas'], $s['importe'])) : $disponible;
                }
            }
        }

        return Dinero::comparar($disponible, '0') > 0 ? $disponible : '0.00';
    }

    /**
     * La otra mitad de un par «aplicacion»: el + tiene origen en la venta u orden pagada y su pago (VentaPago u
     * OrdenPago) lo guarda; el − tiene origen en ese pago.
     */
    public static function contrapartida(ClienteMovimiento $m): ?ClienteMovimiento
    {
        if ($m->tipo !== 'aplicacion') {
            return null;
        }
        $pares = ['venta' => [VentaPago::class, 'movimiento_id', 'venta_pago'], 'orden' => [OrdenPago::class, 'cliente_movimiento_id', 'orden_pago']];
        if ($m->signo > 0 && isset($pares[$m->origen_type])) {
            [$clase, $columna, $tipoPago] = $pares[$m->origen_type];
            $pagoId = $clase::query()->where($columna, $m->id)->value('id');

            return $pagoId === null ? null : ClienteMovimiento::query()->where('cliente_id', $m->cliente_id)->where('tipo', 'aplicacion')
                ->where('signo', -1)->where('origen_type', $tipoPago)->where('origen_id', $pagoId)->first();
        }
        foreach ($pares as [$clase, $columna, $tipoPago]) {
            if ($m->signo < 0 && $m->origen_type === $tipoPago) {
                $masId = $clase::query()->whereKey($m->origen_id)->value($columna);

                return $masId === null ? null : ClienteMovimiento::query()->where('cliente_id', $m->cliente_id)->whereKey($masId)->where('tipo', 'aplicacion')->first();
            }
        }

        return null;
    }
}
