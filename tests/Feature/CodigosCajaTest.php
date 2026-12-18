<?php

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\User;
use App\Support\Inventario\Cajas\AsignadorCodigos;
use App\Support\Inventario\Cajas\CodigoCaja;
use App\Support\Inventario\Cajas\EtiquetasCajas;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->samsung = Marca::obtenerOCrear('SAMSUNG');
    $this->motorola = Marca::obtenerOCrear('MOTOROLA');
    $this->a10 = Dispositivo::create(['marca_id' => $this->samsung->id, 'modelo' => 'A10']);
    $this->a02 = Dispositivo::create(['marca_id' => $this->samsung->id, 'modelo' => 'A02']);
    $this->a01 = Dispositivo::create(['marca_id' => $this->samsung->id, 'modelo' => 'A01']);
    $this->g20 = Dispositivo::create(['marca_id' => $this->motorola->id, 'modelo' => 'G20']);
});

/** Módulo con su modelo principal. */
function moduloCaja(Dispositivo $principal, array $datos = []): ArticuloInventario
{
    $articulo = ArticuloInventario::create($datos + [
        'marca_id' => $principal->marca_id, 'precio_venta' => 1000, 'stock' => 5, 'stock_minimo' => 0, 'en_camino' => 0,
        'activo' => true, 'con_marco' => false, 'calidad' => null,
    ]);
    $articulo->guardarCompatibilidades($principal->id, []);

    return $articulo;
}

test('el sufijo dice la calidad y el marco', function () {
    expect(CodigoCaja::sufijo(null, false))->toBe('')
        ->and(CodigoCaja::sufijo(null, true))->toBe('M')
        ->and(CodigoCaja::sufijo('OLED', true))->toBe('OM')
        ->and(CodigoCaja::sufijo('INCELL', false))->toBe('I')
        ->and(CodigoCaja::sufijo('ORIGINAL', true))->toBe('GM')
        ->and(CodigoCaja::formato('SAM', 1, 'OM'))->toBe('SAM-001/OM')
        ->and(CodigoCaja::valido('SAM-001/OM'))->toBeTrue()
        ->and(CodigoCaja::valido('SAM-1'))->toBeFalse();
});

test('numera por marca y por modelo en orden natural, y las variantes comparten el número', function () {
    $a10 = moduloCaja($this->a10);
    $a01 = moduloCaja($this->a01);
    $a01Marco = moduloCaja($this->a01, ['con_marco' => true]);
    $a01OledMarco = moduloCaja($this->a01, ['con_marco' => true, 'calidad' => 'OLED']);
    $a02 = moduloCaja($this->a02, ['calidad' => 'INCELL']);
    $g20 = moduloCaja($this->g20);

    AsignadorCodigos::numerarTodo();

    expect($a01->fresh()->codigo_caja)->toBe('SAM-001')
        ->and($a01Marco->fresh()->codigo_caja)->toBe('SAM-001/M')
        ->and($a01OledMarco->fresh()->codigo_caja)->toBe('SAM-001/OM')
        ->and($a02->fresh()->codigo_caja)->toBe('SAM-002/I')
        ->and($a10->fresh()->codigo_caja)->toBe('SAM-003')
        ->and($g20->fresh()->codigo_caja)->toBe('MOT-001');
});

test('el mismo modelo y variante con otro color lleva un agregado para no repetirse', function () {
    moduloCaja($this->a01);
    $blanco = moduloCaja($this->a01, ['color' => 'Blanco']);

    AsignadorCodigos::numerarTodo();

    expect($blanco->fresh()->codigo_caja)->toBe('SAM-001-BLA');
});

test('sin modelo principal o sin stock activo no se numera solo', function () {
    $sinModelo = ArticuloInventario::create(['marca_id' => $this->samsung->id, 'precio_venta' => 1, 'stock' => 3, 'stock_minimo' => 0, 'en_camino' => 0]);
    $inactivo = moduloCaja($this->a01, ['activo' => false]);

    $r = AsignadorCodigos::numerarTodo();

    expect($sinModelo->fresh()->codigo_caja)->toBeNull()
        ->and($inactivo->fresh()->codigo_caja)->toBeNull()
        ->and(array_column($r['sin_modelo'], 'id'))->toBe([$sinModelo->id]);
});

