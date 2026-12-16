<?php

/**
 * Finanzas → Cuentas: tarjeta «Flujo de efectivo». Dinero que entró y salió en el período (sin transferencias ni
 * acreditaciones entre cuentas, como Informes) y variación contra el mismo tramo del período anterior.
 */

use App\Models\User;
use App\Support\Finanzas\Caja;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->travelTo(now('America/Argentina/Buenos_Aires')->setDate(2026, 12, 14)->setTime(12, 0));
});

function cfComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function cfMov(User $u, string $tipo, string $importe, string $fecha, ?int $sentido = null): mixed
{
    return Caja::registrar(['tipo' => $tipo, 'importe' => $importe, 'medio' => 'efectivo', 'concepto' => $tipo, 'fecha' => $fecha] + ($sentido ? ['sentido' => $sentido] : []), $u);
}

test('flujo del mes: ingresos, egresos, neto y variación; las transferencias no cuentan y las reversiones restan', function () {
    cfMov($this->admin, 'cobro_venta', '1000', '2026-12-02 10:00');
    cfMov($this->admin, 'cobro_orden', '500', '2026-12-10 10:00');
    $gasto = cfMov($this->admin, 'gasto', '300', '2026-12-05 10:00');
    cfMov($this->admin, 'gasto', '200', '2026-12-06 10:00');
    cfMov($this->admin, 'transferencia', '400', '2026-12-07 10:00', -1);
    // Después de hoy: fuera del tramo. Se registra ese día porque una fecha futura no se acepta.
    $hoy = now();
    $this->travelTo('2026-12-20 18:00:00');
    cfMov($this->admin, 'cobro_venta', '9999', '2026-12-20 10:00');
    $this->travelTo($hoy);
    Caja::revertir($gasto->fresh(), 'Cargado dos veces', $this->admin);
    // Noviembre: del 1 al 14 neto 400; después del 14 no cuenta para «este mes».
    cfMov($this->admin, 'cobro_venta', '600', '2026-11-03 10:00');
    cfMov($this->admin, 'gasto', '200', '2026-11-04 10:00');
    cfMov($this->admin, 'cobro_venta', '5000', '2026-11-25 10:00');

    cfComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertOk()->assertInertia(fn ($p) => $p
        ->where('flujo.periodo', 'mes')
        ->where('flujo.desde', '2026-12-01')
        ->where('flujo.hasta', '2026-12-14')
        ->where('flujo.actual.entradas', '1500.00')
        ->where('flujo.actual.salidas', '200.00')
        ->where('flujo.actual.neto', '1300.00')
        ->where('flujo.anterior.neto', '400.00')
        ->where('flujo.variacion', '225')
        ->where('flujo.actual.por_tipo', fn ($t) => collect($t)->firstWhere('tipo', 'gasto')['neto'] === '-200.00'
            && collect($t)->firstWhere('tipo', 'transferencia') === null));

    // Mes pasado completo contra octubre (sin movimientos): sin variación.
    cfComo($this->admin)->get(route('panel.finanzas.cuentas', ['flujo' => 'mes_anterior']))->assertOk()->assertInertia(fn ($p) => $p
        ->where('flujo.desde', '2026-11-01')
        ->where('flujo.hasta', '2026-11-30')
        ->where('flujo.actual.neto', '5400.00')
        ->where('flujo.variacion', null));
});

test('período inválido y permisos', function () {
    cfComo($this->admin)->get(route('panel.finanzas.cuentas', ['flujo' => 'siglo']))->assertSessionHasErrors('flujo');
    cfComo(e17Usuario('tecnico'))->get(route('panel.finanzas.cuentas'))->assertForbidden();
});
