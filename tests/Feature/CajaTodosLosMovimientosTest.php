<?php

/**
 * Revisión de la caja: cada operación que mueve dinero, hecha por su ruta real, comparada con lo que entra y sale del
 * cajón. Cada caso dice cuánto tiene que quedar en efectivo y en transferencias; al final se cierra la caja contando
 * ese importe y la diferencia tiene que ser cero.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\CuentaContable;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\GastoRecurrente;
use App\Models\MedioPago;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\RetiroCaja;
use App\Models\RetiroRendicion;
use App\Models\Socio;
use App\Models\TransferenciaConfirmacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Jornadas;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    Contabilidad::olvidarCuentas();
    // Mediodía de Argentina: las pruebas no dependen de la hora en que se corren.
    Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', CuentaCorriente::ZONA)->utc());
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->socio = e17Usuario('socio', ['name' => 'Socia']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vendedora']);
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco Prueba', 'tipo' => 'banco'], $this->admin);
    Cuentas::asignarMedio('transferencia', $this->banco->id, $this->admin);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => 'efectivo', 'concepto' => 'Fondo'], $this->admin);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => 'transferencia', 'concepto' => 'Fondo del banco'], $this->admin);
    $articulo = fn (string $modelo, int $precio) => ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => $modelo, 'precio_venta' => $precio, 'stock' => 20, 'activo' => true, 'calidad' => 'OLED']);
    $this->art = $articulo('A13', 10000);
    $this->caro = $articulo('A54', 14000);
    $this->barato = $articulo('A03', 7000);
    $this->cliente = Cliente::create(['nombre' => 'Mario', 'apellido' => 'Díaz']);
    $this->prov = Proveedor::create(['nombre' => 'Repuestos Sur', 'activo' => true]);
    $this->categoria = GastoCategoria::query()->where('activo', true)->firstOrFail();
});

function ctmComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Operación por su ruta, sin errores. */
function ctmPost(string $ruta, mixed $parametros = [], array $datos = [], ?User $u = null): void
{
    ctmComo($u ?? test()->admin)->post(route($ruta, $parametros), $datos)->assertRedirect()->assertSessionHasNoErrors();
}

function ctmConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        $r = Invariantes::$control();
        expect($r['estado'])->toBe('ok', $control.': '.implode(' | ', $r['ejemplos']));
    }
}

/** Lo que dice el sistema en cada cuenta de efectivo (id => saldo). */
function ctmConteo(): array
{
    return collect(Jornadas::cuentasEfectivo())->pluck('saldo', 'id')->all();
}

/** Lo que tiene que quedar; después se cierra contando ese efectivo y no puede haber diferencia. */
function ctmQueda(string $efectivo, string $transferencia): void
{
    expect(Jornadas::saldo('efectivo'))->toBe($efectivo, 'efectivo')
        ->and(Jornadas::saldo('transferencia'))->toBe($transferencia, 'transferencia');
    ctmConsistente();

    ctmPost('panel.caja_dia.cierre.iniciar', [], [], test()->vendedor);
    ctmPost('panel.caja_dia.cierre', [], ['cuentas' => ctmConteo()], test()->vendedor);
    $j = Jornadas::de(Jornadas::hoy());
    expect(Dinero::normalizar($j->getRawOriginal('efectivo_contado')))->toBe($efectivo)
        ->and(Dinero::normalizar($j->getRawOriginal('efectivo_diferencia')))->toBe('0.00');
}

function ctmVender(array $pagos, bool $conCliente = false, ?string $excedente = null, int $cantidad = 1): Venta
{
    ctmPost('panel.ventas.store', [], [
        'lineas' => [['tipo' => 'articulo', 'id' => test()->art->id, 'cantidad' => $cantidad, 'precio' => null]],
        'pagos' => $pagos, 'descuento' => '0', 'cliente_id' => $conCliente ? test()->cliente->id : null, 'excedente' => $excedente,
    ]);

    return Venta::query()->latest('id')->firstOrFail();
}

