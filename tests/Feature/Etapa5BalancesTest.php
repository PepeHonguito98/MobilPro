<?php

/**
 * Plan maestro económico, etapa 5: situación patrimonial, cierre de ejercicio y flujo proyectado.
 */

use App\Models\Asiento;
use App\Models\GastoCategoria;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Balances;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    Contabilidad::olvidarCuentas();
    Contabilidad::olvidarInicio();
    $this->hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
    Tesoreria::ingreso(['importe' => '10000', 'medio' => 'efectivo', 'concepto' => 'Ingreso', 'observaciones' => 'prueba'], $this->admin);
    Tesoreria::gasto(['categoria_id' => GastoCategoria::firstOrFail()->id, 'descripcion' => 'Gasto', 'importe' => '3000', 'medio' => 'efectivo'], null, $this->admin);
    Contabilidad::sincronizar($this->admin);
});

test('la situación patrimonial cuadra con el resultado sin cerrar', function () {
    $s = Balances::situacion($this->hoy);
    expect($s['activo'])->toBe('7000.00')->and($s['resultado_sin_cerrar'])->toBe('7000.00')->and($s['diferencia'])->toBe('0.00');
});

test('el cierre de ejercicio salda resultados, no altera el balance ni el resultado del período y no se repite', function () {
    $antes = Contabilidad::resultado($this->hoy, $this->hoy)['resultado_neto'];
    $a = Balances::cerrarEjercicio($this->hoy, $this->admin);
    expect($a->tipo)->toBe('cierre');

    $s = Balances::situacion($this->hoy);
    expect($s['resultado_sin_cerrar'])->toBe('0.00')->and($s['patrimonio'])->toBe('7000.00')->and($s['activo'])->toBe('7000.00')->and($s['diferencia'])->toBe('0.00');
    expect(Contabilidad::resultado($this->hoy, $this->hoy)['resultado_neto'])->toBe($antes);
    expect(fn () => Balances::cerrarEjercicio($this->hoy, $this->admin))->toThrow(ValidationException::class);
    expect(Asiento::where('tipo', 'cierre')->count())->toBe(1);
    // El cierre no tiene una operación de origen: el control contable no lo informa como error.
    $this->artisan('contabilidad:verificar')->assertSuccessful();
});

test('flujo proyectado con vencimientos y permisos de pantalla', function () {
    $f = Balances::flujoProyectado();
    expect($f['saldo_actual'])->toBe('7000.00')->and($f['horizontes'])->toHaveCount(3);
    $this->actingAs(e17Usuario('tecnico'))->get(route('panel.finanzas.balances'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('panel.finanzas.balances'))->assertOk();
    $this->actingAs($this->admin)->post(route('panel.finanzas.balances.cierre'), ['fecha' => $this->hoy])->assertSessionHasErrors('confirmo');
});
