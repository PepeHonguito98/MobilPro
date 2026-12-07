<?php

/**
 * Etapa 18 — Órdenes pactadas: cambios directos (admin, socio, vendedor), solicitudes de
 * técnico y asistente (aprobar, rechazar, pedir aclaración), historial y avisos en el
 * Centro de operaciones.
 */

use App\Models\Actividad;
use App\Models\OrdenPactoHistorial;
use App\Models\OrdenSolicitud;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Ordenes\Pactos;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Tomás']);
    $this->asistente = e17Usuario('asistente');
    $this->socio = e17Usuario('socio');
});

afterEach(fn () => Carbon::setTestNow());

function e18Fecha(int $horas): string
{
    return Carbon::now(CuentaCorriente::ZONA)->addHours($horas)->format('Y-m-d\TH:i');
}

test('admin, socio y vendedor cambian el pacto directo y queda en el historial', function () {
    $o = e17Orden($this->vendedor);
    foreach ([$this->vendedor, $this->socio, $this->admin] as $i => $u) {
        auth()->forgetGuards();
        $this->actingAs($u)->put(route('panel.ordenes.pacto', $o), [
            'fecha_pactada' => e18Fecha(48 + $i), 'prioridad' => 'alta', 'posicion' => $i + 1, 'responsable_id' => $this->vendedor->id,
            'pacto_observaciones' => 'Lo necesita para viajar', 'motivo' => 'Acordado por teléfono',
        ])->assertSessionHasNoErrors();
    }
    $o->refresh();
    expect($o->prioridad)->toBe('alta')->and($o->posicion)->toBe(3)->and($o->responsable_id)->toBe($this->vendedor->id)
        ->and(Pactos::estado($o))->toBe('en_termino')
        ->and(OrdenPactoHistorial::where('orden_id', $o->id)->where('campo', 'fecha_pactada')->count())->toBe(3)
        ->and(OrdenPactoHistorial::where('orden_id', $o->id)->where('campo', 'prioridad')->count())->toBe(1);

    expect(e17Estado($this->tecnico, 'put', route('panel.ordenes.pacto', $o), ['prioridad' => 'baja']))->toBe(403)
        ->and(e17Estado($this->asistente, 'put', route('panel.ordenes.pacto', $o), ['prioridad' => 'baja']))->toBe(403);
    expect($o->fresh()->prioridad)->toBe('alta');
});

test('un técnico pide un cambio; aprobado se aplica y avisa en el Centro de operaciones', function () {
    $o = e17Orden($this->vendedor);
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.solicitudes.store', $o), ['tipo' => 'prioridad', 'valor' => 'urgente', 'motivo' => 'El cliente llamó dos veces'])
        ->assertSessionHasNoErrors();
    $s = OrdenSolicitud::firstOrFail();
    expect($s->estado)->toBe('pendiente')->and($o->fresh()->prioridad)->toBe('normal')
        ->and(Actividad::where('accion', 'solicitud_cambio')->where('sujeto_id', $o->id)->exists())->toBeTrue();
    // No puede repetir la misma solicitud mientras no se resuelva.
    $this->post(route('panel.ordenes.solicitudes.store', $o), ['tipo' => 'prioridad', 'valor' => 'alta', 'motivo' => 'Otra vez lo mismo'])->assertSessionHasErrors('tipo');
    // Ni resolverla.
    expect(e17Estado($this->tecnico, 'post', route('panel.solicitudes.resolver', $s), ['decision' => 'aprobar']))->toBe(403);

    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->post(route('panel.solicitudes.resolver', $s), ['decision' => 'aprobar'])->assertSessionHasNoErrors();
    expect($o->fresh()->prioridad)->toBe('urgente')->and($s->fresh()->estado)->toBe('aprobada')->and($s->fresh()->resuelto_por)->toBe($this->vendedor->id)
        ->and(OrdenPactoHistorial::where('campo', 'prioridad')->value('solicitud_id'))->toBe($s->id);
    $this->post(route('panel.solicitudes.resolver', $s), ['decision' => 'rechazar', 'respuesta' => 'Ya no'])->assertSessionHasErrors('decision');
});

