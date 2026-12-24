<?php

/**
 * Estrellas del taller (socios, vendedores y Programador marcan prioridades con fecha opcional), el límite por persona
 * que ajusta el Programador y el enlace a la orden de los AVISO del chat.
 */

use App\Models\OrdenEstrella;
use App\Support\Chat\ChatInterno;
use App\Support\Ordenes\Estrellas;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->socio = e17Usuario('socio');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico');
});

function etComo($u)
{
    auth()->forgetGuards();

    return test()->actingAs($u);
}

/** Props del taller vistas por $u. */
function etTaller($u): array
{
    $props = [];
    etComo($u)->get(route('panel.tablero'))->assertOk()->assertInertia(function ($p) use (&$props) {
        $props = $p->toArray()['props'];
    });

    return $props;
}

test('socio y vendedor marcan con fecha opcional; la marcada va primera en el taller y en la franja de estrellas', function () {
    $vieja = e17Orden($this->vendedor);
    $nueva = e17Orden($this->vendedor);
    $manana = now('America/Argentina/Buenos_Aires')->addDay()->format('Y-m-d');

    etComo($this->socio)->post(route('panel.ordenes.estrella', $nueva), ['fecha' => $manana])->assertSessionHasNoErrors();
    etComo($this->vendedor)->post(route('panel.ordenes.estrella', $nueva), [])->assertSessionHasNoErrors();

    $taller = etTaller($this->vendedor);
    $sector = collect($taller['sectores'])->first(fn ($lista) => collect($lista)->contains('id', $nueva->id));
    expect($sector[0]['id'])->toBe($nueva->id)
        ->and(collect($sector)->pluck('id')->all())->toContain($vieja->id)
        ->and(array_column($taller['estrellas'], 'id'))->toBe([$nueva->id])
        ->and(array_column($sector[0]['estrellas'], 'nombre'))->toBe([$this->socio->name, $this->vendedor->name])
        ->and($sector[0]['estrellas'][0]['fecha_iso'])->toBe($manana)
        ->and($taller['mis_estrellas'])->toMatchArray(['usadas' => 1, 'limite' => 3]);
    // La fecha es interna: no cambia la estimada ni la pactada de la orden.
    expect($nueva->fresh()->fecha_estimada)->toEqual($nueva->fecha_estimada);
});

test('el límite es por persona: con las estrellas usadas no se marca otra; al entregar deja de contar', function () {
    $ordenes = collect(range(1, 4))->map(fn () => e17Orden($this->vendedor));
    foreach ($ordenes->take(3) as $o) {
        etComo($this->vendedor)->post(route('panel.ordenes.estrella', $o))->assertSessionHasNoErrors();
    }

    etComo($this->vendedor)->post(route('panel.ordenes.estrella', $ordenes[3]))->assertSessionHasErrors('estrella');
    // Otra persona tiene su propio límite.
    etComo($this->socio)->post(route('panel.ordenes.estrella', $ordenes[3]))->assertSessionHasNoErrors();
    // Cambiar la fecha de una propia no gasta otra estrella.
    etComo($this->vendedor)->post(route('panel.ordenes.estrella', $ordenes[0]), ['fecha' => Estrellas::hoy()])->assertSessionHasNoErrors();

    $ordenes[0]->forceFill(['estado' => 'entregado'])->save();
    expect(Estrellas::usadas($this->vendedor))->toBe(2);
    etComo($this->vendedor)->post(route('panel.ordenes.estrella', $ordenes[3]))->assertSessionHasNoErrors();
    etComo($this->vendedor)->post(route('panel.ordenes.estrella', $ordenes[0]))->assertSessionHasErrors('estrella');

    etComo($this->vendedor)->delete(route('panel.ordenes.estrella.quitar', $ordenes[1]))->assertSessionHasNoErrors();
    expect(OrdenEstrella::query()->where('user_id', $this->vendedor->id)->where('orden_id', $ordenes[1]->id)->exists())->toBeFalse()
        ->and(Estrellas::usadas($this->vendedor))->toBe(2);
});