function ctmAnularVenta(Venta $v): void
{
    ctmPost('panel.ventas.anular', $v, ['motivo' => 'Se arrepintió', 'stock' => 'vuelve', 'vuelve_al_stock' => true]);
}

function ctmEfectivo(string $importe): array
{
    return ['medio' => 'efectivo', 'importe' => $importe];
}

function ctmTransferencia(string $importe, string $llegada = 'llego'): array
{
    return ['medio' => 'transferencia', 'importe' => $importe, 'llegada' => $llegada];
}

function ctmDevolver(Venta $v, string $modalidad, array $extra = []): void
{
    ctmPost('panel.ventas.devoluciones', $v, $extra + ['motivo' => 'Falla de fábrica', 'modalidad' => $modalidad,
        'items' => [['detalle_id' => $v->detalles()->firstOrFail()->id, 'cantidad' => 1, 'destino' => 'stock']]]);
}

function ctmCambiar(ArticuloInventario $por, array $extra): void
{
    ctmDevolver(ctmVender([ctmEfectivo('10000')]), 'cambio', ['cambio' => $extra + ['lineas' => [['tipo' => 'articulo', 'id' => $por->id, 'cantidad' => 1]], 'pagos' => []]]);
}

function ctmOrden(string $precio = '30000'): OrdenReparacion
{
    $o = e17Orden(test()->admin);
    e17CotizarYAprobar($o, test()->admin, $precio);

    return $o->fresh();
}

function ctmPagarOrden(OrdenReparacion $o, array $datos): void
{
    ctmPost('panel.ordenes.pagos', $o, $datos);
}

function ctmCuentaCorriente(string $tipo, string $importe, array $extra = []): void
{
    ctmPost('panel.clientes.movimientos.store', test()->cliente, $extra + ['tipo' => $tipo, 'importe' => $importe, 'concepto' => 'Movimiento de prueba',
        'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i')]);
}

function ctmGasto(string $importe): void
{
    ctmPost('panel.finanzas.gastos.store', [], ['categoria_id' => test()->categoria->id, 'descripcion' => 'Limpieza', 'importe' => $importe, 'medio' => 'efectivo']);
}

function ctmProveedor(array $datos): void
{
    ctmPost('panel.finanzas.proveedores.store', test()->prov, $datos);
}

function ctmRetiro(): RetiroCaja
{
    ctmPost('panel.caja_dia.retiros.store', [], ['importe' => '20000', 'motivo' => 'Comprar repuestos'], test()->vendedor);

    return RetiroCaja::query()->latest('id')->firstOrFail();
}

/** Compra de $15.000 con un retiro de $20.000 y $5.000 de vuelto. */
function ctmComprarConRetiro(): void
{
    ctmPost('panel.caja_dia.retiros.compra', ctmRetiro(), ['lineas' => [['articulo_inventario_id' => test()->art->id, 'cantidad' => 1, 'importe' => '15000']], 'vuelto' => '5000'], test()->vendedor);
}

function ctmCajaManual(array $datos): void
{
    ctmPost('panel.finanzas.caja.store', [], $datos);
}

function ctmEntreCuentas(int $origen, int $destino, array $datos): void
{
    ctmPost('panel.finanzas.transferencias.store', [], ['cuenta_origen_id' => $origen, 'cuenta_destino_id' => $destino] + $datos);
}

function ctmAvatar(): void
{
    test()->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
}

function ctmContable(string $tipo): int
{
    return CuentaContable::query()->where('imputable', true)->where('activa', true)->where('tipo', $tipo)->firstOrFail()->id;
}

