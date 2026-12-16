<?php

/**
 * Divisas en el dinero (etapa A): cuentas en una divisa, compra y venta de divisa entre cuentas, gastos en divisa y
 * movimientos manuales. Lo que sale de una cuenta en divisa se da de baja al promedio en pesos con que entró; la
 * diferencia con la cotización del movimiento va a «Diferencia de cambio». Los saldos en divisa no se convierten a pesos.
 */

use App\Models\CajaMovimiento;
use App\Models\CuentaFinanciera;
use App\Models\Divisa;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\User;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->socio = e17Usuario('admin_programador', ['name' => 'Programador']);
    Divisas::crear(['codigo' => 'USDT', 'nombre' => 'Dólar Binance', 'valor' => '1750'], $this->socio);
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco Pesos', 'tipo' => 'banco'], $this->socio);
    $this->binance = Cuentas::crearCuenta(['nombre' => 'Binance', 'tipo' => 'billetera', 'moneda' => 'USDT'], $this->socio);
    Tesoreria::ingreso(['importe' => '500000', 'medio' => $this->banco->medio, 'cuenta_financiera_id' => $this->banco->id, 'concepto' => 'Fondo'], $this->socio);
    $this->categoria = GastoCategoria::query()->where('activo', true)->firstOrFail();
});

function ddiComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Compra divisa: pesos que salen del banco y cantidad que entra a Binance. */
function ddiComprar(string $pesos, string $cantidad): void
{
    ddiComo(test()->socio)->post(route('panel.finanzas.transferencias.store'), ['cuenta_origen_id' => test()->banco->id,
        'cuenta_destino_id' => test()->binance->id, 'importe' => $pesos, 'cantidad_destino' => $cantidad])->assertSessionHasNoErrors();
}

function ddiGasto(string $cantidad, string $cotizacion): Gasto
{
    ddiComo(test()->socio)->post(route('panel.finanzas.gastos.store'), ['categoria_id' => test()->categoria->id, 'descripcion' => 'Hosting anual',
        'medio' => 'efectivo', 'cuenta_financiera_id' => test()->binance->id, 'importe_moneda' => $cantidad, 'cotizacion' => $cotizacion])->assertSessionHasNoErrors();

    return Gasto::query()->latest('id')->firstOrFail();
}

/** Saldo neto de una cuenta contable de sistema (debe − haber). */
function ddiSaldoContable(string $clave): string
{
    return number_format((float) DB::table('asiento_lineas as l')->join('cuentas_contables as c', 'c.id', '=', 'l.cuenta_id')->where('c.clave', $clave)
        ->selectRaw('COALESCE(SUM(l.debe - l.haber), 0) AS s')->value('s'), 2, '.', '');
}

function ddiConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'caja', 'reversiones'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

test('una cuenta en divisa no es la cuenta por defecto de un medio y su moneda no cambia con movimientos', function () {
    expect($this->binance->moneda)->toBe('USDT')
        ->and(fn () => Cuentas::asignarMedio($this->binance->medio, $this->binance->id, $this->socio))->toThrow(ValidationException::class);

    // Sin movimientos se puede pasar a pesos y volver a la divisa; con movimientos, no.
    Cuentas::actualizarCuenta($this->binance, ['nombre' => 'Binance', 'moneda' => 'ARS'], $this->socio);
    Cuentas::actualizarCuenta($this->binance->fresh(), ['nombre' => 'Binance', 'moneda' => 'USDT'], $this->socio);
    ddiComprar('175000', '100');
    expect(fn () => Cuentas::actualizarCuenta($this->binance->fresh(), ['nombre' => 'Binance', 'moneda' => 'ARS'], $this->socio))
        ->toThrow(ValidationException::class);

    // Una divisa que no existe no se elige.
    ddiComo($this->socio)->post(route('panel.finanzas.cuentas.store'), ['nombre' => 'Euros', 'tipo' => 'banco', 'moneda' => 'EUR'])->assertSessionHasErrors('moneda');
});

