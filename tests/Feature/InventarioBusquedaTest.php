<?php

/**
 * Listado de inventario: prioridad del buscador (modelo comercial antes que código
 * técnico) y paginación (50 por defecto, preferencia del usuario si eligió otra).
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\DispositivoCodigo;
use App\Models\Marca;
use App\Models\User;
use App\Support\Inventario\PaginacionInventario;

beforeEach(function () {
    $this->user = User::factory()->create();
});

function dispositivoBusqueda(string $marca, string $modelo, array $codigos = []): Dispositivo
{
    $m = Marca::obtenerOCrear($marca);
    $d = Dispositivo::create(['marca_id' => $m->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe($marca, $modelo)]);
    foreach ($codigos as $c) {
        DispositivoCodigo::forceCreate(['dispositivo_id' => $d->id, 'codigo' => $c, 'tipo' => 'tecnico']);
    }

    return $d;
}

function articuloBusqueda(Dispositivo $principal, array $adicionales = [], float $precio = 1000, array $extra = []): ArticuloInventario
{
    $a = ArticuloInventario::create(array_merge([
        'marca_id' => $principal->marca_id, 'precio_venta' => $precio, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0,
    ], $extra));
    $a->guardarCompatibilidades($principal->id, array_map(fn ($d) => $d->id, $adicionales));

    return $a;
}

function idsInventario($test, array $params): array
{
    return collect($test->actingAs($test->user)->get(route('panel.inventario', $params))
        ->viewData('page')['props']['articulos']['data'])->pluck('id')->all();
}

test('al buscar A20, primero los del modelo comercial Galaxy A20 y después los que coinciden solo por código', function () {
    // Coincide solo por código técnico ("XT2A20" contiene "a20"); precio menor para que el orden por precio lo pondría primero.
    $porCodigo = articuloBusqueda(dispositivoBusqueda('MOTOROLA', 'moto g8', ['XT2A20-1']), precio: 100);
    $a20 = articuloBusqueda(dispositivoBusqueda('SAMSUNG', 'Galaxy A20', ['SM-A205F']), precio: 900);
    $a30 = dispositivoBusqueda('SAMSUNG', 'Galaxy A30');
    // Galaxy A20 como compatible SECUNDARIO: también es coincidencia comercial.
    $secundario = articuloBusqueda($a30, [Dispositivo::where('modelo', 'Galaxy A20')->sole()], precio: 500);
    $sinRelacion = articuloBusqueda(dispositivoBusqueda('SAMSUNG', 'Galaxy S10'), precio: 50);

    $ids = idsInventario($this, ['buscar' => 'A20', 'orden' => 'precio', 'dir' => 'asc']);

    // Grupo comercial ordenado por precio (500, 900), después el de código; el que no coincide no aparece.
    expect($ids)->toBe([$secundario->id, $a20->id, $porCodigo->id])
        ->and($ids)->not->toContain($sinRelacion->id);

    // Dentro de cada grupo se mantiene el orden elegido (ahora precio descendente).
    expect(idsInventario($this, ['buscar' => 'A20', 'orden' => 'precio', 'dir' => 'desc']))
        ->toBe([$a20->id, $secundario->id, $porCodigo->id]);
});

test('marca + modelo comercial juntos encuentra el artículo, y el texto original va antes que el código técnico', function () {
    $marcaModelo = articuloBusqueda(dispositivoBusqueda('SAMSUNG', 'A20'), precio: 2);
    expect(idsInventario($this, ['buscar' => 'samsung a20']))->toBe([$marcaModelo->id]);

    // Artículo pendiente (sin relaciones) cuyo texto original dice "A20" vs. uno que coincide solo por código.
    $porCodigo = articuloBusqueda(dispositivoBusqueda('MOTOROLA', 'moto e7', ['XTA20']), precio: 1);
    $pendiente = ArticuloInventario::create([
        'marca_id' => $marcaModelo->marca_id, 'marca' => 'SAMSUNG', 'modelo' => 'A20 OLED', 'precio_venta' => 3,
        'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0,
    ]);

    expect(idsInventario($this, ['buscar' => 'a20', 'orden' => 'precio']))->toBe([$marcaModelo->id, $pendiente->id, $porCodigo->id]);
});

test('sigue encontrando por código técnico y por compatible secundario', function () {
    $a13 = dispositivoBusqueda('SAMSUNG', 'Galaxy A13', ['SM-A135F']);
    $g10 = dispositivoBusqueda('MOTOROLA', 'moto g10', ['XT2127-2']);
    $articulo = articuloBusqueda($a13, [$g10]);

    expect(idsInventario($this, ['buscar' => 'SM-A135']))->toBe([$articulo->id])
        ->and(idsInventario($this, ['buscar' => 'xt2127']))->toBe([$articulo->id]) // código del secundario
        ->and(idsInventario($this, ['buscar' => 'moto g10']))->toBe([$articulo->id]); // modelo del secundario
});

test('la búsqueda respeta los filtros activos', function () {
    $a20 = articuloBusqueda(dispositivoBusqueda('SAMSUNG', 'Galaxy A20'), extra: ['stock' => 0]);
    articuloBusqueda(dispositivoBusqueda('SAMSUNG', 'Galaxy A20e'), extra: ['stock' => 5]);

    expect(idsInventario($this, ['buscar' => 'a20', 'estado' => 'sin_stock']))->toBe([$a20->id]);
});

test('el listado muestra 50 artículos por página por defecto', function () {
    $d = dispositivoBusqueda('SAMSUNG', 'Galaxy A10');
    foreach (range(1, 55) as $i) {
        articuloBusqueda($d, precio: $i);
    }

    $props = $this->actingAs($this->user)->get(route('panel.inventario'))->viewData('page')['props'];

    expect($props['filtros']['por_pagina'])->toBe(50)
        ->and($props['articulos']['data'])->toHaveCount(50)
        ->and($props['articulos']['last_page'])->toBe(2)
        // Ver la cantidad por defecto no guarda ninguna preferencia.
        ->and(PaginacionInventario::guardada($this->user->fresh()))->toBeNull();
});

test('la cantidad elegida se guarda y se respeta en la próxima visita, con filtros y páginas', function () {
    $d = dispositivoBusqueda('SAMSUNG', 'Galaxy A10');
    foreach (range(1, 30) as $i) {
        articuloBusqueda($d, precio: $i, extra: ['stock' => $i % 2]);
    }

    // Cambio manual a 10.
    $props = $this->actingAs($this->user)->get(route('panel.inventario', ['por_pagina' => 10]))->viewData('page')['props'];
    expect($props['articulos']['data'])->toHaveCount(10)
        ->and(PaginacionInventario::guardada($this->user->fresh()))->toBe(10);

    // Próxima visita sin parámetro: 10.
    $this->user = $this->user->fresh();
    expect($this->actingAs($this->user)->get(route('panel.inventario'))->viewData('page')['props']['filtros']['por_pagina'])->toBe(10);

    // Filtros + página 2 con la cantidad guardada.
    $props = $this->actingAs($this->user)->get(route('panel.inventario', ['estado' => 'sin_stock', 'buscar' => 'a10', 'page' => 2]))
        ->viewData('page')['props'];
    expect($props['filtros']['por_pagina'])->toBe(10)
        ->and($props['filtros']['estado'])->toBe('sin_stock')
        ->and($props['articulos']['current_page'])->toBe(2)
        ->and($props['articulos']['data'])->toHaveCount(5); // 15 sin stock → 10 + 5

    // Una cantidad inválida no se guarda.
    $this->actingAs($this->user)->get(route('panel.inventario', ['por_pagina' => 7]))->assertOk();
    expect(PaginacionInventario::guardada($this->user->fresh()))->toBe(10);
});