dataset('movimientos', [
    // ------------------------------------------------------------ ventas
    'venta de contado' => [fn () => ctmVender([ctmEfectivo('10000')]), '110000.00', '100000.00'],
    'venta con vuelto: entra el precio, no el billete' => [fn () => ctmVender([ctmEfectivo('20000')], false, 'vuelto'), '110000.00', '100000.00'],
    'venta con pago combinado' => [fn () => ctmVender([ctmEfectivo('4000'), ctmTransferencia('6000')]), '104000.00', '106000.00'],
    'venta combinada con vuelto: sale del efectivo' => [fn () => ctmVender([ctmTransferencia('6000'), ctmEfectivo('5000')], false, 'vuelto'), '104000.00', '106000.00'],
    'venta con excedente a cuenta: entra todo' => [fn () => ctmVender([ctmEfectivo('15000')], true, 'a_cuenta'), '115000.00', '100000.00'],
    'venta fiada: no entra nada' => [fn () => ctmVender([], true), '100000.00', '100000.00'],
    'venta con una parte fiada y pago posterior' => [function () {
        $v = ctmVender([ctmEfectivo('3000')], true);
        ctmPost('panel.ventas.pagos', $v, ['importe' => '7000', 'medio' => 'efectivo']);
    }, '110000.00', '100000.00'],
    'venta con saldo a favor: no entra dinero otra vez' => [function () {
        ctmVender([ctmEfectivo('20000')], true, 'a_cuenta');
        ctmVender([['medio' => 'saldo', 'importe' => '10000']], true);
    }, '120000.00', '100000.00'],
    'venta con transferencia que llega más tarde' => [fn () => ctmVender([ctmTransferencia('10000', 'despues')], true), '100000.00', '110000.00'],
    'transferencia que no llegó' => [function () {
        ctmVender([ctmTransferencia('10000', 'despues')], true);
        ctmPost('panel.transferencias.no_llego', TransferenciaConfirmacion::query()->sole()->id, ['motivo' => 'Nunca entró']);
    }, '100000.00', '100000.00'],
    'venta anulada sin cliente' => [fn () => ctmAnularVenta(ctmVender([ctmEfectivo('4000'), ctmTransferencia('6000')])), '100000.00', '100000.00'],
    'venta anulada con cliente y excedente a cuenta' => [fn () => ctmAnularVenta(ctmVender([ctmEfectivo('15000')], true, 'a_cuenta')), '100000.00', '100000.00'],

    // ------------------------------------------------------------ devoluciones
    'devolución parcial con reintegro en efectivo' => [fn () => ctmDevolver(ctmVender([ctmEfectivo('20000')], false, null, 2), 'reintegro', ['medio' => 'efectivo']), '110000.00', '100000.00'],
    'devolución en efectivo de una venta por transferencia' => [fn () => ctmDevolver(ctmVender([ctmTransferencia('10000')]), 'reintegro', ['medio' => 'efectivo']), '90000.00', '110000.00'],
    'devolución con saldo a favor: no sale dinero' => [fn () => ctmDevolver(ctmVender([ctmEfectivo('10000')], true), 'saldo'), '110000.00', '100000.00'],
    'devolución de una venta impaga: no sale dinero' => [fn () => ctmDevolver(ctmVender([], true), 'reintegro', ['medio' => 'efectivo']), '100000.00', '100000.00'],
    'cambio por uno más caro: entra la diferencia' => [fn () => ctmCambiar(test()->caro, ['pagos' => [ctmEfectivo('4000')]]), '114000.00', '100000.00'],
    'cambio por uno más barato: sale la diferencia' => [fn () => ctmCambiar(test()->barato, ['medio_excedente' => 'efectivo']), '107000.00', '100000.00'],
    'venta anulada después de una devolución en efectivo' => [function () {
        $v = ctmVender([ctmEfectivo('20000')], false, null, 2);
        ctmDevolver($v, 'reintegro', ['medio' => 'efectivo']);
        ctmAnularVenta($v);
    }, '100000.00', '100000.00'],

    // ------------------------------------------------------------ órdenes
    'seña de una orden sin aprobar' => [fn () => ctmPagarOrden(e17Orden(test()->admin), ['importe' => '5000', 'medio' => 'efectivo', 'tipo' => 'sena']), '105000.00', '100000.00'],
    'pago combinado de una orden' => [fn () => ctmPagarOrden(ctmOrden(), ['pagos' => [ctmEfectivo('10000'), ctmTransferencia('20000')]]), '110000.00', '120000.00'],
    'pago de una orden con vuelto' => [fn () => ctmPagarOrden(ctmOrden(), ['importe' => '40000', 'medio' => 'efectivo', 'excedente' => 'vuelto']), '130000.00', '100000.00'],
    'pago de una orden con excedente a cuenta' => [fn () => ctmPagarOrden(ctmOrden(), ['importe' => '40000', 'medio' => 'efectivo', 'excedente' => 'a_cuenta']), '140000.00', '100000.00'],
    'pago con recargo del medio: entra el total cobrado' => [function () {
        MedioPago::query()->where('clave', 'efectivo')->update(['recargo_porcentaje' => '10']);
        ctmPagarOrden(ctmOrden(), ['importe' => '30000', 'medio' => 'efectivo']);
    }, '133000.00', '100000.00'],
    'pago con recargo y vuelto: entra lo cobrado con recargo' => [function () {
        MedioPago::query()->where('clave', 'efectivo')->update(['recargo_porcentaje' => '10']);
        ctmPagarOrden(ctmOrden(), ['importe' => '40000', 'medio' => 'efectivo', 'excedente' => 'vuelto']);
    }, '133000.00', '100000.00'],
    'doble clic en el pago: entra una sola vez' => [function () {
        $o = ctmOrden();
        foreach ([1, 2] as $vez) {
            ctmPagarOrden($o, ['importe' => '10000', 'medio' => 'efectivo', 'token' => str_repeat('a', 40)]);
        }
    }, '110000.00', '100000.00'],
    'entrega cobrando el saldo' => [function () {
        $o = ctmOrden();
        ctmPagarOrden($o, ['importe' => '10000', 'medio' => 'efectivo']);
        OrdenReparacion::query()->whereKey($o->id)->update(['estado' => 'listo_para_retirar']);
        ctmPost('panel.ordenes.entrega', $o, ['retirado_por' => 'Laura Gómez', 'conformidad' => true, 'pago_importe' => '20000', 'pago_medio' => 'efectivo']);
    }, '130000.00', '100000.00'],
    'devolución de dinero de una orden' => [function () {
        $o = e17Orden(test()->admin);
        ctmPagarOrden($o, ['importe' => '30000', 'medio' => 'efectivo', 'tipo' => 'sena']);
        ctmPost('panel.ordenes.devolucion', $o, ['importe' => '12000', 'medio' => 'efectivo']);
    }, '118000.00', '100000.00'],

    // ------------------------------------------------------------ cuenta corriente
    'pago y devolución en cuenta corriente' => [function () {
        ctmVender([], true);
        ctmCuentaCorriente('pago', '10000', ['medio' => 'efectivo']);
        ctmCuentaCorriente('ajuste', '3000', ['sentido' => 'a_favor', 'observaciones' => 'Demora en la entrega']);
        ctmCuentaCorriente('devolucion', '3000', ['medio' => 'efectivo']);
    }, '107000.00', '100000.00'],
    'pago en cuenta corriente revertido' => [function () {
        ctmVender([], true);
        ctmCuentaCorriente('pago', '10000', ['medio' => 'efectivo']);
        ctmPost('panel.clientes.movimientos.revertir', [test()->cliente, ClienteMovimiento::query()->where('tipo', 'pago')->sole()], ['motivo' => 'Era otro cliente']);
    }, '100000.00', '100000.00'],
    'crédito, cargo y ajuste no mueven dinero' => [function () {
        foreach (['credito', 'cargo', 'ajuste'] as $tipo) {
            ctmCuentaCorriente($tipo, '5000', ['sentido' => 'a_favor', 'observaciones' => 'Prueba de ajuste']);
        }
    }, '100000.00', '100000.00'],

    // ------------------------------------------------------------ gastos y proveedores
    'gasto en efectivo con centavos' => [fn () => ctmGasto('2500,50'), '97499.50', '100000.00'],
    'gasto anulado' => [function () {
        ctmGasto('2500');
        ctmPost('panel.finanzas.gastos.anular', Gasto::query()->sole(), ['motivo' => 'Cargado dos veces']);
    }, '100000.00', '100000.00'],
    'gasto recurrente: sale recién al registrarlo' => [function () {
        ctmPost('panel.finanzas.recurrentes.store', [], ['descripcion' => 'Internet', 'categoria_id' => test()->categoria->id, 'importe' => '8000', 'medio' => 'efectivo',
            'periodicidad' => 'mensual', 'proxima_fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d')]);
        expect(Jornadas::saldo('efectivo'))->toBe('100000.00');
        ctmPost('panel.finanzas.recurrentes.registrar', GastoRecurrente::query()->sole());
    }, '92000.00', '100000.00'],
    'compra a cuenta y pago parcial' => [function () {
        ctmProveedor(['tipo' => 'compra', 'importe' => '30000']);
        ctmProveedor(['tipo' => 'pago', 'importe' => '12000', 'medio' => 'efectivo']);
    }, '88000.00', '100000.00'],
    'compra pagada en el momento: sale una sola vez' => [fn () => ctmProveedor(['tipo' => 'compra', 'importe' => '30000', 'pagar_ahora' => 'efectivo']), '70000.00', '100000.00'],
    'devolución de mercadería y nota de crédito: no mueven dinero' => [function () {
        ctmProveedor(['tipo' => 'compra', 'importe' => '30000']);
        ctmProveedor(['tipo' => 'devolucion', 'importe' => '5000']);
        ctmProveedor(['tipo' => 'nota_credito', 'importe' => '5000']);
    }, '100000.00', '100000.00'],
    'pago a proveedor revertido' => [function () {
        ctmProveedor(['tipo' => 'compra', 'importe' => '30000', 'pagar_ahora' => 'efectivo']);
        ctmPost('panel.finanzas.proveedores.revertir', ProveedorMovimiento::query()->where('tipo', 'pago')->sole(), ['motivo' => 'Se pagó después']);
    }, '100000.00', '100000.00'],

    // ------------------------------------------------------------ retiros
    'retiro' => [fn () => ctmRetiro(), '80000.00', '100000.00'],
    'retiro, compra y vuelto' => [fn () => ctmComprarConRetiro(), '85000.00', '100000.00'],
    'compra y vuelto revertidos: solo se deshace el vuelto' => [function () {
        ctmComprarConRetiro();
        ctmPost('panel.caja_dia.compras.revertir', RetiroRendicion::query()->where('tipo', 'mercaderia')->sole(), ['motivo' => 'Artículo equivocado'], test()->socio);
        ctmPost('panel.caja_dia.devoluciones.revertir', RetiroRendicion::query()->where('tipo', 'devolucion')->sole(), ['motivo' => 'No hubo vuelto'], test()->socio);
    }, '80000.00', '100000.00'],
    'retiro rendido con gasto y devolución: el gasto no sale otra vez' => [fn () => ctmPost('panel.caja_dia.retiros.rendir', ctmRetiro(), ['lineas' => [
        ['tipo' => 'devolucion', 'importe' => '4000'], ['tipo' => 'gasto', 'importe' => '16000', 'categoria_id' => test()->categoria->id]]], test()->socio), '84000.00', '100000.00'],
    'retiro anulado' => [fn () => ctmPost('panel.caja_dia.retiros.anular', ctmRetiro(), ['motivo' => 'No se usó'], test()->socio), '100000.00', '100000.00'],

    // ------------------------------------------------------------ tesorería
    'ingreso, ajuste y transferencia entre medios' => [function () {
        ctmCajaManual(['tipo' => 'ingreso', 'importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Venta de cajas']);
        ctmCajaManual(['tipo' => 'ajuste', 'sentido' => -1, 'importe' => '300', 'medio' => 'efectivo', 'concepto' => 'Faltante', 'observaciones' => 'Redondeo del cambio']);
        ctmCajaManual(['tipo' => 'transferencia', 'importe' => '40000', 'medio' => 'efectivo', 'medio_destino' => 'transferencia']);
    }, '64700.00', '140000.00'],
    'transferencia entre medios anulada: vuelven las dos puntas' => [function () {
        ctmCajaManual(['tipo' => 'transferencia', 'importe' => '40000', 'medio' => 'efectivo', 'medio_destino' => 'transferencia']);
        ctmPost('panel.finanzas.caja.anular', CajaMovimiento::query()->where('tipo', 'transferencia')->firstOrFail(), ['motivo' => 'No se depositó']);
    }, '100000.00', '100000.00'],
    'depósito de efectivo en el banco' => [fn () => ctmEntreCuentas(CuentaDesconocida::id('efectivo'), test()->banco->id, ['importe' => '25000']), '75000.00', '125000.00'],
    'entre dos cuentas de efectivo: el total no cambia' => [function () {
        $fuerte = Cuentas::crearCuenta(['nombre' => 'Caja fuerte', 'tipo' => 'efectivo'], test()->admin);
        ctmEntreCuentas(CuentaDesconocida::id('efectivo'), $fuerte->id, ['importe' => '25000']);
        expect(Cuentas::saldo($fuerte->id))->toBe('25000.00');
    }, '100000.00', '100000.00'],
    'acreditación con comisión' => [function () {
        $tarjeta = Cuentas::crearCuenta(['nombre' => 'Tarjetas', 'tipo' => 'banco', 'medio' => 'tarjeta'], test()->admin);
        Tesoreria::ingreso(['importe' => '10000', 'medio' => 'tarjeta', 'cuenta_financiera_id' => $tarjeta->id, 'concepto' => 'Cupones'], test()->admin);
        ctmPost('panel.finanzas.acreditaciones.store', [], ['cuenta_origen_id' => $tarjeta->id, 'cuenta_destino_id' => test()->banco->id, 'bruto' => '10000',
            'comision' => '700', 'cuenta_comision_id' => ctmContable('egreso')]);
        expect(Jornadas::saldo('tarjeta'))->toBe('0.00');
    }, '100000.00', '109300.00'],
    'aporte y retiro de socio en efectivo' => [function () {
        $base = ['socio_id' => Socio::query()->create(['nombre' => 'Socia', 'activo' => true])->id, 'cuenta_financiera_id' => CuentaDesconocida::id('efectivo'),
            'observaciones' => 'Movimiento del dueño', 'cuenta_contrapartida_id' => ctmContable('patrimonio')];
        ctmPost('panel.finanzas.socios.movimiento', [], ['tipo' => 'aporte', 'importe' => '20000'] + $base);
        ctmPost('panel.finanzas.socios.movimiento', [], ['tipo' => 'retiro', 'importe' => '50000'] + $base);
    }, '70000.00', '100000.00'],
    'retiro del socio desde «Efectivo desconocido»' => [fn () => ctmPost('panel.finanzas.cuenta_desconocida.retiro', [],
        ['importe' => '10000', 'observaciones' => 'Lo usé yo', 'cuenta_financiera_id' => CuentaDesconocida::id('efectivo')], test()->socio), '90000.00', '100000.00'],
    'cierre por cuenta con ajuste: corrige una sola vez' => [fn () => ctmPost('panel.finanzas.cuentas.cierre', CuentaDesconocida::id('efectivo'),
        ['saldo_contado' => '99000', 'observaciones' => 'Faltan mil', 'ajustar' => true]), '99000.00', '100000.00'],

    // ------------------------------------------------------------ divisas
    'compra y venta de divisa con efectivo: la divisa no se suma a los pesos' => [function () {
        Divisas::crear(['codigo' => 'USDT', 'nombre' => 'Dólar Binance', 'valor' => '1000'], test()->admin);
        $divisa = Cuentas::crearCuenta(['nombre' => 'Divisa en caja', 'tipo' => 'efectivo', 'moneda' => 'USDT'], test()->admin);
        ctmEntreCuentas(CuentaDesconocida::id('efectivo'), $divisa->id, ['importe' => '50000', 'cantidad_destino' => '50']);
        expect(Jornadas::saldo('efectivo'))->toBe('50000.00');
        ctmEntreCuentas($divisa->id, CuentaDesconocida::id('efectivo'), ['importe' => '24000', 'cantidad_origen' => '20']);
    }, '74000.00', '100000.00'],

    // ------------------------------------------------------------ modo avatar
    'avatar: corregir el importe de un cobro' => [function () {
        $o = ctmOrden('28000');
        ctmPagarOrden($o, ['importe' => '1000', 'medio' => 'efectivo']);
        ctmAvatar();
        ctmComo(test()->admin)->put(route('panel.avatar.cobro', ['orden', $o->id]), ['pago' => OrdenPago::query()->sole()->id, 'importe' => '28000', 'motivo' => 'Error de tipeo'])
            ->assertSessionHasNoErrors();
    }, '128000.00', '100000.00'],
    'avatar: pasar un gasto de efectivo a transferencia' => [function () {
        ctmGasto('2500');
        ctmAvatar();
        ctmComo(test()->admin)->put(route('panel.avatar.gasto.editar', Gasto::query()->sole()), ['categoria_id' => test()->categoria->id, 'descripcion' => 'Limpieza',
            'importe' => '3000', 'medio' => 'transferencia', 'motivo' => 'Se transfirió'])->assertSessionHasNoErrors();
    }, '100000.00', '97000.00'],
    'avatar: mover un cobro de cuenta y después anular la venta' => [function () {
        $fuerte = Cuentas::crearCuenta(['nombre' => 'Caja fuerte', 'tipo' => 'efectivo'], test()->admin);
        $v = ctmVender([ctmEfectivo('10000')]);
        ctmAvatar();
        ctmPost('panel.avatar.caja.mover', CajaMovimiento::query()->where('tipo', 'cobro_venta')->sole(), ['cuenta_financiera_id' => $fuerte->id, 'motivo' => 'Se guardó ahí']);
        expect(Jornadas::saldo('efectivo'))->toBe('110000.00')->and(Cuentas::saldo($fuerte->id))->toBe('10000.00');
        ctmAnularVenta($v);
        expect(Cuentas::saldo($fuerte->id))->toBe('0.00');
    }, '100000.00', '100000.00'],
    'avatar: eliminar y recuperar un ingreso' => [function () {
        ctmCajaManual(['tipo' => 'ingreso', 'importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Venta de cajas']);
        $m = CajaMovimiento::query()->where('concepto', 'Venta de cajas')->sole();
        ctmAvatar();
        ctmPost('panel.avatar.caja.eliminar', $m, ['motivo' => 'Cargado por error', 'confirmacion' => 'ELIMINAR']);
        expect(Jornadas::saldo('efectivo'))->toBe('100000.00');
        ctmPost('panel.avatar.caja.recuperar', $m, ['motivo' => 'Era real', 'confirmacion' => 'RECUPERAR']);
    }, '105000.00', '100000.00'],
    'avatar: revertir el cobro de una orden y eliminarla' => [function () {
        $o = ctmOrden();
        ctmPagarOrden($o, ['importe' => '30000', 'medio' => 'efectivo']);
        ctmAvatar();
        ctmPost('panel.avatar.revertir', ['orden', $o->id], ['movimiento' => ClienteMovimiento::query()->where('tipo', 'pago')->sole()->id, 'motivo' => 'Prueba', 'confirmacion' => 'REVERTIR']);
        ctmComo(test()->admin)->delete(route('panel.avatar.eliminar', ['orden', $o->id]), ['motivo' => 'Duplicada', 'confirmacion' => $o->numero])->assertSessionHasNoErrors();
    }, '100000.00', '100000.00'],
]);

