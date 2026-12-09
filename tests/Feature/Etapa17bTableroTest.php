<?php

/**
 * Etapa 17B — Tablero del taller: columnas, tarjetas sin importes, disponibles, tomar y
 * liberar (atómico, con historial) y «Mis órdenes».
 */

use App\Models\OrdenAsignacion;
use App\Models\OrdenReparacion;
use App\Support\Ordenes\TableroTaller;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->tecnico2 = e17Usuario('tecnico', ['name' => 'Técnico Dos']);
});

test('cada orden cae en su columna según el estado y la cotización vigente', function () {
    expect(TableroTaller::columna('recibido', null))->toBe('pendientes')
        ->and(TableroTaller::columna('en_diagnostico', 'borrador'))->toBe('cotizadas')
        ->and(TableroTaller::columna('esperando_aprobacion', 'enviada'))->toBe('espera')
        ->and(TableroTaller::columna('esperando_aprobacion', 'aprobada'))->toBe('reparacion')
        ->and(TableroTaller::columna('en_reparacion', 'aprobada'))->toBe('reparacion')
        ->and(TableroTaller::columna('listo_para_retirar', 'aprobada'))->toBe('listas')
        ->and(TableroTaller::columna('cancelado', null))->toBe('listas');

    $pendiente = e17Orden($this->vendedor);
    $espera = e17Orden($this->vendedor);
    e17CotizarYAprobar($espera, $this->admin, '30000', false);
    $aprobada = e17Orden($this->vendedor);
    e17CotizarYAprobar($aprobada, $this->admin);

    $this->actingAs($this->tecnico)->get(route('panel.tablero', ['vista' => 'tablero']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Tablero/Index')->has('tarjetas', 3)->where('tarjetas', function ($tarjetas) use ($pendiente, $espera, $aprobada) {
            $col = collect($tarjetas)->pluck('columna', 'id');

            return $col[$pendiente->id] === 'pendientes' && $col[$espera->id] === 'espera' && $col[$aprobada->id] === 'reparacion';
        }));
});

test('las tarjetas no llevan importes y ordenan primero las urgentes', function () {
    $a = e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '20000']);
    $b = e17Orden($this->vendedor);
    $b->forceFill(['prioridad' => 'urgente'])->save();

    $this->actingAs($this->admin)->get(route('panel.tablero', ['vista' => 'tablero']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('tarjetas.0.id', $b->id)->where('tarjetas.0.prioridad', 'urgente')->where('tarjetas.1.id', $a->id)
            ->where('tarjetas.1', fn ($t) => collect($t)->keys()->intersect(['precio', 'total', 'importe', 'pagado', 'pendiente', 'presupuesto'])->isEmpty()));
    expect(OrdenReparacion::find($a->id)->prioridad)->toBe('normal');
});

test('un técnico toma una orden disponible y otro ya no puede tomarla', function () {
    $o = e17Orden($this->vendedor);
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico->id)
        ->and(OrdenAsignacion::where('orden_id', $o->id)->where('accion', 'tomar')->where('tecnico_id', $this->tecnico->id)->exists())->toBeTrue();

    auth()->forgetGuards();
    // Correcciones funcionales: el aviso nombra a quien la tiene.
    $this->actingAs($this->tecnico2)->post(route('panel.ordenes.tomar', $o))->assertSessionHasErrors('orden');
    expect(session('errors')->first('orden'))->toContain('Técnico Uno');
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico->id);

    // Disponibles: la tomada ya no aparece.
    auth()->forgetGuards();
    $this->actingAs($this->tecnico2)->get(route('panel.tablero', ['vista' => 'disponibles']))
        ->assertInertia(fn (Assert $p) => $p->has('tarjetas', 0)->where('disponibles', 0));
});

test('solo un técnico toma y libera; liberar exige ser quien la tiene (o poder asignar); el motivo es opcional', function () {
    $o = e17Orden($this->vendedor);
    expect(e17Estado($this->vendedor, 'post', route('panel.ordenes.tomar', $o)))->toBe(403)
        ->and(e17Estado($this->admin, 'post', route('panel.ordenes.tomar', $o)))->toBe(302);
    // P01b: el administrador con acceso total también toma (en un taller chico el dueño repara);
    // la libera con motivo y queda disponible otra vez.
    expect($o->fresh()->tecnico_id)->toBe($this->admin->id);
    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ordenes.liberar', $o), ['motivo' => 'La toma el técnico'])->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBeNull();
    auth()->forgetGuards();

    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    auth()->forgetGuards();
    $this->actingAs($this->tecnico2)->post(route('panel.ordenes.liberar', $o), ['motivo' => 'No es mía'])->assertSessionHasErrors('orden');
    auth()->forgetGuards();
    // P01d: sin motivo también se libera (queda quién y cuándo).
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.liberar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBeNull()
        ->and(OrdenAsignacion::where('orden_id', $o->id)->where('accion', 'liberar')->latest('id')->first()->user_id)->toBe($this->tecnico->id);
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.liberar', $o), ['motivo' => 'Falta un repuesto que no manejo'])->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBeNull()
        ->and(OrdenAsignacion::where('orden_id', $o->id)->where('accion', 'liberar')->latest('id')->value('motivo'))->toBe('Falta un repuesto que no manejo');
});

test('mis órdenes separa asignadas, tomadas, pendientes y finalizadas', function () {
    $asignada = e17Orden($this->vendedor, ['tecnico_id' => $this->tecnico->id]);
    $tomada = e17Orden($this->vendedor);
    $this->actingAs($this->tecnico)->post(route('panel.ordenes.tomar', $tomada))->assertSessionHasNoErrors();
    $ajena = e17Orden($this->vendedor, ['tecnico_id' => $this->tecnico2->id]);

    auth()->forgetGuards();
    // P01: la vista por defecto es el tablero único; «A mi cargo» sigue disponible con ?vista=mias.
    $this->actingAs($this->tecnico)->get(route('panel.tablero', ['vista' => 'mias']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('vista', 'mias')
            ->where('mias.asignadas', fn ($l) => collect($l)->pluck('id')->all() === [$asignada->id])
            ->where('mias.tomadas', fn ($l) => collect($l)->pluck('id')->all() === [$tomada->id])
            // Correcciones funcionales: tomar la orden la pasa a diagnóstico (en proceso), ya no queda pendiente.
            ->where('mias.pendientes', fn ($l) => collect($l)->pluck('id')->all() === [$asignada->id])
            ->where('mias.en_proceso', fn ($l) => collect($l)->pluck('id')->all() === [$tomada->id])
            ->has('mias.finalizadas', 0));
    expect($ajena->fresh()->tecnico_id)->toBe($this->tecnico2->id);

    // Quien no es técnico ve las que recibió.
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->get(route('panel.tablero', ['vista' => 'mias']))
        ->assertInertia(fn (Assert $p) => $p->has('mias.recibidas', 3)->where('es_tecnico', false));
});

test('el tablero exige poder ver órdenes', function () {
    expect(e17Estado(e17Usuario(null), 'get', route('panel.tablero')))->toBe(403)
        ->and(e17Estado(e17Usuario('socio'), 'get', route('panel.tablero')))->toBe(200)
        ->and(e17Estado(e17Usuario('asistente'), 'get', route('panel.tablero')))->toBe(200);
});
