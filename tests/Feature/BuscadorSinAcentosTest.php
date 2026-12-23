<?php

/**
 * Los buscadores no distinguen acentos ni eñes: «camara» encuentra «Cámara» y «peña» encuentra «Pena» (y al revés).
 * Los signos (guiones, puntos) se siguen respetando.
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\User;
use App\Support\Catalogo\Normalizador;

test('plano() quita acentos y eñes, en minúsculas y en mayúsculas', function () {
    expect(Normalizador::plano('CÁMARA Peña Güemes ÑANDÚ'))->toBe('camara pena guemes nandu')
        ->and(Normalizador::contiene('Cámara'))->toBe('%camara%');
});

test('los clientes se encuentran con o sin acentos y eñes', function () {
    Cliente::create(['nombre' => 'José', 'apellido' => 'Peña']);
    Cliente::create(['nombre' => 'ÁNGEL', 'apellido' => 'MUÑOZ']);
    Cliente::create(['nombre' => 'Beto', 'apellido' => 'Lopez']);

    $nombres = fn (string $texto) => Cliente::query()->buscar($texto)->orderBy('id')->pluck('nombre')->all();

    expect($nombres('jose pena'))->toBe(['José'])
        ->and($nombres('PEÑA'))->toBe(['José'])
        ->and($nombres('angel munoz'))->toBe(['ÁNGEL'])
        ->and($nombres('López'))->toBe(['Beto'])
        ->and($nombres('lo-pez'))->toBe([]);
});

test('el inventario y el catálogo de equipos se encuentran sin acentos', function () {
    $marca = Marca::obtenerOCrear('MOTOROLA');
    $d = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Moto Edición 30', 'clave' => Dispositivo::claveDe('MOTOROLA', 'Moto Edición 30')]);
    $articulo = ArticuloInventario::create(['marca_id' => $marca->id, 'categoria' => 'accesorio', 'modelo' => 'Cámara trasera',
        'precio_venta' => 1000, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0]);
    $articulo->guardarCompatibilidades($d->id, []);

    $ids = fn (string $texto) => collect($this->actingAs(User::factory()->create())->get(route('panel.inventario', ['buscar' => $texto, 'clasificacion' => 'accesorios']))
        ->viewData('page')['props']['articulos']['data'])->pluck('id')->all();

    expect(Dispositivo::query()->buscar('edicion')->pluck('id')->all())->toBe([$d->id])
        ->and($ids('camara'))->toBe([$articulo->id])
        ->and($ids('CAMARA TRASERA'))->toBe([$articulo->id]);
});
