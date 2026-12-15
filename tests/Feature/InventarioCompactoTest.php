<?php

/**
 * Vista compacta del listado de inventario: el punto de stock usa el `estado`
 * que calcula Laravel, solo con el stock físico (en camino no cuenta).
 *   verde (disponible) = stock > mínimo · amarillo (bajo) = 1..mínimo · rojo (sin_stock) = 0
 */

use App\Models\ArticuloInventario;
use App\Models\Marca;
use App\Models\User;
use App\Support\Inventario\ColumnasInventario;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->marca = Marca::obtenerOCrear('SAMSUNG');
});

function articuloStock(int $marcaId, string $modelo, int $stock, int $minimo, int $enCamino = 0): ArticuloInventario
{
    return ArticuloInventario::create([
        'marca_id' => $marcaId, 'marca' => 'SAMSUNG', 'modelo' => $modelo, 'precio_venta' => 1234.5,
        'stock' => $stock, 'stock_minimo' => $minimo, 'en_camino' => $enCamino,
    ]);
}

test('el estado del stock sigue las tres reglas y no lo cambia la cantidad en camino', function () {
    $casos = [
        'verde: stock mayor al mínimo' => [articuloStock($this->marca->id, 'A01', 5, 2), 'disponible'],
        'verde: mínimo 0 y stock 1' => [articuloStock($this->marca->id, 'A02', 1, 0), 'disponible'],
        'amarillo: stock igual al mínimo' => [articuloStock($this->marca->id, 'A03', 2, 2), 'bajo'],
        'amarillo: stock menor al mínimo' => [articuloStock($this->marca->id, 'A04', 1, 3), 'bajo'],
        'amarillo aunque haya en camino' => [articuloStock($this->marca->id, 'A05', 1, 3, 10), 'bajo'],
        'rojo: sin stock' => [articuloStock($this->marca->id, 'A06', 0, 2), 'sin_stock'],
        'rojo aunque haya en camino' => [articuloStock($this->marca->id, 'A07', 0, 2, 5), 'sin_stock'],
        'rojo con mínimo 0' => [articuloStock($this->marca->id, 'A08', 0, 0, 3), 'sin_stock'],
    ];

    $filas = collect($this->actingAs($this->user)->get(route('panel.inventario', ['por_pagina' => 25]))
        ->viewData('page')['props']['articulos']['data'])->keyBy('id');

    foreach ($casos as $caso => [$articulo, $esperado]) {
        expect($filas[$articulo->id]['estado'])->toBe($esperado, $caso);
    }
    // La vista compacta solo necesita nombre y precio además del estado: siguen llegando.
    expect($filas->first()['nombre']['texto'])->not->toBe('')
        ->and($filas->first()['precio'])->toBe(1234.5);
});

test('los filtros de estado coinciden con el punto de color', function () {
    $verde = articuloStock($this->marca->id, 'A11', 4, 1);
    $amarillo = articuloStock($this->marca->id, 'A12', 1, 1);
    $rojo = articuloStock($this->marca->id, 'A13', 0, 1, 7);

    $ids = fn (string $estado) => collect($this->actingAs($this->user)->get(route('panel.inventario', ['estado' => $estado]))
        ->viewData('page')['props']['articulos']['data'])->pluck('id')->all();

    expect($ids('disponible'))->toBe([$verde->id])
        ->and($ids('bajo'))->toBe([$amarillo->id])
        ->and($ids('sin_stock'))->toBe([$rojo->id]);
});

test('la configuración de tabla guarda y conserva las columnas del usuario', function () {
    $this->actingAs($this->user)
        ->put(route('panel.preferencias.columnas-inventario'), ['columnas' => ['precio', 'stock']])
        ->assertRedirect();

    $this->actingAs($this->user->fresh())->get(route('panel.inventario'))
        // Costo y ganancia se suman siempre para quien ve costos (el usuario sin rol actúa como Programador).
        ->assertInertia(fn (Assert $page) => $page->where('columnas.visibles', ['articulo', 'precio', 'costo', 'ganancia', 'stock']));

    expect(ColumnasInventario::de($this->user->fresh()))->toBe(['articulo', 'precio', 'stock']);
});

test('el alta de artículos sigue disponible', function () {
    $this->actingAs($this->user)->get(route('panel.inventario.create', ['volver' => '/panel/inventario']))->assertOk();
});