test('comprar divisa, gastarla a otra cotización y venderla deja la diferencia de cambio y la cuenta en cero', function () {
    ddiComprar('175000', '100');
    expect(Cuentas::saldo($this->binance->id))->toBe('100.00')
        ->and(Caja::saldoDivisa($this->binance->id))->toBe(['100.00', '175000.00'])
        ->and(Cuentas::saldo($this->banco->id))->toBe('325000.00');

    // Gasto de 40 USDT a $ 1.800: vale $ 72.000 y salen del libro $ 70.000 (promedio 1.750): la divisa se valorizó, ganancia de $ 2.000.
    $gasto = ddiGasto('40', '1800');
    expect($gasto)->importe->toEqual('72000.00')->moneda->toBe('USDT')->importe_moneda->toEqual('40.00')->cotizacion->toEqual('1800.00')
        ->and(CajaMovimiento::query()->findOrFail($gasto->caja_movimiento_id))
        ->importe->toEqual('72000.00')->importe_libro->toEqual('70000.00')->cuenta_financiera_id->toBe($this->binance->id)
        ->and(Cuentas::saldo($this->binance->id))->toBe('60.00');
    ddiConsistente();
    expect(ddiSaldoContable('diferencia_cambio'))->toBe('-2000.00'); // saldo acreedor = ganancia

    // Vender los 60 USDT por $ 108.000: salen del libro $ 105.000, ganancia de $ 3.000. La cuenta queda en cero.
    ddiComo($this->socio)->post(route('panel.finanzas.transferencias.store'), ['cuenta_origen_id' => $this->binance->id,
        'cuenta_destino_id' => $this->banco->id, 'importe' => '108000', 'cantidad_origen' => '60'])->assertSessionHasNoErrors();
    expect(Caja::saldoDivisa($this->binance->id))->toBe(['0.00', '0.00'])
        ->and(Cuentas::saldo($this->banco->id))->toBe('433000.00');
    ddiConsistente();
    expect(ddiSaldoContable('diferencia_cambio'))->toBe('-5000.00');
});

test('no se saca más divisa de la que hay y una cuenta en pesos no recibe importes en divisa', function () {
    ddiComprar('17500', '10');

    ddiComo($this->socio)->post(route('panel.finanzas.gastos.store'), ['categoria_id' => $this->categoria->id, 'descripcion' => 'Demasiado',
        'medio' => 'efectivo', 'cuenta_financiera_id' => $this->binance->id, 'importe_moneda' => '11', 'cotizacion' => '1750'])->assertSessionHasErrors('importe_moneda');
    ddiComo($this->socio)->post(route('panel.finanzas.transferencias.store'), ['cuenta_origen_id' => $this->binance->id,
        'cuenta_destino_id' => $this->banco->id, 'importe' => '20000', 'cantidad_origen' => '11'])->assertSessionHasErrors('importe_moneda');
    ddiComo($this->socio)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'medio' => $this->banco->medio, 'cuenta_financiera_id' => $this->banco->id,
        'importe_moneda' => '5', 'cotizacion' => '1750', 'concepto' => 'Mal'])->assertSessionHasErrors('importe_moneda');
    // En la cuenta en divisa hace falta la cantidad.
    ddiComo($this->socio)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'medio' => $this->binance->medio, 'cuenta_financiera_id' => $this->binance->id,
        'importe' => '5000', 'concepto' => 'Sin cantidad'])->assertSessionHasErrors('importe_moneda');

    expect(Cuentas::saldo($this->binance->id))->toBe('10.00')->and(Gasto::query()->count())->toBe(0);
});

test('un ingreso y un ajuste en divisa usan la cantidad y la cotización', function () {
    ddiComo($this->socio)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'medio' => $this->binance->medio, 'cuenta_financiera_id' => $this->binance->id,
        'importe_moneda' => '20', 'cotizacion' => '1700', 'concepto' => 'Cobro en USDT'])->assertSessionHasNoErrors();
    expect(CajaMovimiento::query()->latest('id')->firstOrFail())->importe->toEqual('34000.00')->importe_libro->toEqual('34000.00')->moneda->toBe('USDT');

    ddiComo($this->socio)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ajuste', 'sentido' => -1, 'medio' => $this->binance->medio,
        'cuenta_financiera_id' => $this->binance->id, 'importe_moneda' => '5', 'cotizacion' => '1700', 'concepto' => 'Faltante',
        'observaciones' => 'Comisión no registrada'])->assertSessionHasNoErrors();
    expect(Cuentas::saldo($this->binance->id))->toBe('15.00');
    ddiConsistente();
});

