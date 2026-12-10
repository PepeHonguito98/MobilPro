<?php

/**
 * Etapa 17E — Estadísticas: técnicos (tomadas, finalizadas, tiempo efectivo, pendientes),
 * vendedores (ventas, cobrado, órdenes, presupuestos aceptados) y panel general con
 * comparación contra el período anterior.
 */

use App\Support\Clientes\CuentaCorriente;
use App\Support\Estadisticas\Rendimiento;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
});

afterEach(fn () => Carbon::setTestNow());

test('las estadísticas de técnicos cuentan tomadas, finalizadas, tiempo y pendientes', function () {
    Carbon::setTestNow('2026-12-08 13:00:00');
    $a = e17Orden($this->vendedor);
    $b = e17Orden($this->vendedor);
    // Correcciones funcionales: el reloj es automático (arranca al tomar, se cierra al salir del taller).
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $b))->assertSessionHasNoErrors();
    Carbon::setTestNow('2026-12-08 13:45:00');
    // $b termina sin reparación (cuenta como finalizada): 45 minutos trabajados.
    $this->post(route('panel.ordenes.sin-reparacion', $b), ['motivo' => 'Placa dañada sin repuesto'])->assertSessionHasNoErrors();
    $this->post(route('panel.ordenes.tomar', $a))->assertSessionHasNoErrors(); // recién empieza: 0 segundos

    $hoy = Carbon::now(CuentaCorriente::ZONA);
    $t = collect(Rendimiento::tecnicos($hoy, $hoy))->firstWhere('id', $this->tecnico->id);
    expect($t['tomadas'])->toBe(2)->and($t['finalizadas'])->toBe(1)->and($t['segundos'])->toBe(2700)
        ->and($t['promedio_segundos'])->toBe(2700)->and($t['pendientes'])->toBe(1);
});

test('las estadísticas de vendedores y el panel general comparan con el período anterior', function () {
    Carbon::setTestNow('2026-12-08 13:00:00'); // hora fija: la orden ingresa «hace una hora» y después de medianoche eso sería ayer
    $hoy = Carbon::now(CuentaCorriente::ZONA)->startOfDay();
    $o = e17Orden($this->vendedor);
    e17CotizarYAprobar($o, $this->vendedor);
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->post(route('panel.ordenes.pagos', $o), ['importe' => '5000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();

    $v = collect(Rendimiento::vendedores($hoy, $hoy))->firstWhere('id', $this->vendedor->id);
    expect($v['ordenes'])->toBe(1)->and($v['aceptados'])->toBe(1)->and($v['cobrado'])->toBe('5000.00')->and($v['ventas'])->toBe(0);

    $g = Rendimiento::general($hoy, $hoy);
    expect($g['totales']['ingresadas'])->toBe(1)->and($g['totales']['cobrado'])->toBe('5000.00')->and($g['serie'])->toHaveCount(1);
    [$d, $h] = Rendimiento::anterior($hoy->copy()->subDays(6), $hoy);
    expect($h->format('Y-m-d'))->toBe($hoy->copy()->subDays(7)->format('Y-m-d'))->and($d->format('Y-m-d'))->toBe($hoy->copy()->subDays(13)->format('Y-m-d'));

    $this->actingAs($this->admin)->get(route('panel.rendimiento', ['agrupar' => 'semana']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Rendimiento/Index')->where('actual.totales.ingresadas', 1)->where('anterior.totales.ingresadas', 0)->where('filtros.agrupar', 'semana'));
});

test('el panel de rendimiento es solo para socio y admin', function () {
    expect(e17Estado(e17Usuario('socio'), 'get', route('panel.rendimiento')))->toBe(200)
        ->and(e17Estado($this->vendedor, 'get', route('panel.rendimiento')))->toBe(403)
        ->and(e17Estado($this->tecnico, 'get', route('panel.rendimiento')))->toBe(403)
        ->and(e17Estado(e17Usuario('asistente'), 'get', route('panel.rendimiento')))->toBe(403);
});
