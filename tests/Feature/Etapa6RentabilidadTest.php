<?php

/**
 * Plan maestro económico, etapa 6: panel de situación económica y rentabilidad (solo lectura).
 */

use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Indicadores;
use App\Support\Finanzas\Rentabilidad;
use Illuminate\Support\Carbon;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->hoy = now(CuentaCorriente::ZONA);
    Contabilidad::olvidarInicio();
});

test('el panel avisa lo que falta y la rentabilidad funciona sin entregas', function () {
    $p = Rentabilidad::panel($this->hoy->format('Y-m-d'), $this->hoy->format('Y-m-d'));
    expect($p['alertas'])->toContain('La contabilidad todavía no tiene fecha de inicio (Puesta en marcha).')
        ->and($p['dinero'])->toBe('0.00');

    [$ini, $fin] = Indicadores::limites(Carbon::parse($this->hoy->format('Y-m-d')), Carbon::parse($this->hoy->format('Y-m-d')));
    $r = Rentabilidad::resumen($ini, $fin);
    expect($r['ordenes'])->toBe([])->and($r['tecnicos'])->toBe([])->and($r['sin_costo'])->toBe(0);
});

test('la pantalla exige la capacidad de costos', function () {
    $this->actingAs(e17Usuario('tecnico'))->get(route('panel.finanzas.rentabilidad'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('panel.finanzas.rentabilidad'))->assertOk();
});