test('anular el gasto y la compra revierte las cantidades y la diferencia de cambio', function () {
    ddiComprar('175000', '100');
    $gasto = ddiGasto('40', '1800');
    Tesoreria::anularGasto($gasto, 'Cargado dos veces', $this->socio);
    expect(Caja::saldoDivisa($this->binance->id))->toBe(['100.00', '175000.00']);
    ddiConsistente();
    expect(ddiSaldoContable('diferencia_cambio'))->toBe('0.00');

    $compra = CajaMovimiento::query()->where('tipo', 'transferencia')->where('cuenta_financiera_id', $this->binance->id)->firstOrFail();
    Tesoreria::anularManual($compra, 'Compra cargada por error', $this->socio);
    expect(Caja::saldoDivisa($this->binance->id))->toBe(['0.00', '0.00'])
        ->and(Cuentas::saldo($this->banco->id))->toBe('500000.00');
    ddiConsistente();
});

test('anular una entrada que vacía la cuenta saca todo su libro y la diferencia va a diferencia de cambio', function () {
    ddiComprar('175000', '100');
    ddiComprar('180000', '100');
    ddiGasto('100', '1775'); // promedio 1.775: sale del libro $ 177.500, sin diferencia
    $segunda = CajaMovimiento::query()->where('tipo', 'transferencia')->where('cuenta_financiera_id', $this->binance->id)->orderByDesc('id')->firstOrFail();

    Tesoreria::anularManual($segunda, 'Compra cargada por error', $this->socio);
    expect(Caja::saldoDivisa($this->binance->id))->toBe(['0.00', '0.00']);
    ddiConsistente();
    // Al banco vuelven $ 180.000 y de Binance salen los 100 USDT que quedaban, con $ 177.500 en el libro: ganancia de $ 2.500.
    expect(ddiSaldoContable('diferencia_cambio'))->toBe('-2500.00');
});

test('Finanzas › Caja muestra la cuenta en su divisa y los totales en pesos no la incluyen', function () {
    ddiComprar('175000', '100');

    ddiComo($this->socio)->get(route('panel.finanzas.caja', ['cuenta' => $this->binance->id]))->assertOk()->assertInertia(function (Assert $p) {
        $props = $p->toArray()['props'];
        $tarjeta = collect($props['cuentas'])->firstWhere('id', $this->binance->id);
        expect($tarjeta['moneda'])->toBe('USDT')->and($tarjeta['saldo'])->toBe('100.00')
            ->and($props['totales'])->toBe(['entradas' => '0.00', 'salidas' => '0.00'])
            ->and($props['totales_divisas'])->toBe([['moneda' => 'USDT', 'entradas' => '100.00', 'salidas' => '0.00']])
            ->and($props['movimientos']['data'][0]['divisa'])->toBe(['moneda' => 'USDT', 'cantidad' => '100.00', 'cotizacion' => '1750.00'])
            // El saldo por medio (en pesos) no suma la divisa: solo lo que queda en el banco.
            ->and(collect($props['saldos'])->sum(fn ($s) => (float) $s['saldo']))->toBe(325000.0);
    });
});

test('las cuentas en divisa no se ofrecen para cobrar ventas ni órdenes', function () {
    expect(collect(Cuentas::paraCobro())->pluck('id'))->not->toContain($this->binance->id)
        ->toContain($this->banco->id)
        ->and(CuentaFinanciera::query()->findOrFail($this->binance->id)->moneda)->toBe('USDT');
});

test('una divisa con cuentas no se elimina ni cambia de código: sus saldos quedarían sin valor', function () {
    ddiComprar('175000', '100');
    $this->socio->forceFill(['preferencias' => ['avatar' => true]])->save();
    $divisa = Divisa::query()->where('codigo', 'USDT')->sole();

    ddiComo($this->socio)->delete(route('panel.avatar.divisas.eliminar', $divisa), ['motivo' => 'Cargada por error', 'confirmacion' => 'USDT'])
        ->assertSessionHasErrors('motivo');
    expect(Divisas::valores())->toBe(['USDT' => '1750.00']);

    DB::table('divisa_cotizaciones')->delete();
    expect(fn () => Divisas::actualizar($divisa->fresh(), ['codigo' => 'USD', 'nombre' => 'Dólar'], $this->socio))->toThrow(ValidationException::class);
});
