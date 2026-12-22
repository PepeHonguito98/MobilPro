<?php

/**
 * O2: al entregar una orden cancelada o sin reparación se pregunta cuánto se cobra (si tenía precio aprobado) y qué
 * se hace con lo que queda a favor: billetera o devolución en el momento, con medio y cuenta.
 */

use App\Models\CajaMovimiento;
use App\Models\ClienteMovimiento;
use App\Models\OrdenEntrega;
use App\Models\OrdenReparacion;
use App\Support\Clientes\Billetera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Tesoreria\Cuentas;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->asistente = e17Usuario('asistente');
    $this->cajaFuerte = Cuentas::crearCuenta(['nombre' => 'Caja fuerte', 'tipo' => 'efectivo'], $this->admin);
});

function o2Como($u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Orden con precio aprobado de $30.000, seña de $10.000 y cancelada. */
function o2Cancelada(): OrdenReparacion
{
    $o = e17Orden(test()->admin);
    e17CotizarYAprobar($o, test()->admin, '30000');
    o2Como(test()->admin)->post(route('panel.ordenes.pagos', $o), ['importe' => '10000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    FlujoOrden::cambiar($o->fresh(), 'cancelado', 'El cliente no quiso seguir', test()->admin);

    return $o->fresh();
}

function o2Entregar(OrdenReparacion $o, array $datos, $u = null)
{
    return o2Como($u ?? test()->admin)->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'conformidad' => true] + $datos);
}

test('con precio aprobado hay que decir cuánto se cobra; sin decirlo no se entrega', function () {
    $o = o2Cancelada();

    o2Entregar($o, ['favor' => 'billetera'])->assertSessionHasErrors('cobrar_cierre');
    o2Entregar($o, ['cobrar_cierre' => '35000', 'favor' => 'billetera'])->assertSessionHasErrors('cobrar_cierre');

    expect($o->fresh()->estado)->toBe('cancelado')->and(OrdenEntrega::count())->toBe(0);
});

test('anular el cargo deja la seña a favor en la billetera y la entrega no reconoce ingreso', function () {
    $o = o2Cancelada();

    o2Entregar($o, ['cobrar_cierre' => '0', 'favor' => 'billetera'])->assertSessionHasNoErrors();

    $t = CuentaCorriente::totalesDeOrigen($o);
    expect($o->fresh()->estado)->toBe('entregado')
        ->and($t['cargado'])->toBe('0.00')->and($t['a_favor'])->toBe('10000.00')
        ->and(Billetera::de($o->cliente_id)['billetera'])->toBe('10000.00')
        ->and(OrdenEntrega::sole()->getRawOriginal('importe_final'))->toEqual('0.00')
        // El cargo original no se borra: queda con su reversión.
        ->and(ClienteMovimiento::where('tipo', 'cargo')->where('origen_id', $o->id)->count())->toBe(1)
        ->and(ClienteMovimiento::where('tipo', 'reversion')->where('origen_id', $o->id)->count())->toBe(1);
});

test('cobrar la revisión deja ese cargo y devuelve el resto de la seña desde la cuenta elegida', function () {
    $o = o2Cancelada();

    o2Entregar($o, ['cobrar_cierre' => '3000', 'favor' => 'devolver', 'favor_medio' => 'efectivo', 'favor_cuenta_id' => $this->cajaFuerte->id])
        ->assertSessionHasNoErrors();

    $t = CuentaCorriente::totalesDeOrigen($o);
    $devolucion = CajaMovimiento::where('tipo', 'devolucion_orden')->sole();
    expect($t['cargado'])->toBe('3000.00')->and($t['a_favor'])->toBe('0.00')
        ->and($devolucion->getRawOriginal('importe'))->toEqual('7000.00')
        ->and($devolucion->getAttributes()['cuenta_financiera_id'])->toBe($this->cajaFuerte->id)
        ->and(OrdenEntrega::sole()->getRawOriginal('importe_final'))->toEqual('3000.00')
        ->and(Billetera::de($o->cliente_id)['billetera'])->toBe('0.00');
});

test('con plata a favor hay que elegir qué se hace; quien no puede devolver la deja en la billetera', function () {
    $o = o2Cancelada();
    o2Entregar($o, ['cobrar_cierre' => '0'])->assertSessionHasErrors('favor');

    // El asistente entrega pero no decide cobros ni devuelve dinero.
    o2Entregar($o, ['favor' => 'billetera'], $this->asistente)->assertSessionHasErrors('cobrar_cierre');
    expect(OrdenEntrega::count())->toBe(0)->and(CajaMovimiento::where('tipo', 'devolucion_orden')->count())->toBe(0);
});

test('sin precio aprobado, la seña de una orden cancelada se elige al entregar y el asistente puede dejarla en la billetera', function () {
    // Precio informado al recibir (sin presupuesto aprobado): la seña no tiene cargo contra el cual descontarse.
    $o = e17Orden($this->admin, ['precio_modalidad' => 'rango', 'precio_desde' => '20000', 'precio_hasta' => '40000']);
    o2Como($this->admin)->post(route('panel.ordenes.pagos', $o), ['importe' => '10000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    FlujoOrden::cambiar($o->fresh(), 'cancelado', 'Sin repuesto', $this->admin);
    expect(CuentaCorriente::totalesDeOrigen($o)['cargado'])->toBe('0.00');

    o2Entregar($o, [], $this->asistente)->assertSessionHasErrors('favor');
    o2Entregar($o, ['favor' => 'devolver', 'favor_medio' => 'efectivo'], $this->asistente)->assertSessionHasErrors('favor');
    o2Entregar($o, ['favor' => 'billetera'], $this->asistente)->assertSessionHasNoErrors();

    expect($o->fresh()->estado)->toBe('entregado')->and(Billetera::de($o->cliente_id)['billetera'])->toBe('10000.00');
});
