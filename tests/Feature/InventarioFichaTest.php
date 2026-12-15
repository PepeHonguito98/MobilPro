<?php

/**
 * Listado de inventario: datos de la ficha de consulta rápida (modal que se abre
 * al tocar el nombre). Es solo lectura: abrirla no cambia ningún dato.
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\DispositivoCodigo;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
});

function dispositivoFicha(string $marca, string $modelo, array $codigos = []): Dispositivo
{
    $m = Marca::obtenerOCrear($marca);
    $d = Dispositivo::create(['marca_id' => $m->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe($marca, $modelo)]);
    foreach ($codigos as $c) {
        DispositivoCodigo::forceCreate(['dispositivo_id' => $d->id, 'codigo' => $c, 'tipo' => 'tecnico']);
    }

    return $d;
}

test('cada fila trae la ficha completa: compatibles con sus códigos, proveedores y descripción', function () {
    $a13 = dispositivoFicha('SAMSUNG', 'Galaxy A13', ['SM-A135M', 'SM-A135F']);
    $a23 = dispositivoFicha('SAMSUNG', 'Galaxy A23', ['SM-A235M']);
    DispositivoCodigo::forceCreate(['dispositivo_id' => $a23->id, 'codigo' => 'a23', 'tipo' => 'codename']);
    $g10 = dispositivoFicha('MOTOROLA', 'moto g10');

    $articulo = ArticuloInventario::create([
        'marca_id' => $a13->marca_id, 'codigo' => 'MOD-001', 'descripcion' => "Compatibles: A13 / A23\nRevisar flex",
        'precio_venta' => 25000, 'stock' => 4, 'stock_minimo' => 2, 'en_camino' => 1,
        'con_marco' => true, 'color' => 'Azul', 'calidad' => 'OLED',
    ]);
    $articulo->guardarCompatibilidades($a13->id, [$a23->id, $g10->id]);
    $sally = Proveedor::create(['nombre' => 'SALLY']);
    $david = Proveedor::create(['nombre' => 'DAVID']);
    $articulo->proveedores()->attach($david->id, ['preferido' => false, 'referencia' => 'D-77', 'observaciones' => 'Solo por encargo']);
    $articulo->proveedores()->attach($sally->id, ['preferido' => true]);

    $this->actingAs($this->user)->get(route('panel.inventario'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('articulos.data.0.detalle.codigo', 'MOD-001')
            ->where('articulos.data.0.detalle.descripcion', "Compatibles: A13 / A23\nRevisar flex")
            // Mismo orden que el nombre: principal primero. Solo códigos técnicos, ordenados.
            ->where('articulos.data.0.detalle.compatibles', [
                ['id' => $a13->id, 'marca' => 'SAMSUNG', 'modelo' => 'Galaxy A13', 'principal' => true, 'codigos' => ['SM-A135F', 'SM-A135M']],
                ['id' => $a23->id, 'marca' => 'SAMSUNG', 'modelo' => 'Galaxy A23', 'principal' => false, 'codigos' => ['SM-A235M']],
                ['id' => $g10->id, 'marca' => 'MOTOROLA', 'modelo' => 'moto g10', 'principal' => false, 'codigos' => []],
            ])
            // Todos los proveedores (el preferido primero), no solo el preferido.
            ->where('articulos.data.0.detalle.proveedores', [
                ['id' => $sally->id, 'nombre' => 'SALLY', 'preferido' => true, 'referencia' => null, 'observaciones' => null, 'costo' => null],
                ['id' => $david->id, 'nombre' => 'DAVID', 'preferido' => false, 'referencia' => 'D-77', 'observaciones' => 'Solo por encargo', 'costo' => null],
            ])
            // El nombre sigue mostrando solo el preferido.
            ->where('articulos.data.0.proveedor', 'SALLY')
            ->where('articulos.data.0.precio', 25000)
            ->where('articulos.data.0.stock', 4)
            ->where('articulos.data.0.stock_minimo', 2)
            ->where('articulos.data.0.en_camino', 1)
            // La columna "Modelos técnicos" mantiene todos los códigos.
            ->where('articulos.data.0.codigos_tecnicos', ['SM-A135F', 'SM-A135M', 'SM-A235M']));
});

test('un artículo sin compatibilidades ni proveedores trae la ficha vacía, sin datos inventados', function () {
    $marca = Marca::obtenerOCrear('TCL');
    ArticuloInventario::create([
        'marca_id' => $marca->id, 'marca' => 'TCL', 'modelo' => '505', 'precio_venta' => 1000,
        'stock' => 0, 'stock_minimo' => 0, 'en_camino' => 0,
    ]);

    $this->actingAs($this->user)->get(route('panel.inventario'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('articulos.data.0.detalle', ['codigo' => null, 'descripcion' => null, 'compatibles' => [], 'proveedores' => []]));
});

test('ver el listado (y la ficha) no modifica el artículo', function () {
    $a13 = dispositivoFicha('SAMSUNG', 'Galaxy A13', ['SM-A135F']);
    $articulo = ArticuloInventario::create([
        'marca_id' => $a13->marca_id, 'descripcion' => 'Original', 'precio_venta' => 1500,
        'stock' => 3, 'stock_minimo' => 1, 'en_camino' => 2,
    ]);
    $articulo->guardarCompatibilidades($a13->id, []);
    $antes = $articulo->fresh()->only(['descripcion', 'precio_venta', 'stock', 'stock_minimo', 'en_camino', 'updated_at']);

    $this->actingAs($this->user)->get(route('panel.inventario', ['buscar' => 'A135']))->assertOk();
    $this->actingAs($this->user)->get(route('panel.inventario.edit', $articulo))->assertOk(); // "Editar" de la ficha

    expect($articulo->fresh()->only(array_keys($antes)))->toEqual($antes);
});
