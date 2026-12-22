<?php

/**
 * D1: toda devolución de dinero registra de qué cuenta sale (orden y venta). Sin cuenta elegida, la por defecto del
 * medio; una cuenta de otro medio se rechaza.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Venta;
use App\Support\Tesoreria\Cuentas;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->cajaLocal = Cuentas::crearCuenta(['nombre' => 'Caja del local', 'tipo' => 'efectivo'], $this->admin);
    $this->cajaFuerte = Cuentas::crearCuenta(['nombre' => 'Caja fuerte', 'tipo' => 'efectivo'], $this->admin);
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
});

function d1Como(): mixed
{
    auth()->forgetGuards();

    return test()->actingAs(test()->admin->fresh());
}

test('la devolución de dinero de una orden sale de la cuenta elegida', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    // Paga de más y deja la diferencia a su favor: hay $ 4.000 para devolver.
    d1Como()->post(route('panel.ordenes.pagos', $o), ['importe' => '34000', 'medio' => 'efectivo', 'excedente' => 'a_cuenta'])->assertSessionHasNoErrors();

    d1Como()->post(route('panel.ordenes.devolucion', $o), ['importe' => '4000', 'medio' => 'efectivo', 'cuenta_financiera_id' => $this->cajaFuerte->id])
        ->assertSessionHasNoErrors();

    $mov = CajaMovimiento::where('tipo', 'devolucion_orden')->sole();
    expect($mov->getAttributes()['cuenta_financiera_id'])->toBe($this->cajaFuerte->id)
        ->and($mov->getRawOriginal('importe'))->toEqual('4000.00');
});

test('una devolución de orden no acepta una cuenta de otro medio y no registra nada', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    // Paga de más y deja la diferencia a su favor: hay $ 4.000 para devolver.
    d1Como()->post(route('panel.ordenes.pagos', $o), ['importe' => '34000', 'medio' => 'efectivo', 'excedente' => 'a_cuenta'])->assertSessionHasNoErrors();

    d1Como()->post(route('panel.ordenes.devolucion', $o), ['importe' => '4000', 'medio' => 'efectivo', 'cuenta_financiera_id' => $this->banco->id])
        ->assertSessionHasErrors('cuenta_financiera_id');

    expect(CajaMovimiento::where('tipo', 'devolucion_orden')->count())->toBe(0)
        ->and($o->fresh()->cliente->movimientos()->where('tipo', 'devolucion')->count())->toBe(0);
});

test('el reintegro de una devolución de venta sale de la cuenta elegida', function () {
    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 10000, 'stock' => 5, 'activo' => true, 'calidad' => 'OLED']);
    d1Como()->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $articulo->id, 'cantidad' => 1]], 'descuento' => '0',
        'pagos' => [['medio' => 'efectivo', 'importe' => '10000.00']],
    ])->assertSessionHasNoErrors();
    $venta = Venta::latest('id')->firstOrFail();

    d1Como()->post(route('panel.ventas.devoluciones', $venta), [
        'motivo' => 'Falla', 'modalidad' => 'reintegro', 'medio' => 'efectivo', 'cuenta_financiera_id' => $this->cajaFuerte->id,
        'items' => [['detalle_id' => $venta->detalles()->first()->id, 'cantidad' => 1, 'destino' => 'stock']],
    ])->assertSessionHasNoErrors();

    $mov = CajaMovimiento::where('tipo', 'reintegro_venta')->sole();
    expect($mov->getAttributes()['cuenta_financiera_id'])->toBe($this->cajaFuerte->id)
        ->and($mov->getRawOriginal('importe'))->toEqual('10000.00');
});
