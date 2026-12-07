<?php

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Support\Inventario\NombreArticulo;

/** Crea un artículo compatible con los modelos dados (y códigos técnicos opcionales). */
function articuloCompatible(array $modelos, array $datos = [], string $marca = 'SAMSUNG', array $codigos = []): ArticuloInventario
{
    $m = Marca::obtenerOCrear($marca);
    $articulo = ArticuloInventario::create(array_merge([
        'marca' => $marca, 'modelo' => implode('/', $modelos), 'precio_venta' => 1000,
        'stock' => 5, 'stock_minimo' => 1, 'en_camino' => 0, 'activo' => true,
    ], $datos));

    foreach ($modelos as $modelo) {
        $d = Dispositivo::deMarcaYModelo($m->id, $modelo)
            ?? Dispositivo::create(['marca_id' => $m->id, 'modelo' => $modelo]);
        foreach ($codigos[$modelo] ?? [] as $codigo) {
            $d->codigos()->create(['codigo' => $codigo]);
        }
        $articulo->dispositivos()->attach($d->id);
    }

    return $articulo->load(['dispositivos.codigos', 'proveedores']);
}

function modelos(array $nombre): array
{
    return array_column($nombre['compatibles'], 'modelo');
}

test('sin búsqueda ordena las compatibilidades de forma natural (A13 / A23 / A100)', function () {
    $n = NombreArticulo::para(articuloCompatible(['A100', 'A23', 'A13']));

    expect(modelos($n))->toBe(['A13', 'A23', 'A100'])
        ->and($n['hay_busqueda'])->toBeFalse()
        ->and(array_column($n['compatibles'], 'coincide'))->toBe([false, false, false]);
});

test('buscando A13 lo deja primero y A23 queda como no coincidente', function () {
    $n = NombreArticulo::para(articuloCompatible(['A13', 'A23']), 'a13');

    expect(modelos($n))->toBe(['A13', 'A23'])
        ->and($n['compatibles'][0]['coincide'])->toBeTrue()
        ->and($n['compatibles'][1]['coincide'])->toBeFalse()
        ->and($n['hay_busqueda'])->toBeTrue();
});

test('buscando A23 lo reordena primero: A23 / A13', function () {
    $n = NombreArticulo::para(articuloCompatible(['A13', 'A23']), 'A23');

    expect(modelos($n))->toBe(['A23', 'A13'])
        ->and(array_column($n['compatibles'], 'coincide'))->toBe([true, false]);
});

test('buscando un código técnico identifica el dispositivo sin mostrar el código', function () {
    $a = articuloCompatible(['A13', 'A23'], codigos: ['A23' => ['SM-A235F']]);
    $n = NombreArticulo::para($a, 'sm-a235');

    expect(modelos($n))->toBe(['A23', 'A13'])
        ->and($n['compatibles'][0]['coincide'])->toBeTrue()
        ->and(json_encode($n))->not->toContain('SM-A235F');
});

test('con marco, calidad y color distinto de negro se informan; negro queda vacío', function () {
    $azul = NombreArticulo::para(articuloCompatible(['A13'], ['con_marco' => true, 'color' => 'azul', 'calidad' => 'OLED']));
    $negro = NombreArticulo::para(articuloCompatible(['A23'], ['color' => 'Negro']));

    expect($azul['con_marco'])->toBeTrue()
        ->and($azul['color'])->toBe('Azul')
        ->and($azul['calidad'])->toBe('OLED')
        ->and($negro['con_marco'])->toBeFalse()
        ->and($negro['color'])->toBeNull();
});

test('solo muestra el proveedor marcado como preferido', function () {
    $a = articuloCompatible(['A13']);
    $sally = Proveedor::create(['nombre' => 'SALLY']);
    $david = Proveedor::create(['nombre' => 'DAVID']);

    $a->proveedores()->attach($david->id, ['coste_usdt' => 13.20, 'preferido' => false]);
    expect(NombreArticulo::para($a->load('proveedores'))['proveedor'])->toBeNull();

    $a->proveedores()->attach($sally->id, ['coste_usdt' => 12.50, 'preferido' => true]);
    expect(NombreArticulo::para($a->load('proveedores'))['proveedor'])->toBe('SALLY');
});

test('no repite la marca cuando el modelo ya la incluye (IPHONE 8)', function () {
    $n = NombreArticulo::para(articuloCompatible(['IPHONE 8'], marca: 'IPHONE'));

    expect($n['mostrar_marca'])->toBeFalse();
});

test('sin compatibilidades usa el nombre interno original', function () {
    $a = ArticuloInventario::create([
        'marca' => 'HONOR', 'modelo' => 'X8B/200 LITE', 'precio_venta' => 1,
        'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0,
    ])->load(['dispositivos.codigos', 'proveedores']);

    $n = NombreArticulo::para($a, 'x8b');

    expect($n['compatibles'])->toBe([])
        ->and($n['modelo_original'])->toBe('X8B/200 LITE');
});
