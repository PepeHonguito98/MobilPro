<?php

/**
 * Cuentas del sistema por medio («Cuenta desconocida» y «Efectivo desconocido»): el botón de Cuentas pasa el saldo sin
 * asignar, se transfiere y se retira desde ellas como desde cualquier cuenta, y las reversiones de lo viejo siguen sin
 * cuenta.
 */

use App\Models\CajaMovimiento;
use App\Models\CuentaFinanciera;
use App\Models\User;
use App\Support\Avatar\ModoAvatar;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->caja = Cuentas::crearCuenta(['nombre' => 'Caja del local', 'tipo' => 'efectivo'], $this->admin);
});

function csComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Movimiento anterior a las cuentas del sistema (queda sin cuenta). */
function csViejo(string $tipo, string $importe, string $medio): CajaMovimiento
{
    return Caja::registrar(['tipo' => $tipo, 'importe' => $importe, 'medio' => $medio, 'concepto' => 'Movimiento viejo', 'sin_cuenta' => true], test()->admin);
}

test('el botón de Cuentas muestra el saldo sin asignar y lo pasa a las cuentas del sistema, con asientos que cuadran', function () {
    csViejo('ingreso', '5000', 'efectivo');
    csViejo('gasto', '1200', 'efectivo');
    csViejo('ingreso', '800', 'transferencia');

    csComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertInertia(fn ($p) => $p
        ->where('sin_asignar', fn ($f) => collect($f)->pluck('saldo', 'medio')->all() === ['transferencia' => '800.00', 'efectivo' => '3800.00']));

    csComo($this->admin)->post(route('panel.finanzas.cuentas_sistema.traspaso'), [])->assertSessionHasErrors('confirmo');
    csComo($this->admin)->post(route('panel.finanzas.cuentas_sistema.traspaso'), ['confirmo' => true])->assertSessionHasNoErrors();
    Contabilidad::sincronizar($this->admin);

    $efectivo = CuentaFinanciera::query()->findOrFail(CuentaDesconocida::id('efectivo'));
    expect(Cuentas::saldo($efectivo->id))->toBe('3800.00')
        ->and(Cuentas::saldo(CuentaDesconocida::id()))->toBe('800.00')
        ->and((float) DB::table('asiento_lineas')->where('cuenta_id', $efectivo->cuenta_contable_id)->selectRaw('COALESCE(SUM(debe - haber), 0) AS s')->value('s'))->toBe(3800.0)
        ->and(Invariantes::caja()['estado'])->toBe('ok');
    csComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertInertia(fn ($p) => $p->where('sin_asignar', []));
});

test('desde «Efectivo desconocido» se transfiere a una cuenta real y se retira', function () {
    Caja::registrar(['tipo' => 'ingreso', 'importe' => '2000', 'medio' => 'efectivo', 'concepto' => 'Cobro sin cuenta'], $this->admin);
    $efectivo = CuentaDesconocida::id('efectivo');

    csComo($this->admin)->post(route('panel.finanzas.transferencias.store'), ['cuenta_origen_id' => $efectivo, 'cuenta_destino_id' => $this->caja->id, 'importe' => '1500'])
        ->assertSessionHasNoErrors();
    csComo($this->admin)->post(route('panel.finanzas.cuenta_desconocida.retiro'), ['cuenta_financiera_id' => $efectivo, 'importe' => '600', 'observaciones' => 'Retiro de prueba'])
        ->assertSessionHasErrors('importe');
    csComo($this->admin)->post(route('panel.finanzas.cuenta_desconocida.retiro'), ['cuenta_financiera_id' => $efectivo, 'importe' => '500', 'observaciones' => 'Retiro de prueba'])
        ->assertSessionHasNoErrors();
    csComo($this->admin)->post(route('panel.finanzas.cuenta_desconocida.retiro'), ['cuenta_financiera_id' => $this->caja->id, 'importe' => '100', 'observaciones' => 'Retiro de prueba'])
        ->assertSessionHasErrors('cuenta_financiera_id');

    expect(Cuentas::saldo($efectivo))->toBe('0.00')
        ->and(Cuentas::saldo($this->caja->id))->toBe('1500.00');
});

test('la reversión de un movimiento viejo sin cuenta sigue sin cuenta; la de uno nuevo, en la cuenta del sistema', function () {
    $viejo = csViejo('ingreso', '900', 'efectivo');
    $nuevo = Caja::registrar(['tipo' => 'ingreso', 'importe' => '300', 'medio' => 'efectivo', 'concepto' => 'Nuevo'], $this->admin);

    Tesoreria::anularManual($viejo, 'Cargado por error', $this->admin);
    Tesoreria::anularManual($nuevo, 'Cargado por error', $this->admin);

    expect(CajaMovimiento::query()->where('revierte_id', $viejo->id)->value('cuenta_financiera_id'))->toBeNull()
        ->and(CajaMovimiento::query()->where('revierte_id', $nuevo->id)->value('cuenta_financiera_id'))->toBe(CuentaDesconocida::id('efectivo'))
        ->and(CuentaDesconocida::saldoSinAsignar('efectivo'))->toBe('0.00');
});

test('con cuenta por defecto del medio, el movimiento va a esa cuenta y no se crea la del sistema', function () {
    Cuentas::asignarMedio('efectivo', $this->caja->id, $this->admin);
    Caja::registrar(['tipo' => 'ingreso', 'importe' => '1000', 'medio' => 'efectivo', 'concepto' => 'Fondo de caja'], $this->admin);
    Caja::registrar(['tipo' => 'gasto', 'importe' => '250', 'medio' => 'efectivo', 'concepto' => 'Gasto'], $this->admin);

    expect(Cuentas::saldo($this->caja->id))->toBe('750.00')
        ->and(CuentaDesconocida::id('efectivo'))->toBeNull();
});

test('«Efectivo desconocido» no se renombra ni se desactiva', function () {
    $c = CuentaDesconocida::crear($this->admin, 'efectivo');
    csComo($this->admin)->put(route('panel.finanzas.cuentas.update', $c), ['nombre' => 'Otro nombre', 'activa' => false])->assertSessionHasNoErrors();

    expect($c->fresh()->nombre)->toBe('Efectivo desconocido')
        ->and($c->fresh()->activa)->toBeTrue()
        ->and(CuentaDesconocida::es($c))->toBeTrue();
});

test('el traspaso exige el permiso de administrar cuentas', function () {
    csViejo('ingreso', '100', 'efectivo');

    csComo(e17Usuario('tecnico'))->post(route('panel.finanzas.cuentas_sistema.traspaso'), ['confirmo' => true])->assertForbidden();
    expect(CuentaDesconocida::saldoSinAsignar('efectivo'))->toBe('100.00');
});
