<?php

/**
 * Transferencias al cobrar: «Ya llegó» o «Llega más tarde» es obligatorio en ventas y en pagos/entregas de órdenes.
 * «Llega más tarde» cobra igual y queda a confirmar; «No llegó» revierte el pago y deja el saldo pendiente.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\MedioPago;
use App\Models\TransferenciaConfirmacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Transferencias;
use App\Support\Panel\PanelInicio;
use App\Support\Tesoreria\Cuentas;

beforeEach(function () {
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco Prueba', 'tipo' => 'banco'], $this->admin);
    $this->billetera = Cuentas::crearCuenta(['nombre' => 'Billetera Prueba', 'tipo' => 'billetera'], $this->admin);
    Cuentas::asignarMedio('transferencia', $this->banco->id, $this->admin);
    $this->articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 10000, 'stock' => 5, 'activo' => true, 'calidad' => 'INCELL']);
    $this->cliente = Cliente::create(['nombre' => 'Mario', 'apellido' => 'Díaz']);
});

function tlComo(?User $u = null): mixed
{
    auth()->forgetGuards();

    return test()->actingAs(($u ?? test()->admin)->fresh());
}

function tlVender(array $pagos, ?int $clienteId = null)
{
    return tlComo()->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => test()->articulo->id, 'cantidad' => 1, 'precio' => null]],
        'pagos' => $pagos, 'descuento' => '0', 'cliente_id' => $clienteId,
    ]);
}

test('vender con transferencia sin indicar si llegó no registra nada; el efectivo no lo pide', function () {
    tlVender([['medio' => 'efectivo', 'importe' => '4000'], ['medio' => 'transferencia', 'importe' => '6000']])
        ->assertSessionHasErrors('pagos.1.llegada');

    expect(Venta::query()->count())->toBe(0)->and(CajaMovimiento::query()->count())->toBe(0);

    tlVender([['medio' => 'efectivo', 'importe' => '10000']])->assertSessionHasNoErrors();
    expect(TransferenciaConfirmacion::query()->count())->toBe(0);
});

test('«Ya llegó» queda registrado; «Llega más tarde» cobra igual y queda pendiente', function () {
    tlVender([['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'llego']])->assertSessionHasNoErrors();
    tlVender([['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'despues', 'cuenta_financiera_id' => $this->billetera->id]], $this->cliente->id)
        ->assertSessionHasNoErrors();

    expect(TransferenciaConfirmacion::query()->orderBy('id')->pluck('estado')->all())->toBe(['llego', 'pendiente'])
        ->and(Venta::query()->latest('id')->first()->estado)->toBe('pagada')
        ->and(Cuentas::saldo($this->billetera->id))->toBe('10000.00')
        ->and(Transferencias::lista(null, true))->toHaveCount(1)
        ->and(Transferencias::lista(null, true)[0])->toMatchArray(['importe' => '10000.00', 'cuenta' => 'Billetera Prueba', 'cliente' => 'Mario Díaz']);
});

test('pago y entrega de una orden exigen la elección; «Llega más tarde» queda pendiente', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');

    tlComo()->post(route('panel.ordenes.pagos', $o), ['pagos' => [['medio' => 'transferencia', 'importe' => '10000']]])
        ->assertSessionHasErrors('pagos.0.llegada');
    tlComo()->post(route('panel.ordenes.pagos', $o), ['pagos' => [['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'llego']]])
        ->assertSessionHasNoErrors();

    $o->forceFill(['estado' => 'listo_para_retirar'])->save();
    tlComo()->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'conformidad' => true, 'pagos' => [['medio' => 'transferencia', 'importe' => '20000']]])
        ->assertSessionHasErrors('pagos.0.llegada');
    expect($o->fresh()->estado)->toBe('listo_para_retirar');
    tlComo()->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'conformidad' => true, 'pagos' => [['medio' => 'transferencia', 'importe' => '20000', 'llegada' => 'despues']]])
        ->assertSessionHasNoErrors();

    expect($o->fresh()->estado)->toBe('entregado')
        ->and(TransferenciaConfirmacion::query()->orderBy('id')->pluck('estado')->all())->toBe(['llego', 'pendiente'])
        ->and(Transferencias::lista(null, true)[0]['origen'])->toMatchArray(['tipo' => 'orden', 'id' => $o->id]);
});

test('confirmar la llegada no mueve dinero', function () {
    tlVender([['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'despues']])->assertSessionHasNoErrors();
    $t = TransferenciaConfirmacion::query()->sole();
    $movimientos = CajaMovimiento::query()->count();

    tlComo()->post(route('panel.transferencias.confirmar', $t))->assertRedirect()->assertSessionHasNoErrors();
    tlComo()->post(route('panel.transferencias.confirmar', $t))->assertSessionHasErrors('transferencia');

    expect($t->fresh()->estado)->toBe('confirmada')->and($t->fresh()->confirmada_por)->toBe($this->admin->id)
        ->and(CajaMovimiento::query()->count())->toBe($movimientos)
        ->and(Transferencias::lista(null, true))->toBe([]);
});

test('«No llegó» revierte el pago de la venta y deja la deuda; sin motivo no', function () {
    tlVender([['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'despues']], $this->cliente->id)->assertSessionHasNoErrors();
    $t = TransferenciaConfirmacion::query()->sole();
    $venta = Venta::query()->sole();

    tlComo()->post(route('panel.transferencias.no_llego', $t), ['motivo' => ''])->assertSessionHasErrors('motivo');
    tlComo()->post(route('panel.transferencias.no_llego', $t), ['motivo' => 'El cliente no la hizo'])->assertRedirect()->assertSessionHasNoErrors();

    expect($t->fresh()->estado)->toBe('no_llego')
        ->and($venta->fresh()->estado)->toBe('pendiente')
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('-10000.00')
        ->and(Cuentas::saldo($this->banco->id))->toBe('0.00')
        ->and(CajaMovimiento::query()->where('tipo', 'reversion')->count())->toBe(1);
});

test('«No llegó» en una orden revierte también el recargo del medio', function () {
    MedioPago::query()->where('clave', 'transferencia')->update(['recargo_porcentaje' => 10]);
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    tlComo()->post(route('panel.ordenes.pagos', $o), ['pagos' => [['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'despues']]])
        ->assertSessionHasNoErrors();
    $saldoAntes = CuentaCorriente::totalesDeOrigen($o)['pendiente'];

    tlComo()->post(route('panel.transferencias.no_llego', TransferenciaConfirmacion::query()->sole()), ['motivo' => 'Rebotó la transferencia'])
        ->assertSessionHasNoErrors();

    expect(Cuentas::saldo($this->banco->id))->toBe('0.00')
        ->and(ClienteMovimiento::query()->where('tipo', 'reversion')->count())->toBe(2)
        ->and(CuentaCorriente::totalesDeOrigen($o->fresh())['pendiente'])->toBe('30000.00')
        ->and($saldoAntes)->toBe('20000.00');
});

test('una venta sin cliente no puede quedar con deuda: «No llegó» pide anularla', function () {
    tlVender([['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'despues']])->assertSessionHasNoErrors();

    tlComo()->post(route('panel.transferencias.no_llego', TransferenciaConfirmacion::query()->sole()), ['motivo' => 'No llegó nunca'])
        ->assertSessionHasErrors('motivo');

    expect(TransferenciaConfirmacion::query()->sole()->estado)->toBe('pendiente')
        ->and(CajaMovimiento::query()->where('tipo', 'reversion')->count())->toBe(0);
});

test('anular la venta saca la transferencia de las pendientes', function () {
    tlVender([['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'despues']], $this->cliente->id)->assertSessionHasNoErrors();

    tlComo()->post(route('panel.ventas.anular', Venta::query()->sole()), ['motivo' => 'Error de carga', 'vuelve_al_stock' => true])->assertSessionHasNoErrors();

    expect(Transferencias::lista(null, true))->toBe([])
        ->and(Transferencias::cantidadPendientes())->toBe(0);
    tlComo()->post(route('panel.transferencias.confirmar', TransferenciaConfirmacion::query()->sole()))->assertSessionHasErrors('transferencia');
});

test('pasar el cobro a otra cuenta (MODO AVATAR) conserva la pendiente', function () {
    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    tlVender([['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'despues']], $this->cliente->id)->assertSessionHasNoErrors();
    $cobro = CajaMovimiento::query()->where('tipo', 'cobro_venta')->sole();

    tlComo()->post(route('panel.avatar.caja.mover', $cobro), ['motivo' => 'Entró en la billetera', 'cuenta_financiera_id' => $this->billetera->id])
        ->assertSessionHasNoErrors();

    expect(Transferencias::lista(null, true))->toHaveCount(1)
        ->and(Transferencias::lista(null, true)[0]['cuenta'])->toBe('Billetera Prueba');
});

test('confirmar exige cobrar ese tipo de operación; «No llegó» exige revertir cuenta corriente', function () {
    tlVender([['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'despues']], $this->cliente->id)->assertSessionHasNoErrors();
    $t = TransferenciaConfirmacion::query()->sole();
    $tecnico = e17Usuario('tecnico');
    $vendedor = e17Usuario('vendedor');

    tlComo($tecnico)->post(route('panel.transferencias.confirmar', $t))->assertForbidden();
    tlComo($vendedor)->post(route('panel.transferencias.no_llego', $t), ['motivo' => 'No la veo en la cuenta'])->assertForbidden();
    tlComo($vendedor)->post(route('panel.transferencias.confirmar', $t))->assertRedirect()->assertSessionHasNoErrors();

    expect($t->fresh()->estado)->toBe('confirmada');
});

test('Caja del día lista las pendientes y el Inicio avisa a quien cobra', function () {
    tlVender([['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'despues']])->assertSessionHasNoErrors();
    $vendedor = e17Usuario('vendedor');

    tlComo($vendedor)->get(route('panel.caja_dia.index'))->assertOk()
        ->assertInertia(fn ($p) => $p->has('transferencias_pendientes', 1));
    expect(collect(PanelInicio::para($vendedor->fresh())['bloques']['alertas'] ?? [])->pluck('texto')->implode('|'))->toContain('1 transferencia sin confirmar')
        ->and(collect(PanelInicio::para(e17Usuario('tecnico'))['bloques']['alertas'] ?? [])->pluck('texto')->implode('|'))->not->toContain('transferencia');
});

test('cobrar el saldo de una venta con transferencia exige la elección y registra cuenta y pendiente', function () {
    tlVender([], $this->cliente->id)->assertSessionHasNoErrors();
    $venta = Venta::query()->sole();
    expect($venta->estado)->toBe('pendiente');

    tlComo()->post(route('panel.ventas.pagos', $venta), ['importe' => '10000', 'medio' => 'transferencia'])->assertSessionHasErrors('llegada');
    expect(CajaMovimiento::query()->count())->toBe(0);

    tlComo()->post(route('panel.ventas.pagos', $venta), ['importe' => '10000', 'medio' => 'transferencia', 'llegada' => 'despues', 'cuenta_financiera_id' => $this->billetera->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($venta->fresh()->estado)->toBe('pagada')
        ->and(Cuentas::saldo($this->billetera->id))->toBe('10000.00')
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('0.00')
        ->and(TransferenciaConfirmacion::query()->sole()->estado)->toBe('pendiente');
});

test('la ficha de la venta ofrece las cuentas y pide la elección para cobrar el saldo', function () {
    tlVender([], $this->cliente->id)->assertSessionHasNoErrors();

    tlComo()->get(route('panel.ventas.show', Venta::query()->sole()))->assertOk()
        ->assertInertia(fn ($p) => $p->where('pide_llegada', true)->has('cuentas_cobro', 2));
});
