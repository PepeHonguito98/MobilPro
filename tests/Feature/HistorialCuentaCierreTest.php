<?php

/**
 * Historial de ventas en Nueva venta, la cuenta de la que sale el pago de una compra (también en divisa) y el cierre como
 * «Orden lista» de la orden que tomó otro técnico, firmado con el control de calidad de quien cierra.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\OrdenControlCalidad;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Compras;
use App\Support\Tesoreria\Cuentas;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->socio = e17Usuario('socio', ['name' => 'Sofía Socia']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->tecnico2 = e17Usuario('tecnico', ['name' => 'Técnico Dos']);
    $this->asistente = e17Usuario('asistente', ['name' => 'Ana Asistente']);
});

function hccComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Control de calidad con todos los puntos verificados. */
function hccControl(): array
{
    return collect(config('taller.control_calidad'))->map(fn () => ['resultado' => 'verificado'])->all();
}

/** Orden con reparación autorizada, tomada por el técnico uno (queda en reparación). */
function hccOrdenTomada(): mixed
{
    $o = e17Orden(test()->vendedor, ['autorizacion_previa_importe' => '50000', 'autorizacion_previa_detalle' => 'Cambio de pin']);
    hccComo(test()->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();

    return $o->fresh();
}

test('historial de ventas: devuelve las últimas, el buscador filtra y exige ver ventas', function () {
    $producto = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 1000, 'stock' => 10, 'activo' => true]);
    foreach (['Lucía', 'Marcos'] as $nombre) {
        $cliente = Cliente::create(['nombre' => $nombre, 'apellido' => 'Pérez']);
        hccComo($this->vendedor)->post(route('panel.ventas.store'), [
            'cliente_id' => $cliente->id, 'descuento' => '0',
            'lineas' => [['tipo' => 'articulo', 'id' => $producto->id, 'cantidad' => 1, 'precio' => null]],
            'pagos' => [['medio' => 'efectivo', 'importe' => '1000']],
        ])->assertSessionHasNoErrors();
    }

    $todas = hccComo($this->vendedor)->getJson(route('panel.ventas.historial'))->assertOk()->json();
    expect($todas)->toHaveCount(2)->and($todas[0]['cliente']['nombre'])->toContain('Marcos');

    $filtradas = hccComo($this->vendedor)->getJson(route('panel.ventas.historial', ['buscar' => 'Lucía']))->assertOk()->json();
    expect($filtradas)->toHaveCount(1)->and($filtradas[0]['cliente']['nombre'])->toContain('Lucía');

    hccComo($this->tecnico)->getJson(route('panel.ventas.historial'))->assertForbidden();
});

test('la compra pagada sale de la cuenta elegida, en pesos', function () {
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco Pesos', 'tipo' => 'banco'], $this->admin);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => $banco->medio, 'cuenta_financiera_id' => $banco->id, 'concepto' => 'Fondo'], $this->admin);
    $proveedor = Proveedor::create(['nombre' => 'PROV A', 'activo' => true]);

    hccComo($this->socio)->post(route('panel.compras.store'), [
        'proveedor_id' => $proveedor->id, 'importe' => '30000', 'comprobante_tipo' => 'factura',
        'pagar_ahora' => $banco->medio, 'cuenta_financiera_id' => $banco->id,
    ])->assertSessionHasNoErrors();

    $pago = ProveedorMovimiento::query()->where('tipo', 'pago')->sole();
    $caja = CajaMovimiento::query()->where('referencia_type', $pago->getMorphClass())->where('referencia_id', $pago->id)->sole();
    expect((int) $caja->cuenta_financiera_id)->toBe($banco->id)
        ->and(Dinero::normalizar((string) $caja->getRawOriginal('importe')))->toBe('30000.00');
});