test('la fecha no puede ser anterior a hoy', function () {
    $o = e17Orden($this->vendedor);
    etComo($this->vendedor)->post(route('panel.ordenes.estrella', $o), ['fecha' => '2020-01-01'])->assertSessionHasErrors('fecha');
    expect(OrdenEstrella::query()->count())->toBe(0);
});

test('técnico no marca estrellas pero las ve en el taller', function () {
    $o = e17Orden($this->vendedor);
    etComo($this->tecnico)->post(route('panel.ordenes.estrella', $o))->assertForbidden();
    etComo($this->socio)->post(route('panel.ordenes.estrella', $o))->assertSessionHasNoErrors();

    $taller = etTaller($this->tecnico);
    expect(array_column($taller['estrellas'], 'id'))->toBe([$o->id])
        ->and($taller['mis_estrellas'])->toBeNull();
});

test('solo el Programador cambia el límite de estrellas', function () {
    etComo($this->socio)->put(route('panel.ajustes.estrellas'), ['limite' => 5])->assertForbidden();
    etComo($this->admin)->put(route('panel.ajustes.estrellas'), ['limite' => 99])->assertSessionHasErrors('limite');
    etComo($this->admin)->put(route('panel.ajustes.estrellas'), ['limite' => 1])->assertSessionHasNoErrors();
    expect(Estrellas::limite())->toBe(1);

    [$a, $b] = [e17Orden($this->vendedor), e17Orden($this->vendedor)];
    etComo($this->vendedor)->post(route('panel.ordenes.estrella', $a))->assertSessionHasNoErrors();
    etComo($this->vendedor)->post(route('panel.ordenes.estrella', $b))->assertSessionHasErrors('estrella');
});

test('un AVISO del chat que nombra una orden lleva a esa orden', function () {
    $o = e17Orden($this->vendedor);
    ChatInterno::avisoAutomatico($this->admin, "{$o->numero} · equipo: el cliente aceptó el presupuesto");
    ChatInterno::avisoAutomatico($this->admin, 'Mañana cerramos a las 13');

    $avisos = collect(ChatInterno::global($this->vendedor))->where('tipo', 'aviso')->values();
    expect($avisos[0]['orden'])->toBe(['id' => $o->id, 'numero' => $o->numero])
        ->and($avisos[1]['orden'])->toBeNull();
});

test('las estrellas se ven y se ponen en el listado de órdenes, en Pactadas, en la ficha del cliente y en «Asignadas a otros»', function () {
    $orden = e17Orden($this->vendedor);
    $entregada = e17Orden($this->vendedor);
    $entregada->forceFill(['estado' => 'entregado'])->save();
    etComo($this->socio)->post(route('panel.ordenes.estrella', $orden), [])->assertSessionHasNoErrors();

    $props = function (string $url) {
        $res = [];
        etComo($this->vendedor)->get($url)->assertOk()->assertInertia(function ($p) use (&$res) {
            $res = $p->toArray()['props'];
        });

        return $res;
    };

    $listado = collect($props(route('panel.ordenes.index', ['vista' => 'todas']))['ordenes']['data'])->keyBy('id');
    expect(array_column($listado[$orden->id]['estrellas'], 'user_id'))->toBe([$this->socio->id])
        ->and($listado[$entregada->id]['estrellas'])->toBeNull();

    $cliente = collect($props(route('panel.clientes.show', $orden->cliente_id))['historial']['ordenes'])->keyBy('id');
    expect(array_column($cliente[$orden->id]['estrellas'], 'user_id'))->toBe([$this->socio->id])
        ->and($cliente[$entregada->id]['estrellas'])->toBeNull();

    $orden->forceFill(['fecha_pactada' => now()->addDay()])->save();
    $pactadas = collect($props(route('panel.pactadas'))['ordenes'])->keyBy('id');
    expect(array_column($pactadas[$orden->id]['estrellas'], 'user_id'))->toBe([$this->socio->id]);

    $tablero = collect($props(route('panel.tablero', ['vista' => 'tablero']))['tarjetas'])->keyBy('id');
    expect(array_column($tablero[$orden->id]['estrellas'], 'user_id'))->toBe([$this->socio->id]);
});
