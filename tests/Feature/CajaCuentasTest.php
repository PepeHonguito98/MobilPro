<?php

/**
 * Finanzas › Caja: saldo actual por cuenta (tarjetas que suman el total por medio), la cuenta de cada movimiento con su
 * color y el filtro por cuenta.
 */

use App\Models\User;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->socio = e17Usuario('socio', ['name' => 'Socia']);
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco Prueba', 'tipo' => 'banco'], $this->socio);
    Tesoreria::ingreso(['importe' => '1500', 'medio' => $this->banco->medio, 'cuenta_financiera_id' => $this->banco->id, 'concepto' => 'Al banco'], $this->socio);
    Tesoreria::ingreso(['importe' => '700', 'medio' => 'efectivo', 'concepto' => 'En efectivo'], $this->socio);
});

function ccuComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

test('las tarjetas muestran el saldo de cada cuenta y suman el total por medio', function () {
    ccuComo($this->socio)->get(route('panel.finanzas.caja'))->assertOk()->assertInertia(function (Assert $p) {
        $props = $p->toArray()['props'];
        $cuentas = collect($props['cuentas']);
        expect($cuentas->firstWhere('nombre', 'Banco Prueba')['saldo'])->toBe('1500.00')
            ->and($cuentas->firstWhere('id', CuentaDesconocida::id('efectivo'))['saldo'])->toBe('700.00')
            ->and($cuentas->sum(fn ($c) => (float) $c['saldo']))->toBe(collect($props['saldos'])->sum(fn ($s) => (float) $s['saldo']));
    });
});

test('cada movimiento trae su cuenta con color y el filtro por cuenta muestra solo los suyos', function () {
    ccuComo($this->socio)->get(route('panel.finanzas.caja', ['cuenta' => $this->banco->id]))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('filtros.cuenta', (string) $this->banco->id)
        ->has('movimientos.data', 1)
        ->where('movimientos.data.0.cuenta', 'Banco Prueba')
        ->where('movimientos.data.0.cuenta_id', $this->banco->id)
        ->where('movimientos.data.0.cuenta_color', fn ($c) => is_string($c) && str_starts_with($c, '#'))
        ->where('totales.entradas', '1500.00'));

    ccuComo($this->socio)->get(route('panel.finanzas.caja', ['cuenta' => 'sin']))->assertInertia(fn (Assert $p) => $p->has('movimientos.data', 0));
    ccuComo($this->socio)->get(route('panel.finanzas.caja', ['cuenta' => 'x1']))->assertInertia(fn (Assert $p) => $p->where('filtros.cuenta', '')->has('movimientos.data', 2));
});