test('cada operación deja en la caja exactamente lo que entró o salió', function (Closure $operacion, string $efectivo, string $transferencia) {
    ctmPost('panel.caja_dia.apertura', [], ['cuentas' => ctmConteo()], $this->vendedor);
    $operacion();
    ctmQueda($efectivo, $transferencia);
})->with('movimientos');

test('una jornada completa: lo contado en el cajón coincide con el cierre y con la apertura del día siguiente', function () {
    ctmPost('panel.caja_dia.apertura', [], ['cuentas' => ctmConteo()], $this->vendedor);
    $cajon = 100000;

    ctmVender([ctmEfectivo('20000')], false, 'vuelto');
    $cajon += 20000 - 10000;
    $v = ctmVender([ctmEfectivo('4000'), ctmTransferencia('6000')]);
    $cajon += 4000;
    $o = e17Orden($this->admin);
    ctmPagarOrden($o, ['importe' => '30000', 'medio' => 'efectivo', 'tipo' => 'sena']);
    $cajon += 30000;
    ctmGasto('7500');
    $cajon -= 7500;
    ctmComprarConRetiro();
    $cajon -= 20000 - 5000;
    ctmProveedor(['tipo' => 'compra', 'importe' => '12000', 'pagar_ahora' => 'efectivo']);
    $cajon -= 12000;
    ctmPost('panel.ordenes.devolucion', $o, ['importe' => '1000', 'medio' => 'efectivo']);
    $cajon -= 1000;
    ctmAnularVenta($v);
    $cajon -= 4000;
    ctmEntreCuentas(CuentaDesconocida::id('efectivo'), $this->banco->id, ['importe' => '40000']);
    $cajon -= 40000;

    ctmQueda(number_format($cajon, 2, '.', ''), '140000.00');

    Carbon::setTestNow(now()->addDay());
    expect(Jornadas::saldo('efectivo'))->toBe(number_format($cajon, 2, '.', ''));
    ctmPost('panel.caja_dia.apertura', [], ['cuentas' => ctmConteo()], $this->vendedor);
    ctmQueda(number_format($cajon, 2, '.', ''), '140000.00');
});

