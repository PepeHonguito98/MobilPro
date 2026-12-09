<?php

/**
 * Etapa 17D — Reloj del negocio y tiempos por orden.
 *
 * Correcciones funcionales: el cronómetro manual (iniciar/pausar/finalizar) se reemplazó por
 * el reloj automático: arranca al tomar la orden, se pausa en las esperas, se cierra solo al
 * salir del taller y no se reinicia al cambiar de técnico. Estas pruebas cubren lo mismo que
 * antes (tramos, cierre automático, tiempos por etapa) con la regla nueva.
 */

use App\Models\OrdenTiempo;
use App\Support\Ordenes\Cronometro;
use App\Support\Ordenes\RelojOrden;
use App\Support\Ordenes\Tecnicos;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->tecnico2 = e17Usuario('tecnico', ['name' => 'Técnico Dos']);
});

afterEach(fn () => Carbon::setTestNow());

test('el reloj arranca al tomar la orden, se pausa en la espera y no acepta controles manuales', function () {
    Carbon::setTestNow('2026-12-08 13:00:00');
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']); // P01d: sin precio → diagnóstico
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->toma_at->toIso8601String())->toBe(Carbon::parse('2026-12-08 13:00:00')->toIso8601String())
        ->and($o->estado)->toBe('en_diagnostico')
        ->and(OrdenTiempo::where('orden_id', $o->id)->where('origen', 'automatico')->whereNull('fin')->count())->toBe(1);

    // No hay botón manual: el servidor rechaza iniciar, pausar o finalizar.
    foreach (['iniciar', 'pausar', 'reanudar', 'finalizar'] as $accion) {
        $this->post(route('panel.ordenes.cronometro', [$o, $accion]))->assertSessionHasErrors('cronometro');
    }

    Carbon::setTestNow('2026-12-08 13:30:00');
    e17CotizarYAprobar($o, $this->admin, '30000', false); // cotización enviada: «Cotizado» = espera
    expect($o->fresh()->estado)->toBe('esperando_aprobacion');

    Carbon::setTestNow('2026-12-08 14:00:00');
    $r = RelojOrden::resumen($o->fresh());
    expect($r['transcurrido'])->toBe(3600)->and($r['trabajado'])->toBe(1800)
        ->and($r['corriendo'])->toBeFalse()->and($r['en_espera'])->toBeTrue()->and($r['automatico'])->toBeTrue();
});

test('cambiar de técnico no reinicia el reloj y el tiempo queda por persona', function () {
    Carbon::setTestNow('2026-12-08 13:00:00');
    $o = e17Orden($this->vendedor);
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    Carbon::setTestNow('2026-12-08 13:30:00');
    Tecnicos::asignar($o->fresh(), $this->tecnico2->id, $this->admin, 'Reparte trabajo');
    Carbon::setTestNow('2026-12-08 14:00:00');

    $o->refresh();
    $r = RelojOrden::resumen($o);
    expect($o->toma_at->toIso8601String())->toBe(Carbon::parse('2026-12-08 13:00:00')->toIso8601String())
        ->and($r['transcurrido'])->toBe(3600)->and($r['trabajado'])->toBe(3600)->and($r['responsable'])->toBe('Técnico Dos')
        ->and(collect($r['por_persona'])->pluck('segundos', 'nombre')->all())->toBe(['Técnico Uno' => 1800, 'Técnico Dos' => 1800]);
    expect(OrdenTiempo::where('orden_id', $o->id)->orderBy('id')->pluck('cierre')->all())->toBe(['cambio', null]);
});

test('si la orden sale del taller el reloj se cierra solo', function () {
    $o = e17Orden($this->vendedor);
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ordenes.estado', $o), ['estado' => 'cancelado', 'observacion' => 'El cliente desistió'])->assertSessionHasNoErrors();
    $t = OrdenTiempo::where('orden_id', $o->id)->sole();
    expect($t->fin)->not->toBeNull()->and($t->cierre)->toBe('sistema')->and(RelojOrden::resumen($o->fresh())['corriendo'])->toBeFalse();
});

test('el tiempo por etapa separa calendario y efectivo', function () {
    Carbon::setTestNow('2026-12-08 12:00:00'); // 09:00 en Argentina
    $o = e17Orden($this->vendedor, ['fecha_ingreso' => '2026-12-08T09:00', 'precio_modalidad' => 'cotizar']);
    Carbon::setTestNow('2026-12-08 13:00:00');
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors(); // pasa a diagnóstico
    Carbon::setTestNow('2026-12-08 13:30:00');
    e17CotizarYAprobar($o, $this->admin, '30000', false); // espera de aprobación: el reloj se pausa
    Carbon::setTestNow('2026-12-08 15:00:00');

    $etapas = collect(Cronometro::etapas($o->fresh()))->keyBy('estado');
    expect($etapas['recibido']['calendario'])->toBe(3600)->and($etapas['recibido']['efectivo'])->toBe(0)
        ->and($etapas['en_diagnostico']['calendario'])->toBe(1800)->and($etapas['en_diagnostico']['efectivo'])->toBe(1800)
        ->and($etapas['esperando_aprobacion']['calendario'])->toBe(5400)->and($etapas['esperando_aprobacion']['efectivo'])->toBe(0);

    auth()->forgetGuards();
    $this->actingAs($this->admin)->get(route('panel.ordenes.show', $o))
        ->assertInertia(fn (Assert $p) => $p->where('orden.reloj.trabajado', 1800)->where('orden.reloj.transcurrido', 7200)->where('orden.reloj.automatico', true));
});
