<?php

use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
});

test('un invitado es enviado al login', function () {
    $this->get(route('panel.dispositivos.index'))->assertRedirect(route('login'));
    $this->get(route('panel.dispositivos.buscar', ['q' => 'a']))->assertRedirect(route('login'));
});

test('crea un dispositivo con marca nueva y varios códigos técnicos', function () {
    $this->actingAs($this->user)->post(route('panel.dispositivos.store'), [
        'marca_nueva' => ' motorola ',
        'modelo' => 'Moto  G84',
        'codigos' => ['xt2347-1', 'XT2347-2'],
        'activo' => true,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $d = Dispositivo::with(['marca', 'codigos'])->sole();

    expect($d->marca->nombre)->toBe('MOTOROLA')
        ->and($d->modelo)->toBe('Moto G84')
        ->and($d->codigos->pluck('codigo')->all())->toBe(['XT2347-1', 'XT2347-2']);
});

test('no permite duplicar un modelo en la misma marca ni reutilizar un código técnico', function () {
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $a13 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy A13']);
    $a13->codigos()->create(['codigo' => 'SM-A135F']);

    $this->actingAs($this->user)->post(route('panel.dispositivos.store'), [
        'marca_id' => $samsung->id, 'modelo' => 'GALAXY A13',
    ])->assertSessionHasErrors('modelo');

    $this->actingAs($this->user)->post(route('panel.dispositivos.store'), [
        'marca_id' => $samsung->id, 'modelo' => 'Galaxy A23', 'codigos' => ['sm-a135f'],
    ])->assertSessionHasErrors('codigos');

    // La marca escrita como nueva tampoco se duplica.
    $this->actingAs($this->user)->post(route('panel.dispositivos.store'), [
        'marca_nueva' => 'Samsung', 'modelo' => 'Galaxy A23',
    ])->assertSessionHasNoErrors();

    expect(Marca::count())->toBe(1)->and(Dispositivo::count())->toBe(2);
});

test('editar conserva el propio modelo y reemplaza los códigos', function () {
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $d = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A13']);
    $d->codigos()->create(['codigo' => 'SM-A135F']);

    $this->actingAs($this->user)->put(route('panel.dispositivos.update', $d), [
        'marca_id' => $samsung->id, 'modelo' => 'A13', 'codigos' => ['SM-A135M'], 'activo' => true,
    ])->assertSessionHasNoErrors();

    expect($d->fresh()->codigos->pluck('codigo')->all())->toBe(['SM-A135M']);
});

test('el buscador encuentra por modelo o código, también los inactivos (sin módulos todavía)', function () {
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $a13 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A13']);
    $a13->codigos()->create(['codigo' => 'SM-A135F']);
    Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A23']);

    $this->actingAs($this->user)->getJson(route('panel.dispositivos.buscar', ['q' => 'a13']))
        ->assertOk()->assertJsonCount(1)->assertJsonPath('0.modelo', 'A13')->assertJsonPath('0.marca', 'SAMSUNG');

    $this->actingAs($this->user)->getJson(route('panel.dispositivos.buscar', ['q' => 'sm-a135']))
        ->assertJsonPath('0.modelo', 'A13')->assertJsonMissingPath('0.codigos');

    // Recién creado ningún módulo lo usa → inactivo, pero el selector lo sigue ofreciendo
    // (si no, nunca se podría cargar su primera compatibilidad).
    expect($a13->fresh()->activo)->toBeFalse();
    $this->actingAs($this->user)->getJson(route('panel.dispositivos.buscar', ['q' => 'a13']))->assertJsonCount(1);
});

test('el listado muestra marca, códigos y cantidad de artículos', function () {
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $d = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A13']);
    $d->codigos()->create(['codigo' => 'SM-A135F']);

    $this->actingAs($this->user)->get(route('panel.dispositivos.index', ['buscar' => 'SM-A135F']))
        ->assertInertia(fn (Assert $p) => $p->component('Dispositivos/Index')
            ->where('dispositivos.total', 1)
            ->where('dispositivos.data.0.marca', 'SAMSUNG')
            ->where('dispositivos.data.0.codigos.0', 'SM-A135F')
            ->where('dispositivos.data.0.articulos', 0));
});

test('no acepta el mismo modelo escrito distinto (misma clave que uno importado)', function () {
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    // Así queda un dispositivo importado del catálogo: nombre de la fuente + clave normalizada.
    Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy A13', 'clave' => 'a13']);

    $this->actingAs($this->user)->post(route('panel.dispositivos.store'), [
        'marca_id' => $samsung->id, 'modelo' => 'A13',
    ])->assertSessionHasErrors(['modelo' => 'Ese modelo ya existe en el catálogo como "Galaxy A13".']);

    // Un modelo distinto se crea y guarda su clave.
    $this->actingAs($this->user)->post(route('panel.dispositivos.store'), [
        'marca_id' => $samsung->id, 'modelo' => 'A13 5G',
    ])->assertSessionHasNoErrors();

    expect(Dispositivo::where('modelo', 'A13 5G')->value('clave'))->toBe('a135g');
});

// --- Año de lanzamiento y filtro "Año de lanzamiento desde" ----------------------------

/** Catálogo chico: 2018, 2020, 2022, 2023 y uno sin año (Unknown). */
function catalogoConAnios(): array
{
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $motorola = Marca::obtenerOCrear('MOTOROLA');
    $crear = fn ($marca, $modelo, $anio) => Dispositivo::create(['marca_id' => $marca->id, 'modelo' => $modelo])
        ->forceFill(['anio_lanzamiento' => $anio, 'anio_fuente' => $anio ? 'prueba' : null])->save();

    $crear($samsung, 'Galaxy A8', 2018);
    $crear($samsung, 'Galaxy A51', 2020);
    $crear($samsung, 'Galaxy A13', 2022);
    $crear($motorola, 'Moto G84', 2023);
    $crear($samsung, 'Galaxy Desconocido', null);

    return [$samsung, $motorola];
}

test('calendario de años: todos los años en orden, los vacíos deshabilitados (total 0) y Unknown aparte', function () {
    $this->travelTo(now()->setDate(2026, 6, 1));
    catalogoConAnios();

    $this->actingAs($this->user)->get(route('panel.dispositivos.index'))
        ->assertInertia(fn (Assert $p) => $p
            // Del más viejo del catálogo (2018) al actual (2026), en orden y sin saltos.
            ->where('calendario.anios', [
                ['anio' => 2018, 'total' => 1], ['anio' => 2019, 'total' => 0],
                ['anio' => 2020, 'total' => 1], ['anio' => 2021, 'total' => 0],
                ['anio' => 2022, 'total' => 1], ['anio' => 2023, 'total' => 1],
                ['anio' => 2024, 'total' => 0], ['anio' => 2025, 'total' => 0],
                ['anio' => 2026, 'total' => 0],
            ])
            ->where('calendario.unknown', 1) // Unknown va al final del selector
            ->where('filtros.desde', '')
            ->where('dispositivos.total', 5));

    $fila = fn (string $modelo) => collect($this->actingAs($this->user)
        ->get(route('panel.dispositivos.index', ['buscar' => $modelo]))
        ->viewData('page')['props']['dispositivos']['data'])->firstWhere('modelo', $modelo);

    expect($fila('Galaxy A13')['anio'])->toBe(2022)
        ->and($fila('Galaxy Desconocido')['anio'])->toBeNull();
});

test('un año sin dispositivos no se puede elegir: se ignora y se muestran todos', function () {
    $this->travelTo(now()->setDate(2026, 6, 1));
    catalogoConAnios();

    $r = $this->actingAs($this->user)->get(route('panel.dispositivos.index', ['desde' => 2021]))
        ->viewData('page')['props'];

    expect($r['filtros']['desde'])->toBe('')
        ->and($r['dispositivos']['total'])->toBe(5);
});

test('los Unknown van siempre al final, con y sin filtro de año; "unknown" muestra solo los sin año', function () {
    [$samsung] = catalogoConAnios();
    // Uno sin año cuyo nombre ordenaría primero, para comprobar que igual va al final.
    Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'AAA Sin año']);

    $modelos = fn (array $params) => collect($this->actingAs($this->user)
        ->get(route('panel.dispositivos.index', $params))
        ->viewData('page')['props']['dispositivos']['data'])->pluck('modelo')->all();

    expect(array_slice($modelos([]), -2))->toBe(['AAA Sin año', 'Galaxy Desconocido'])
        ->and($modelos(['desde' => 2022]))->toBe(['Moto G84', 'Galaxy A13', 'AAA Sin año', 'Galaxy Desconocido'])
        ->and($modelos(['desde' => 'unknown']))->toBe(['AAA Sin año', 'Galaxy Desconocido']);
});