test('pedir aclaración devuelve la solicitud a quien la hizo; rechazar exige motivo', function () {
    $o = e17Orden($this->vendedor);
    $o->forceFill(['fecha_pactada' => Carbon::now(CuentaCorriente::ZONA)->addDays(3)->format('Y-m-d H:i:s')])->save();
    $this->actingAs($this->asistente)->post(route('panel.ordenes.solicitudes.store', $o), ['tipo' => 'adelantar', 'valor' => e18Fecha(96), 'motivo' => 'El cliente viaja antes'])
        ->assertSessionHasErrors(['valor' => 'Para adelantar, la fecha tiene que ser anterior a la pactada.']);
    $this->post(route('panel.ordenes.solicitudes.store', $o), ['tipo' => 'adelantar', 'valor' => e18Fecha(24), 'motivo' => 'El cliente viaja antes'])->assertSessionHasNoErrors();
    $s = OrdenSolicitud::firstOrFail();

    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.solicitudes.resolver', $s), ['decision' => 'aclaracion'])->assertSessionHasErrors('respuesta');
    $this->post(route('panel.solicitudes.resolver', $s), ['decision' => 'aclaracion', 'respuesta' => '¿A qué hora lo necesita?'])->assertSessionHasNoErrors();
    expect($s->fresh()->estado)->toBe('aclaracion');

    // Solo quien pidió contesta.
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->post(route('panel.solicitudes.aclarar', $s), ['aclaracion' => 'A la mañana'])->assertSessionHasErrors('aclaracion');
    auth()->forgetGuards();
    $this->actingAs($this->asistente)->post(route('panel.solicitudes.aclarar', $s), ['aclaracion' => 'Antes de las 10'])->assertSessionHasNoErrors();
    expect($s->fresh()->estado)->toBe('pendiente')->and($s->fresh()->aclaracion_respuesta)->toBe('Antes de las 10');

    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.solicitudes.resolver', $s), ['decision' => 'rechazar'])->assertSessionHasErrors('respuesta');
    $this->post(route('panel.solicitudes.resolver', $s), ['decision' => 'rechazar', 'respuesta' => 'No llegan los repuestos'])->assertSessionHasNoErrors();
    expect($s->fresh()->estado)->toBe('rechazada')
        ->and(OrdenPactoHistorial::where('campo', 'solicitud')->where('solicitud_id', $s->id)->count())->toBe(4)
        ->and(OrdenPactoHistorial::where('campo', 'fecha_pactada')->exists())->toBeFalse();
});

test('el estado del pacto, la lista de pactadas y las alertas del inicio', function () {
    $vencida = e17Orden($this->vendedor);
    $vencida->forceFill(['fecha_pactada' => Carbon::now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d H:i:s')])->save();
    $lejos = e17Orden($this->vendedor);
    $lejos->forceFill(['fecha_pactada' => Carbon::now(CuentaCorriente::ZONA)->addDays(5)->format('Y-m-d H:i:s')])->save();
    e17Orden($this->vendedor); // sin pactar
    expect(Pactos::estado($vencida->fresh()))->toBe('vencida')->and(Pactos::estado($lejos->fresh()))->toBe('en_termino');

    $this->actingAs($this->vendedor)->get(route('panel.pactadas'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Pactadas/Index')->has('ordenes', 2)->where('ordenes.0.id', $vencida->id));
    $this->get(route('panel.pactadas', ['vista' => 'vencidas']))->assertInertia(fn (Assert $p) => $p->has('ordenes', 1));
    $this->get(route('panel'))->assertInertia(fn (Assert $p) => $p->where('panel.bloques.alertas', fn ($a) => collect($a)->contains(fn ($x) => $x['ruta'] === 'panel.pactadas')));

    // El técnico ve solo sus solicitudes; la ficha de la orden trae el pacto.
    auth()->forgetGuards();
    $this->actingAs($this->tecnico)->get(route('panel.ordenes.show', $vencida))->assertInertia(fn (Assert $p) => $p->where('orden.pacto.estado', 'vencida')->where('orden.pacto.opciones.responsables', []));
});