test('antes de numerar el inventario, un alta no toma número; después reusa el del modelo o toma el siguiente', function () {
    $datos = fn (Dispositivo $d, array $c = []) => $c + [
        'marca_id' => $d->marca_id, 'dispositivo_principal_id' => $d->id, 'precio_venta' => 1000, 'stock' => 4,
        'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true, 'con_marco' => false, 'calidad' => '', 'codigo_caja' => '',
    ];

    $this->actingAs($this->user)->post(route('panel.inventario.store'), $datos($this->a10))->assertSessionHasNoErrors();
    expect(ArticuloInventario::sole()->codigo_caja)->toBeNull();

    AsignadorCodigos::numerarTodo(); // A10 → SAM-001

    $this->actingAs($this->user)->post(route('panel.inventario.store'), $datos($this->a10, ['calidad' => 'OLED', 'con_marco' => true]))->assertSessionHasNoErrors();
    $this->actingAs($this->user)->post(route('panel.inventario.store'), $datos($this->a01))->assertSessionHasNoErrors();

    expect(ArticuloInventario::orderBy('id')->pluck('codigo_caja')->all())->toBe(['SAM-001', 'SAM-001/OM', 'SAM-002']);
});

test('el número de una marca no se reusa aunque se borre el código', function () {
    $a01 = moduloCaja($this->a01);
    AsignadorCodigos::numerarTodo(); // SAM-001
    $a01->forceFill(['codigo_caja' => null, 'activo' => false])->save();

    $a02 = moduloCaja($this->a02);
    AsignadorCodigos::asignar($a02);

    expect($a02->fresh()->codigo_caja)->toBe('SAM-002');
});

test('el formulario acepta un código a mano válido y rechaza uno repetido o mal escrito', function () {
    $uno = moduloCaja($this->a01);
    $otro = moduloCaja($this->a02);
    AsignadorCodigos::numerarTodo();

    $datos = fn (string $codigo) => [
        'marca_id' => $this->samsung->id, 'dispositivo_principal_id' => $this->a02->id, 'precio_venta' => 1000, 'stock' => 5,
        'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true, 'con_marco' => false, 'calidad' => '', 'codigo_caja' => $codigo,
        'dispositivos' => [], 'proveedores' => [],
    ];

    $this->actingAs($this->user)->put(route('panel.inventario.update', $otro), $datos('SAM-001'))->assertSessionHasErrors('codigo_caja');
    $this->actingAs($this->user)->put(route('panel.inventario.update', $otro), $datos('sam 1'))->assertSessionHasErrors('codigo_caja');
    $this->actingAs($this->user)->put(route('panel.inventario.update', $otro), $datos('sam-040/m'))->assertSessionHasNoErrors();

    expect($otro->fresh()->codigo_caja)->toBe('SAM-040/M')
        ->and($uno->fresh()->codigo_caja)->toBe('SAM-001');
});

test('las cajas: más de 3 unidades ocupan una cada 10; los chicos comparten hasta 3 códigos y 10 unidades', function () {
    $fila = fn (string $codigo, int $stock) => ['codigo' => $codigo, 'nombre' => $codigo, 'marca' => 'SAMSUNG', 'stock' => $stock];

    $cajas = EtiquetasCajas::agrupar([
        $fila('SAM-001', 25),
        $fila('SAM-002', 2), $fila('SAM-002/M', 1), $fila('SAM-003', 3), $fila('SAM-004', 3),
        $fila('SAM-005', 0),
        $fila('SAM-006', 3), $fila('SAM-007', 3), $fila('SAM-008', 3), $fila('SAM-009', 2),
        $fila('SAM-010', 4),
        ['codigo' => 'MOT-001', 'nombre' => 'x', 'marca' => 'MOTOROLA', 'stock' => 1],
    ]);

    $resumen = array_map(fn ($c) => [array_column($c['codigos'], 'codigo'), $c['numero'], $c['total']], $cajas);

    expect($resumen)->toBe([
        [['SAM-001'], 1, 3], [['SAM-001'], 2, 3], [['SAM-001'], 3, 3],
        [['SAM-002', 'SAM-002/M', 'SAM-003'], 1, 1],
        [['SAM-004', 'SAM-006', 'SAM-007'], 1, 1],
        [['SAM-008', 'SAM-009'], 1, 1],
        [['SAM-010'], 1, 1],
        [['MOT-001'], 1, 1],
    ])->and(array_column($cajas[2]['codigos'], 'unidades'))->toBe([5]);

    foreach ($cajas as $c) {
        expect(count($c['codigos']))->toBeLessThanOrEqual(3)
            ->and(array_sum(array_column($c['codigos'], 'unidades')))->toBeLessThanOrEqual(10);
    }
});

