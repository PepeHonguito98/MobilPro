<?php

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function articulo(array $datos): ArticuloInventario
{
    return ArticuloInventario::create(array_merge([
        'marca' => 'Samsung', 'modelo' => 'A10', 'precio_venta' => 1000,
        'stock' => 5, 'stock_minimo' => 2, 'en_camino' => 0, 'activo' => true,
    ], $datos));
}

test('invitado es redirigido al login', function () {
    $this->get('/panel/inventario')->assertRedirect(route('login'));
});

test('muestra artículos reales con su estado de stock', function () {
    articulo(['modelo' => 'A10', 'stock' => 0]);
    articulo(['modelo' => 'A20', 'stock' => 2]);
    articulo(['modelo' => 'A30', 'stock' => 9]);

    $this->actingAs(User::factory()->create())
        ->get('/panel/inventario?orden=modelo')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Inventario/Index')
            ->where('articulos.total', 3)
            ->where('articulos.data.0.estado', 'sin_stock')
            ->where('articulos.data.1.estado', 'bajo')
            ->where('articulos.data.2.estado', 'disponible'));
});

test('filtra por búsqueda, marca y estado', function () {
    articulo(['marca' => 'Samsung', 'modelo' => 'A10', 'stock' => 0]);
    articulo(['marca' => 'Motorola', 'modelo' => 'G8', 'stock' => 9]);

    $user = User::factory()->create();

    $this->actingAs($user)->get('/panel/inventario?buscar=g8')
        ->assertInertia(fn (Assert $p) => $p->where('articulos.total', 1)->where('articulos.data.0.modelo', 'G8'));

    $this->actingAs($user)->get('/panel/inventario?marca=Samsung')
        ->assertInertia(fn (Assert $p) => $p->where('articulos.total', 1)->where('articulos.data.0.marca', 'Samsung'));

    $this->actingAs($user)->get('/panel/inventario?estado=sin_stock')
        ->assertInertia(fn (Assert $p) => $p->where('articulos.total', 1)->where('articulos.data.0.modelo', 'A10'));
});

/** Artículo "Módulo A13/A23" con compatibilidades reales del catálogo. */
function articuloA13A23(): ArticuloInventario
{
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $a13 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A13']);
    $a23 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A23']);
    $a23->codigos()->create(['codigo' => 'SM-A235F']);

    $articulo = articulo(['marca' => 'SAMSUNG', 'modelo' => 'MODULO X', 'con_marco' => true, 'color' => 'Azul']);
    $articulo->dispositivos()->attach([$a13->id, $a23->id]);

    return $articulo;
}

test('encuentra el artículo por cualquiera de sus compatibilidades y reordena el nombre', function () {
    articuloA13A23();
    articulo(['marca' => 'MOTOROLA', 'modelo' => 'G84']);
    $user = User::factory()->create();

    // Sin búsqueda: orden natural.
    $this->actingAs($user)->get('/panel/inventario?marca=SAMSUNG')
        ->assertInertia(fn (Assert $p) => $p
            ->where('articulos.data.0.nombre.compatibles.0.modelo', 'A13')
            ->where('articulos.data.0.nombre.compatibles.1.modelo', 'A23')
            ->where('articulos.data.0.nombre.con_marco', true)
            ->where('articulos.data.0.nombre.color', 'Azul'));

    // Por el 2.º compatible: aparece y A23 pasa primero; A13 sigue visible.
    $this->actingAs($user)->get('/panel/inventario?buscar=a23')
        ->assertInertia(fn (Assert $p) => $p
            ->where('articulos.total', 1)
            ->where('articulos.data.0.nombre.compatibles.0.modelo', 'A23')
            ->where('articulos.data.0.nombre.compatibles.0.coincide', true)
            ->where('articulos.data.0.nombre.compatibles.1.modelo', 'A13')
            ->where('articulos.data.0.nombre.compatibles.1.coincide', false));

    // Por código técnico.
    $this->actingAs($user)->get('/panel/inventario?buscar=SM-A235F')
        ->assertInertia(fn (Assert $p) => $p
            ->where('articulos.total', 1)
            ->where('articulos.data.0.nombre.compatibles.0.modelo', 'A23'));

    // Por color.
    $this->actingAs($user)->get('/panel/inventario?buscar=azul')
        ->assertInertia(fn (Assert $p) => $p->where('articulos.total', 1));
});

test('filtra los artículos sin compatibilidades y mantiene la paginación', function () {
    articuloA13A23();
    foreach (range(1, 12) as $i) {
        articulo(['modelo' => "SIN COMPAT {$i}"]);
    }
    $user = User::factory()->create();

    $this->actingAs($user)->get('/panel/inventario?compatibilidad=sin&por_pagina=10')
        ->assertInertia(fn (Assert $p) => $p
            ->where('articulos.total', 12)
            ->where('articulos.last_page', 2)
            ->has('articulos.data', 10));

    $this->actingAs($user)->get('/panel/inventario?compatibilidad=sin&por_pagina=10&page=2')
        ->assertInertia(fn (Assert $p) => $p->has('articulos.data', 2));
});