test('la compra pagada desde una cuenta en divisa: el pago es cantidad por cotización y lo que falta queda por pagar', function () {
    Divisas::crear(['codigo' => 'USDT', 'nombre' => 'Dólar Binance', 'valor' => '1000'], $this->admin);
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco Pesos', 'tipo' => 'banco'], $this->admin);
    $binance = Cuentas::crearCuenta(['nombre' => 'Binance', 'tipo' => 'billetera', 'moneda' => 'USDT'], $this->admin);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => $banco->medio, 'cuenta_financiera_id' => $banco->id, 'concepto' => 'Fondo'], $this->admin);
    hccComo($this->admin)->post(route('panel.finanzas.transferencias.store'), ['cuenta_origen_id' => $banco->id,
        'cuenta_destino_id' => $binance->id, 'importe' => '50000', 'cantidad_destino' => '50'])->assertSessionHasNoErrors();
    $proveedor = Proveedor::create(['nombre' => 'PROV A', 'activo' => true]);

    hccComo($this->admin)->post(route('panel.compras.store'), [
        'proveedor_id' => $proveedor->id, 'importe' => '30000', 'comprobante_tipo' => 'factura',
        'pagar_ahora' => $binance->medio, 'cuenta_financiera_id' => $binance->id, 'importe_moneda' => '20', 'cotizacion' => '1000',
    ])->assertSessionHasNoErrors();

    $pago = ProveedorMovimiento::query()->where('tipo', 'pago')->sole();
    $caja = CajaMovimiento::query()->where('referencia_type', $pago->getMorphClass())->where('referencia_id', $pago->id)->sole();
    expect((int) $caja->cuenta_financiera_id)->toBe($binance->id)
        ->and(Dinero::normalizar((string) $pago->getRawOriginal('importe')))->toBe('20000.00')
        ->and(Cuentas::saldo($binance->id))->toBe('30.00')
        // Pagó 20.000 de 30.000: quedan 10.000 por pagar.
        ->and(Compras::pendientes($proveedor->id)->sole()['pendiente'])->toBe('10000.00');
});

test('otra persona con control de calidad cierra la orden de un técnico: firma el control y la reparación queda del técnico', function () {
    $o = hccOrdenTomada();
    // Sin control no se cierra: el control es la firma.
    hccComo($this->vendedor)->post(route('panel.ordenes.cerrar_con_control', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin'])
        ->assertSessionHasErrors('control');
    expect($o->fresh()->estado)->toBe('en_reparacion');

    hccComo($this->vendedor)->post(route('panel.ordenes.cerrar_con_control', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin', 'control' => hccControl()])
        ->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('listo_para_retirar')
        ->and($o->reparacion_tecnico_id)->toBe($this->tecnico->id)
        ->and($o->tecnico_id)->toBe($this->tecnico->id)
        ->and((int) OrdenControlCalidad::query()->where('orden_id', $o->id)->value('user_id'))->toBe($this->vendedor->id)
        ->and($o->historial()->reorder()->orderByDesc('id')->value('observacion'))->toContain('control de calidad de Vera Vendedora; reparación de Técnico Uno');
});

test('quedarse con la reparación: el socio puede, el técnico no; solo como ORDEN LISTA', function () {
    $o = hccOrdenTomada();
    hccComo($this->tecnico2)->post(route('panel.ordenes.cerrar_con_control', $o), [
        'resultado' => 'ok', 'trabajo' => 'Cambio de pin', 'control' => hccControl(), 'reparacion_mia' => true,
    ])->assertSessionHasErrors('reparacion_mia');
    hccComo($this->tecnico2)->post(route('panel.ordenes.cerrar_con_control', $o), ['resultado' => 'no_reparada', 'control' => hccControl()])
        ->assertSessionHasErrors('resultado');
    expect($o->fresh()->estado)->toBe('en_reparacion');

    hccComo($this->socio)->post(route('panel.ordenes.cerrar_con_control', $o), [
        'resultado' => 'ok', 'trabajo' => 'Cambio de pin', 'control' => hccControl(), 'reparacion_mia' => true,
    ])->assertSessionHasNoErrors();
    expect($o->fresh()->reparacion_tecnico_id)->toBe($this->socio->id);
});

test('cerrar con control exige la capacidad y que la orden sea de otro técnico; la ficha lo ofrece', function () {
    $o = hccOrdenTomada();
    hccComo($this->asistente)->post(route('panel.ordenes.cerrar_con_control', $o), ['resultado' => 'ok', 'trabajo' => 'x', 'control' => hccControl()])
        ->assertForbidden();
    hccComo($this->tecnico)->post(route('panel.ordenes.cerrar_con_control', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin', 'control' => hccControl()])
        ->assertSessionHasErrors('orden');

    hccComo($this->vendedor)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn ($p) => $p->where('orden.p01.cierre_con_control.tecnico', 'Técnico Uno')->where('orden.p01.cierre_con_control.puede_quedarsela', false));
    hccComo($this->tecnico)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn ($p) => $p->where('orden.p01.cierre_con_control', null));
});