test('la página de etiquetas arma las cajas con el stock y filtra por marca', function () {
    moduloCaja($this->a01, ['stock' => 12]);
    moduloCaja($this->g20, ['stock' => 2]);
    AsignadorCodigos::numerarTodo();

    $this->actingAs($this->user)->get(route('panel.inventario.etiquetas', ['marca' => 'SAMSUNG']))
        ->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Inventario/Etiquetas')
            ->has('cajas', 2)
            ->where('cajas.0.codigos.0.codigo', 'SAM-001')
            ->where('cajas.1.total', 2));
});

test('el listado muestra el código de caja y lo encuentra al buscarlo', function () {
    moduloCaja($this->a01);
    moduloCaja($this->a02);
    AsignadorCodigos::numerarTodo();

    $this->actingAs($this->user)->get(route('panel.inventario', ['buscar' => 'sam-002']))
        ->assertInertia(fn (Assert $p) => $p->has('articulos.data', 1)->where('articulos.data.0.codigo_caja', 'SAM-002'));
});

test('sin «inventario.editar» no se abren las etiquetas ni su buscador', function () {
    $this->sinRolImplicito();

    $this->actingAs(e17Usuario('tecnico'))->get(route('panel.inventario.etiquetas'))->assertForbidden();
    $this->actingAs(e17Usuario('tecnico'))->getJson(route('panel.inventario.etiquetas.buscar', ['q' => 'sam']))->assertForbidden();
});

test('el buscador de «Elegir artículos» encuentra por código y por modelo, con o sin stock, y no trae inactivos ni sin código', function () {
    $a01 = moduloCaja($this->a01);
    $a02 = moduloCaja($this->a02);
    AsignadorCodigos::numerarTodo();
    $sinStock = moduloCaja($this->a10, ['stock' => 0, 'codigo_caja' => 'SAM-010']);
    moduloCaja($this->a10, ['activo' => false, 'codigo_caja' => 'SAM-011']);
    moduloCaja($this->a10, ['calidad' => 'OLED']);

    $this->actingAs($this->user)->getJson(route('panel.inventario.etiquetas.buscar', ['q' => 'sam-00']))
        ->assertOk()->assertJsonCount(2)
        ->assertJsonPath('0.id', $a01->id)->assertJsonPath('0.codigo', 'SAM-001')->assertJsonPath('1.codigo', 'SAM-002');

    $this->actingAs($this->user)->getJson(route('panel.inventario.etiquetas.buscar', ['q' => 'a10']))
        ->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $sinStock->id)->assertJsonPath('0.stock', 0);

    $this->actingAs($this->user)->getJson(route('panel.inventario.etiquetas.buscar', ['q' => 'samsung a02']))
        ->assertJsonCount(1)->assertJsonPath('0.id', $a02->id);

    $this->actingAs($this->user)->getJson(route('panel.inventario.etiquetas.buscar', ['q' => 's']))->assertJsonCount(0);
});

test('«Imprimir etiqueta» de la ficha abre la página con ese artículo; sin código no hay preselección', function () {
    $a01 = moduloCaja($this->a01, ['stock' => 23]);
    AsignadorCodigos::numerarTodo();
    $sinCodigo = moduloCaja($this->a10, ['stock' => 0]);

    $this->actingAs($this->user)->get(route('panel.inventario.etiquetas', ['articulo' => $a01->id]))
        ->assertInertia(fn (Assert $p) => $p->where('preseleccion.id', $a01->id)->where('preseleccion.codigo', 'SAM-001')->where('preseleccion.stock', 23));

    $this->actingAs($this->user)->get(route('panel.inventario.etiquetas', ['articulo' => $sinCodigo->id]))
        ->assertInertia(fn (Assert $p) => $p->where('preseleccion', null));
});

test('el comando con --dry-run informa y no guarda nada', function () {
    moduloCaja($this->a01);

    $this->artisan('inventario:codigos-caja', ['--dry-run' => true])->assertSuccessful();

    expect(ArticuloInventario::whereNotNull('codigo_caja')->count())->toBe(0)
        ->and(Marca::whereNotNull('prefijo_caja')->count())->toBe(0);

    $this->artisan('inventario:codigos-caja', ['--prefijo' => ['SAMSUNG:SG']])->assertSuccessful();

    expect(ArticuloInventario::sole()->codigo_caja)->toBe('SG-001');
});