test('desde 2020 muestra 2020 en adelante, excluye los anteriores y mantiene los Unknown', function () {
    catalogoConAnios();

    $modelos = fn (array $params) => collect($this->actingAs($this->user)
        ->get(route('panel.dispositivos.index', $params))
        ->viewData('page')['props']['dispositivos']['data'])->pluck('modelo')->sort()->values()->all();

    expect($modelos(['desde' => 2020]))->toBe(['Galaxy A13', 'Galaxy A51', 'Galaxy Desconocido', 'Moto G84'])
        ->and($modelos(['desde' => 2023]))->toBe(['Galaxy Desconocido', 'Moto G84'])
        ->and($modelos([]))->toHaveCount(5) // sin filtro: todos
        ->and($modelos(['desde' => 1999]))->toHaveCount(5); // año que no está en el catálogo: se ignora
});

test('el filtro de año se combina con el buscador, la marca y la paginación', function () {
    [$samsung] = catalogoConAnios();

    $props = fn (array $params) => $this->actingAs($this->user)
        ->get(route('panel.dispositivos.index', $params))->viewData('page')['props'];

    // Buscador + año: "Galaxy" desde 2020 → A13, A51 y el Unknown (no el A8 de 2018 ni el Moto).
    $r = $props(['buscar' => 'galaxy', 'desde' => 2020]);
    expect(collect($r['dispositivos']['data'])->pluck('modelo')->sort()->values()->all())
        ->toBe(['Galaxy A13', 'Galaxy A51', 'Galaxy Desconocido']);

    // Marca + año.
    $r = $props(['marca' => $samsung->id, 'desde' => 2022]);
    expect(collect($r['dispositivos']['data'])->pluck('modelo')->sort()->values()->all())
        ->toBe(['Galaxy A13', 'Galaxy Desconocido']);

    // Paginación: 10 por página con 12 resultados → 2 páginas, y el filtro queda en los enlaces.
    foreach (range(1, 8) as $i) {
        Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => "Galaxy Extra {$i}"])
            ->forceFill(['anio_lanzamiento' => 2024])->save();
    }
    $r = $props(['desde' => 2020, 'por_pagina' => 10, 'page' => 2]);
    expect($r['dispositivos']['total'])->toBe(12)
        ->and($r['dispositivos']['last_page'])->toBe(2)
        ->and($r['dispositivos']['data'])->toHaveCount(2)
        ->and($r['dispositivos']['prev_page_url'])->toContain('desde=2020')
        // El Unknown queda al final: es el último de la última página.
        ->and(last($r['dispositivos']['data'])['modelo'])->toBe('Galaxy Desconocido');
});
