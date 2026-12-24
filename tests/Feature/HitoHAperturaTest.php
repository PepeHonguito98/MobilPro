<?php

/**
 * Plan maestro económico — hito H: fecha de inicio y asiento de apertura con saldos cargados a mano.
 */

use App\Models\CuentaContable;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Apertura;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    Contabilidad::olvidarCuentas();
    Contabilidad::olvidarInicio();
    $this->hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco Apertura', 'tipo' => 'banco'], $this->admin);
    $this->capital = CuentaContable::where('codigo', '3.1.01')->firstOrFail();
});

// La fecha de inicio queda en memoria (Contabilidad::fechaInicio): sin borrarla, la prueba que sigue en el mismo proceso la vería.
afterEach(function () {
    Contabilidad::olvidarCuentas();
    Contabilidad::olvidarInicio();
});

test('sin fecha de inicio no hay apertura', function () {
    expect(fn () => Apertura::registrar([['cuenta_financiera_id' => $this->banco->id, 'importe' => '1000']], [['cuenta_id' => $this->capital->id, 'haber' => '1000']], null, $this->admin))
        ->toThrow(ValidationException::class);
});

test('la apertura cuadra, deja el dinero en el libro de caja y no se repite ni se revierte', function () {
    Contabilidad::fijarInicio($this->hoy, $this->admin);
    $dinero = [['cuenta_financiera_id' => $this->banco->id, 'importe' => '2500.50']];

    expect(fn () => Apertura::registrar($dinero, [['cuenta_id' => $this->capital->id, 'haber' => '1000']], null, $this->admin))->toThrow(ValidationException::class);
    expect(fn () => Apertura::registrar([], [['cuenta_id' => $this->banco->cuenta_contable_id, 'debe' => '10'], ['cuenta_id' => $this->capital->id, 'haber' => '10']], null, $this->admin))
        ->toThrow(ValidationException::class);

    $a = Apertura::registrar($dinero, [['cuenta_id' => $this->capital->id, 'haber' => '2500.50']], 'Saldos verificados', $this->admin);
    expect($a->tipo)->toBe('apertura')->and((float) $a->getRawOriginal('total'))->toBe(2500.5)
        ->and(Cuentas::saldo($this->banco->id))->toBe('2500.50')
        ->and((float) DB::table('asiento_lineas')->where('cuenta_id', $this->banco->cuenta_contable_id)->sum('debe'))->toBe(2500.5);
    expect(fn () => Apertura::registrar($dinero, [['cuenta_id' => $this->capital->id, 'haber' => '2500.50']], null, $this->admin))->toThrow(ValidationException::class);

    // La sincronización no duplica el saldo y el control de caja sigue cuadrando.
    Contabilidad::sincronizar($this->admin);
    expect(DB::table('asiento_lineas')->where('cuenta_id', $this->banco->cuenta_contable_id)->sum('debe') + 0)->toBe(2500.5)
        ->and(Invariantes::caja()['estado'])->toBe('ok');
});

test('la pantalla exige la capacidad de administrar la contabilidad', function () {
    $this->actingAs(e17Usuario('vendedor'))->get(route('panel.finanzas.apertura'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('panel.finanzas.apertura'))->assertOk();
    $this->actingAs($this->admin)->post(route('panel.finanzas.apertura.inicio'), ['fecha' => $this->hoy])->assertSessionHasErrors('confirmo');
    $this->actingAs($this->admin)->post(route('panel.finanzas.apertura.inicio'), ['fecha' => $this->hoy, 'confirmo' => true])->assertSessionHasNoErrors();
    expect(Contabilidad::fechaInicio())->toBe($this->hoy);
});
