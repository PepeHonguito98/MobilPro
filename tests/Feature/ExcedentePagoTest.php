<?php

/**
 * Dinero a cuenta del cliente: un pago mayor que lo que se debe (venta o pago de una orden) se
 * entrega como vuelto o queda a favor del cliente, según lo que elija el usuario.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\OrdenPago;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 19000, 'stock' => 5, 'activo' => true, 'calidad' => 'INCELL']);
    $this->cliente = Cliente::create(['nombre' => 'Fulano', 'apellido' => 'Honguito']);
});

function exVender(array $datos)
{
    return test()->actingAs(test()->user)->post(route('panel.ventas.store'), $datos + [
        'descuento' => '0',
        'lineas' => [['tipo' => 'articulo', 'id' => test()->modulo->id, 'cantidad' => 1]],
    ]);
}

function exN(mixed $v): string
{
    return number_format((float) $v, 2, '.', '');
}

/** Dinero que entró (+) y salió (−) de la caja. */
function exCajaNeta(): string
{
    return number_format((float) CajaMovimiento::query()->selectRaw('COALESCE(SUM(importe * sentido), 0) AS n')->value('n'), 2, '.', '');
}

test('pago exacto: no pide elegir nada y entra a la caja el total', function () {
    exVender(['pagos' => [['medio' => 'efectivo', 'importe' => '19000']]])->assertSessionHasNoErrors();

    $venta = Venta::sole();
    expect($venta->estado)->toBe('pagada')
        ->and($venta->observaciones)->toBeNull()
        ->and(exCajaNeta())->toBe('19000.00')
        ->and(ClienteMovimiento::count())->toBe(0);
});

test('un pago mayor sin elegir qué hacer con la diferencia no se registra', function () {
    exVender(['cliente_id' => $this->cliente->id, 'pagos' => [['medio' => 'efectivo', 'importe' => '20000']]])
        ->assertSessionHasErrors(['pagos' => 'El pago supera lo que se debe en $ 1.000,00: elegí si se entrega como vuelto o queda a cuenta del cliente.']);

    expect(Venta::count())->toBe(0)->and(CajaMovimiento::count())->toBe(0)->and(ClienteMovimiento::count())->toBe(0)
        ->and($this->modulo->fresh()->stock)->toBe(5);
});

test('vuelto: entra a la caja solo el total y la diferencia queda anotada como vuelto, sin saldo a favor', function () {
    exVender(['pagos' => [['medio' => 'efectivo', 'importe' => '20000']], 'excedente' => 'vuelto'])->assertSessionHasNoErrors();

    $venta = Venta::sole();
    $caja = CajaMovimiento::sole();
    expect($venta->estado)->toBe('pagada')
        ->and($venta->observaciones)->toBe('Vuelto entregado: $ 1.000,00.')
        ->and(exN($venta->pagos()->sole()->importe))->toBe('19000.00')
        ->and($caja->tipo)->toBe('cobro_venta')
        ->and(exN($caja->importe))->toBe('19000.00')
        ->and($caja->observaciones)->toBe('Recibido $ 20.000,00 en efectivo · vuelto $ 1.000,00')
        ->and(exCajaNeta())->toBe('19000.00');

    // Con cliente, el vuelto tampoco deja nada a su favor.
    exVender(['cliente_id' => $this->cliente->id, 'pagos' => [['medio' => 'efectivo', 'importe' => '20000']], 'excedente' => 'vuelto'])->assertSessionHasNoErrors();
    expect(CuentaCorriente::saldo($this->cliente->id))->toBe('0.00')
        ->and(ClienteMovimiento::where('tipo', 'credito')->count())->toBe(0);
});