test('el pago desde la ficha del cliente entra en la cuenta elegida; una cuenta de otro medio se rechaza', function () {
    $otroBanco = Cuentas::crearCuenta(['nombre' => 'Banco Dos', 'tipo' => 'banco'], $this->admin);
    ctmCuentaCorriente('cargo', '8000');

    ctmCuentaCorriente('pago', '5000', ['medio' => 'transferencia', 'cuenta_financiera_id' => $otroBanco->id]);
    expect(CajaMovimiento::query()->where('tipo', 'cobro_cuenta')->sole()->cuenta_financiera_id)->toBe($otroBanco->id);

    // Sin elegir: la cuenta por defecto del medio, como siempre.
    ctmCuentaCorriente('pago', '1000', ['medio' => 'transferencia']);
    expect(CajaMovimiento::query()->where('tipo', 'cobro_cuenta')->latest('id')->first()->cuenta_financiera_id)->toBe($this->banco->id);

    ctmComo($this->admin)->post(route('panel.clientes.movimientos.store', $this->cliente), ['tipo' => 'pago', 'importe' => '1000', 'concepto' => 'Pago',
        'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'efectivo', 'cuenta_financiera_id' => $otroBanco->id])
        ->assertSessionHasErrors('cuenta_financiera_id');
    expect(CajaMovimiento::query()->where('tipo', 'cobro_cuenta')->count())->toBe(2);
    ctmConsistente();
});
