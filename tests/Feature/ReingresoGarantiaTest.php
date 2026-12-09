<?php

/**
 * Reingreso por garantía sobre la misma orden y mensaje de WhatsApp «lista para retirar».
 */

use App\Models\OrdenEntrega;
use App\Models\OrdenReingreso;
use App\Models\OrdenReparacion;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Ordenes\MensajeRetiro;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Pablo Admin']);
});

afterEach(fn () => Carbon::setTestNow());

/** Orden reparada y entregada con garantía de 30 días. */
function rgOrdenEntregada(): OrdenReparacion
{
    $t = test();
    $o = e17Orden($t->admin);
    e17CotizarYAprobar($o, $t->admin, '50000');
    auth()->forgetGuards();
    $t->actingAs($t->admin);
    rgTerminar($o, 'Cambio de módulo');
    $t->post(route('panel.ordenes.entrega', $o), [
        'retirado_por' => 'Laura Gómez', 'estado_final' => 'Funciona', 'conformidad' => true, 'garantia_dias' => 30,
        'pagos' => [['importe' => '50000', 'medio' => 'efectivo']],
    ])->assertSessionHasNoErrors();

    return $o->fresh();
}

function rgTerminar(OrdenReparacion $o, string $trabajo): void
{
    $t = test();
    if ($o->fresh()->estado !== 'en_reparacion') {
        $t->post(route('panel.ordenes.estado', $o), ['estado' => 'en_reparacion'])->assertSessionHasNoErrors();
    }
    $t->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => $trabajo])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar');
}

test('reabrir una orden entregada: misma orden, motivo, fecha, garantía y historial conservado', function () {
    $o = rgOrdenEntregada();
    $ordenes = OrdenReparacion::count();
    $historial = $o->historial()->count();
    $entrega = $o->entrega;
    Carbon::setTestNow(now()->addDays(10));

    $this->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'El módulo dejó de dar imagen'])->assertSessionHasNoErrors();

    $o->refresh();
    $r = OrdenReingreso::sole();
    expect(OrdenReparacion::count())->toBe($ordenes) // no se crea otra orden
        ->and($o->estado)->toBe('recibido')
        ->and($r->orden_id)->toBe($o->id)
        ->and($r->numero)->toBe(1)
        ->and($r->motivo)->toBe('El módulo dejó de dar imagen')
        ->and($r->fecha->isSameMinute(now()))->toBeTrue()
        ->and($r->user_id)->toBe($this->admin->id)
        ->and($r->entrega_id)->toBe($entrega->id)
        ->and($r->garantia_dias)->toBe(30)
        ->and($r->en_garantia)->toBeTrue()
        ->and($r->abierto())->toBeTrue()
        // La entrega original y el historial siguen intactos; se agrega el cambio de estado.
        ->and(OrdenEntrega::sole()->only(['id', 'retirado_por', 'trabajos_realizados']))->toBe($entrega->only(['id', 'retirado_por', 'trabajos_realizados']))
        ->and($o->historial()->count())->toBe($historial + 1)
        ->and($o->historial()->reorder()->orderByDesc('id')->first()->observacion)->toStartWith('Reingreso por garantía N.º 1 (garantía vigente hasta el ')
        ->and($o->historial()->reorder()->orderByDesc('id')->first()->estado_anterior)->toBe('entregado')
        ->and($o->reparacion_trabajo)->toBe('Cambio de módulo');

    // La ficha lo muestra y ya no ofrece reabrir.
    $this->get(route('panel.ordenes.show', $o))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('orden.reingreso.abierto', true)->where('orden.reingreso.puede', false)
        ->where('orden.reingresos.0.motivo', 'El módulo dejó de dar imagen')->where('orden.reingresos.0.en_garantia', true));
});

test('el motivo es obligatorio y solo se reabre una orden entregada', function () {
    $o = e17Orden($this->admin);
    $this->actingAs($this->admin)->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'Sigue fallando'])->assertSessionHasErrors('motivo');

    $o = rgOrdenEntregada();
    $this->post(route('panel.ordenes.reingreso', $o), ['motivo' => ''])->assertSessionHasErrors('motivo');
    expect(OrdenReingreso::count())->toBe(0)->and($o->fresh()->estado)->toBe('entregado');

    // Dos envíos seguidos: el segundo ya encuentra la orden abierta.
    $this->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'No carga otra vez'])->assertSessionHasNoErrors();
    $this->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'No carga otra vez'])->assertSessionHasErrors('motivo');
    expect(OrdenReingreso::count())->toBe(1);
});

test('sin garantía vigente también se reabre, y queda registrado que estaba vencida', function () {
    $o = rgOrdenEntregada();
    Carbon::setTestNow(now()->addDays(45));

    $this->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'Se volvió a romper el pin'])->assertSessionHasNoErrors();

    expect(OrdenReingreso::sole()->en_garantia)->toBeFalse()
        ->and($o->historial()->reorder()->orderByDesc('id')->first()->observacion)->toContain('garantía vencida el');
});