test('el vuelto solo sale del efectivo recibido', function () {
    exVender(['pagos' => [['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '20000']], 'excedente' => 'vuelto'])
        ->assertSessionHasErrors(['pagos' => 'El vuelto ($ 1.000,00) se entrega en efectivo y supera lo recibido en efectivo ($ 0,00).']);
    expect(Venta::count())->toBe(0);

    // Pago combinado: el vuelto se descuenta de la línea en efectivo.
    exVender(['pagos' => [['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '15000'], ['medio' => 'efectivo', 'importe' => '5000']], 'excedente' => 'vuelto'])
        ->assertSessionHasNoErrors();
    expect(Venta::sole()->pagos()->orderBy('id')->pluck('importe', 'medio')->all())->toBe(['transferencia' => '15000.00', 'efectivo' => '4000.00'])
        ->and(exCajaNeta())->toBe('19000.00');
});

test('a cuenta: la diferencia queda como dinero a favor del cliente, con origen en la venta y una sola vez', function () {
    exVender(['cliente_id' => $this->cliente->id, 'pagos' => [['medio' => 'efectivo', 'importe' => '20000']], 'excedente' => 'a_cuenta'])
        ->assertSessionHasNoErrors();

    $venta = Venta::sole();
    $credito = ClienteMovimiento::where('tipo', 'credito')->sole();
    expect($venta->estado)->toBe('pagada')
        ->and($venta->observaciones)->toBe('Quedó a cuenta del cliente: $ 1.000,00.')
        ->and(exN($venta->pagos()->sole()->importe))->toBe('19000.00')
        ->and(exN($credito->importe))->toBe('1000.00')
        ->and($credito->concepto)->toBe("Excedente a cuenta · Venta {$venta->numero}")
        ->and($credito->origen_type)->toBe('venta')->and($credito->origen_id)->toBe($venta->id)
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('1000.00')
        // Entra todo lo recibido, separado: el cobro de la venta y el dinero a cuenta, enlazados al movimiento.
        ->and(exCajaNeta())->toBe('20000.00')
        ->and(exN(CajaMovimiento::where('tipo', 'cobro_venta')->sole()->importe))->toBe('19000.00')
        ->and(exN(($a = CajaMovimiento::where('tipo', 'cobro_cuenta')->sole())->importe))->toBe('1000.00')
        ->and($a->cliente_movimiento_id)->toBe($credito->id)
        ->and($a->operacion)->not->toBeNull()
        ->and(CajaMovimiento::where('tipo', 'cobro_venta')->sole()->operacion)->toBe($a->operacion);

    // Historial del cliente: el ingreso a cuenta figura con su concepto.
    $this->actingAs($this->user)->get(route('panel.clientes.show', $this->cliente))->assertOk()
        ->assertSee('Excedente a cuenta', false);
});

test('a cuenta exige cliente: sin cliente no se registra nada', function () {
    exVender(['pagos' => [['medio' => 'efectivo', 'importe' => '20000']], 'excedente' => 'a_cuenta'])
        ->assertSessionHasErrors(['pagos' => 'Para dejar dinero a cuenta, la operación necesita un cliente. Elegí el cliente o entregá el vuelto.']);

    expect(Venta::count())->toBe(0)->and(CajaMovimiento::count())->toBe(0);
});

test('el dinero a cuenta se usa en otra venta y el historial muestra ingreso y utilización', function () {
    exVender(['cliente_id' => $this->cliente->id, 'pagos' => [['medio' => 'efectivo', 'importe' => '20000']], 'excedente' => 'a_cuenta'])->assertSessionHasNoErrors();

    exVender(['cliente_id' => $this->cliente->id, 'pagos' => [['medio' => 'saldo', 'importe' => '1000'], ['medio' => 'efectivo', 'importe' => '18000']]])
        ->assertSessionHasNoErrors();

    $segunda = Venta::latest('id')->first();
    expect($segunda->estado)->toBe('pagada')
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('0.00')
        ->and(ClienteMovimiento::where('tipo', 'aplicacion')->count())->toBe(2)
        // El saldo usado no es dinero: la caja suma lo recibido en las dos ventas.
        ->and(exCajaNeta())->toBe('38000.00');

    // No se puede volver a usar el mismo saldo.
    exVender(['cliente_id' => $this->cliente->id, 'pagos' => [['medio' => 'saldo', 'importe' => '1000'], ['medio' => 'efectivo', 'importe' => '18000']]])
        ->assertSessionHasErrors('pagos');
    expect(Venta::count())->toBe(2);
});

test('anular la venta revierte también el dinero que quedó a cuenta', function () {
    exVender(['cliente_id' => $this->cliente->id, 'pagos' => [['medio' => 'efectivo', 'importe' => '20000']], 'excedente' => 'a_cuenta'])->assertSessionHasNoErrors();
    $venta = Venta::sole();

    $this->actingAs($this->user)->post(route('panel.ventas.anular', $venta), ['motivo' => 'Error de carga', 'vuelve_al_stock' => true])->assertSessionHasNoErrors();

    expect($venta->fresh()->estado)->toBe('anulada')
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('0.00')
        ->and(exCajaNeta())->toBe('0.00');
});

test('órdenes: el pago mayor que el saldo queda a cuenta, una sola vez aunque se reenvíe', function () {
    $this->sinRolImplicito();
    $vendedor = e17Usuario('vendedor');
    $o = e17Orden($vendedor);
    e17CotizarYAprobar($o, $vendedor, '30000');
    auth()->forgetGuards();
    $token = str_repeat('a', 40);
    $enviar = fn (array $extra = []) => $this->actingAs($vendedor)->post(route('panel.ordenes.pagos', $o), [
        'pagos' => [['importe' => '31000', 'medio' => 'efectivo']], 'tipo' => 'pago', 'token' => $token,
    ] + $extra);

    $enviar()->assertSessionHasErrors('importe');
    expect(OrdenPago::where('orden_id', $o->id)->count())->toBe(0);
    $enviar(['excedente' => 'a_cuenta'])->assertSessionHasNoErrors();
    $enviar(['excedente' => 'a_cuenta'])->assertSessionHasNoErrors(); // doble clic: devuelve lo ya registrado

    $clienteId = $o->cliente_id;
    expect(ClienteMovimiento::where('tipo', 'credito')->where('concepto', "Excedente a cuenta · Orden {$o->numero}")->count())->toBe(1)
        ->and(CuentaCorriente::saldo($clienteId))->toBe('1000.00')
        ->and(exN(OrdenPago::where('orden_id', $o->id)->sole()->importe))->toBe('30000.00')
        ->and(exN(CajaMovimiento::where('tipo', 'cobro_cuenta')->sole()->importe))->toBe('1000.00');
});

test('órdenes: vuelto al entregar, sin saldo a favor', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $o = e17Orden($admin);
    e17CotizarYAprobar($o, $admin, '30000');
    auth()->forgetGuards();

    $this->actingAs($admin)->post(route('panel.ordenes.pagos', $o), [
        'pagos' => [['importe' => '32000', 'medio' => 'efectivo']], 'tipo' => 'pago', 'excedente' => 'vuelto',
    ])->assertSessionHasNoErrors();

    expect(CuentaCorriente::saldo($o->cliente_id))->toBe('0.00')
        ->and(exN(CajaMovimiento::where('tipo', 'cobro_orden')->sole()->importe))->toBe('30000.00')
        ->and(CajaMovimiento::where('tipo', 'cobro_orden')->sole()->observaciones)->toBe('Recibido $ 32.000,00 en efectivo · vuelto $ 2.000,00')
        ->and(CajaMovimiento::where('tipo', 'cobro_cuenta')->count())->toBe(0);
});