test('el técnico sigue trabajando en la misma orden y al entregar se cierra el reingreso sin otra entrega', function () {
    $o = rgOrdenEntregada();
    $this->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'El módulo dejó de dar imagen'])->assertSessionHasNoErrors();

    $this->post(route('panel.ordenes.estado', $o), ['estado' => 'en_diagnostico'])->assertSessionHasNoErrors();
    rgTerminar($o, 'Cambio de flex de imagen (garantía)');
    $this->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura Gómez', 'conformidad' => true])->assertSessionHasNoErrors();

    $o->refresh();
    $r = OrdenReingreso::sole();
    expect($o->estado)->toBe('entregado')
        ->and(OrdenEntrega::count())->toBe(1) // la entrega original no se duplica
        ->and(OrdenEntrega::sole()->trabajos_realizados)->toBe('Cambio de módulo')
        ->and($r->abierto())->toBeFalse()
        ->and($r->retirado_por)->toBe('Laura Gómez')
        ->and($r->entregado_por)->toBe($this->admin->id)
        ->and($r->trabajos_realizados)->toBe('Cambio de flex de imagen (garantía)')
        ->and($r->conformidad)->toBeTrue()
        ->and(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('0.00')
        ->and($o->historial()->pluck('estado_nuevo')->filter(fn ($e) => $e === 'entregado')->count())->toBe(2)
        ->and($o->historial()->reorder()->orderByDesc('id')->first()->observacion)->toContain('reingreso por garantía N.º 1');

    // Se puede volver a reabrir (segundo reingreso).
    $this->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'Otra vez sin imagen'])->assertSessionHasNoErrors();
    expect(OrdenReingreso::where('orden_id', $o->id)->pluck('numero')->all())->toBe([1, 2]);
});

test('reabrir necesita el permiso de recibir equipos', function () {
    $o = rgOrdenEntregada();
    $tecnico = e17Usuario('tecnico');
    auth()->forgetGuards();
    $this->actingAs($tecnico)->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'El módulo dejó de dar imagen'])->assertForbidden();
    expect(OrdenReingreso::count())->toBe(0);
});

test('mensaje de WhatsApp: lista para retirar con todos los datos', function () {
    $o = e17Orden($this->admin, ['falla_declarada' => 'No da imagen']);
    $o->forceFill(['estado' => 'listo_para_retirar', 'reparacion_trabajo' => 'Cambio de módulo'])->save();
    $cliente = $o->cliente_snapshot['nombre'];

    expect(MensajeRetiro::texto($o->fresh(), 'La clínica del Celular'))->toBe(implode("\n", [
        "Hola, Sr./Sra. {$cliente}.",
        '',
        "Le informamos que su orden {$o->numero}, correspondiente a su equipo {$o->nombreEquipo()}, ingresado por «No da imagen», ya se encuentra lista para retirar.",
        '',
        'Estado: reparado.',
        'Trabajo realizado: Cambio de módulo.',
        'El equipo fue reparado y está disponible en nuestro local. Puede pasar a retirarlo cuando quiera.',
        '',
        'Muchas gracias por confiar en La clínica del Celular.',
    ]));

    // La ficha lo manda en lugar del comprobante de recepción.
    $this->actingAs($this->admin)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.para_cliente.estado', 'listo_para_retirar')
            ->where('orden.para_cliente.mensaje_retiro', fn ($m) => str_contains($m, 'ya se encuentra lista para retirar')));
});

test('mensaje de WhatsApp: sin reparación y con datos faltantes no inventa nada', function () {
    $o = e17Orden($this->admin, ['falla_declarada' => 'No enciende']);
    // Solo en memoria: la orden real siempre tiene falla; acá se prueba que un dato vacío se omite.
    $o->forceFill(['estado' => 'sin_reparacion', 'reparacion_trabajo' => 'No reparada', 'falla_declarada' => '',
        'equipo_snapshot' => [], 'cliente_snapshot' => ['nombre' => '']]);
    $o->setRelation('cliente', null);

    $texto = MensajeRetiro::texto($o, '');
    expect($texto)->toBe(implode("\n", [
        'Hola.',
        '',
        "Le informamos que su orden {$o->numero}, ya se encuentra lista para retirar.",
        '',
        'Estado: sin reparación.',
        'El equipo no pudo ser reparado y está disponible en nuestro local. Puede pasar a retirarlo cuando quiera.',
        '',
        'Muchas gracias por su confianza.',
    ]))->not->toContain('Trabajo realizado')->not->toContain('ingresado por');
});

test('mensaje de WhatsApp: en los demás estados se sigue enviando el comprobante de recepción', function () {
    $o = e17Orden($this->admin);
    foreach (['recibido', 'en_reparacion', 'esperando_aprobacion', 'entregado', 'cancelado'] as $estado) {
        $o->forceFill(['estado' => $estado])->save();
        expect(MensajeRetiro::texto($o->fresh(), 'X'))->toBeNull();
    }
    $o->forceFill(['estado' => 'recibido'])->save();
    $this->actingAs($this->admin)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.para_cliente.mensaje_retiro', null));
});
