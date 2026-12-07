<?php

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $samsung = $this->samsung = Marca::obtenerOCrear('SAMSUNG');
    $this->a13 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A13']);
    $this->a23 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A23']);
    $this->sally = Proveedor::create(['nombre' => 'SALLY']);
    $this->david = Proveedor::create(['nombre' => 'DAVID']);
});

/** Lo que envía el formulario: marca y modelo principal del catálogo (por id), sin texto libre. */
function datosArticulo(array $cambios = []): array
{
    return array_merge([
        'marca_id' => Marca::where('nombre', 'SAMSUNG')->value('id'),
        'dispositivo_principal_id' => Dispositivo::where('modelo', 'A13')->value('id'),
        'descripcion' => null,
        'precio_venta' => 25000, 'stock' => 7, 'stock_minimo' => 2, 'en_camino' => 3,
        'activo' => true, 'con_marco' => true, 'color' => 'Azul', 'calidad' => 'OLED',
        'dispositivos' => [], 'proveedores' => [],
    ], $cambios);
}

/** Artículo "migrado": con su texto original y el A13 como principal. */
function articuloMigrado(): ArticuloInventario
{
    $articulo = ArticuloInventario::create(collect(datosArticulo())->only([
        'marca_id', 'descripcion', 'precio_venta', 'stock', 'stock_minimo', 'en_camino', 'activo', 'con_marco', 'color', 'calidad',
    ])->all() + ['marca' => 'SAMSUNG', 'modelo' => 'A13/A23 C/M']);
    $articulo->guardarCompatibilidades(Dispositivo::where('modelo', 'A13')->value('id'), []);

    return $articulo;
}

test('un invitado no puede crear artículos', function () {
    $this->get(route('panel.inventario.create'))->assertRedirect(route('login'));
});

test('muestra el formulario de alta y de edición', function () {
    $this->actingAs($this->user)->get(route('panel.inventario.create'))
        ->assertInertia(fn (Assert $p) => $p->component('Inventario/Form')->where('articulo', null)
            ->where('calidades', ['ORIGINAL', 'OLED', 'INCELL']));
});

test('crea un artículo con compatibilidades y varios proveedores con costes USDT independientes', function () {
    $this->actingAs($this->user)->post(route('panel.inventario.store'), datosArticulo([
        'dispositivos' => [$this->a23->id],
        'proveedores' => [
            ['proveedor_id' => $this->sally->id, 'coste_usdt' => 12.50, 'referencia' => 'S-1', 'preferido' => true],
            ['proveedor_id' => $this->david->id, 'coste_usdt' => 13.20, 'preferido' => false],
        ],
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $articulo = ArticuloInventario::with(['dispositivos', 'proveedores'])->sole();

    expect($articulo->dispositivos->pluck('modelo')->sort()->values()->all())->toBe(['A13', 'A23'])
        ->and($articulo->dispositivos->firstWhere('modelo', 'A13')->pivot->principal)->toBeTruthy()
        ->and($articulo->dispositivos->firstWhere('modelo', 'A23')->pivot->principal)->toBeFalsy()
        ->and($articulo->marca_id)->toBe($this->samsung->id)
        // Sin texto libre: marca y modelo salen de las relaciones.
        ->and($articulo->marca)->toBeNull()
        ->and($articulo->modelo)->toBeNull()
        ->and($articulo->con_marco)->toBeTrue()
        ->and($articulo->color)->toBe('Azul')
        ->and($articulo->calidad)->toBe('OLED');

    $costes = $articulo->proveedores->mapWithKeys(fn ($p) => [$p->nombre => (float) $p->pivot->coste_usdt]);
    expect($costes->all())->toEqual(['SALLY' => 12.5, 'DAVID' => 13.2])
        ->and($articulo->proveedores->firstWhere('nombre', 'SALLY')->pivot->preferido)->toBeTruthy();
});

test('el color negro se guarda vacío', function () {
    $this->actingAs($this->user)->post(route('panel.inventario.store'), datosArticulo(['color' => 'negro']));

    expect(ArticuloInventario::sole()->color)->toBeNull();
});

test('editar cambia compatibilidades y proveedores sin perder precio, stock ni unidades en camino', function () {
    $articulo = articuloMigrado();
    $articulo->proveedores()->attach($this->sally->id, ['coste_usdt' => 10, 'preferido' => true]);

    $this->actingAs($this->user)->put(route('panel.inventario.update', $articulo), datosArticulo([
        'con_marco' => false,
        'dispositivos' => [$this->a23->id],
        'proveedores' => [['proveedor_id' => $this->david->id, 'coste_usdt' => 11.90, 'preferido' => true]],
    ]))->assertRedirect('/panel/inventario')->assertSessionHasNoErrors(); // sin "volver": listado sin filtros

    $articulo->refresh()->load(['dispositivos', 'proveedores']);

    expect($articulo->dispositivos->pluck('modelo')->sort()->values()->all())->toBe(['A13', 'A23'])
        ->and($articulo->proveedores->pluck('nombre')->all())->toBe(['DAVID'])
        ->and((float) $articulo->proveedores->first()->pivot->coste_usdt)->toBe(11.9)
        ->and($articulo->con_marco)->toBeFalse()
        ->and((float) $articulo->precio_venta)->toBe(25000.0)
        ->and($articulo->stock)->toBe(7)
        ->and($articulo->stock_minimo)->toBe(2)
        ->and($articulo->en_camino)->toBe(3);
});

test('rechaza compatibilidades repetidas, proveedores repetidos y más de un preferido', function () {
    $this->actingAs($this->user)->post(route('panel.inventario.store'), datosArticulo([
        'dispositivos' => [$this->a13->id, $this->a13->id],
    ]))->assertSessionHasErrors('dispositivos.0');

    $this->actingAs($this->user)->post(route('panel.inventario.store'), datosArticulo([
        'proveedores' => [
            ['proveedor_id' => $this->sally->id, 'preferido' => false],
            ['proveedor_id' => $this->sally->id, 'preferido' => false],
        ],
    ]))->assertSessionHasErrors('proveedores.0.proveedor_id');

    $this->actingAs($this->user)->post(route('panel.inventario.store'), datosArticulo([
        'proveedores' => [
            ['proveedor_id' => $this->sally->id, 'preferido' => true],
            ['proveedor_id' => $this->david->id, 'preferido' => true],
        ],
    ]))->assertSessionHasErrors('proveedores');

    expect(ArticuloInventario::count())->toBe(0);
});

test('solo admite las calidades ORIGINAL, OLED e INCELL', function () {
    foreach (['ITECNICO', 'CROWN', 'AMOLED'] as $calidad) {
        $this->actingAs($this->user)->post(route('panel.inventario.store'), datosArticulo(['calidad' => $calidad]))
            ->assertSessionHasErrors('calidad');
    }

    expect(ArticuloInventario::count())->toBe(0);
});

// --- Volver al listado con cartel de éxito ------------------------------------------

test('al guardar vuelve al listado de donde vino, con sus filtros, y describe el cambio', function () {
    $articulo = articuloMigrado();
    $volver = '/panel/inventario?buscar=a13&marca=SAMSUNG&page=2';

    // El formulario de edición recibe la URL de vuelta.
    $this->actingAs($this->user)->get(route('panel.inventario.edit', ['articulo' => $articulo, 'volver' => $volver]))
        ->assertInertia(fn (Assert $p) => $p->component('Inventario/Form')->where('volver', $volver));

    $this->actingAs($this->user)->put(route('panel.inventario.update', $articulo), datosArticulo([
        'stock' => 9,
        'precio_venta' => 35600,
        'dispositivos' => [$this->a23->id],
        'volver' => $volver,
    ]))
        ->assertRedirect($volver)
        ->assertSessionHas('success', '«SAMSUNG A13 / A23 OLED C/M Azul» actualizado: precio $ 25.000,00 → $ 35.600,00 · stock 7 → 9 · compatibilidades +1');
});

test('si no se cambió nada lo avisa', function () {
    $articulo = articuloMigrado();

    $this->actingAs($this->user)->put(route('panel.inventario.update', $articulo), datosArticulo())
        ->assertSessionHas('success', '«SAMSUNG A13 OLED C/M Azul»: no había cambios para guardar.');
});

test('crear también vuelve al listado de origen', function () {
    $this->actingAs($this->user)->post(route('panel.inventario.store'), datosArticulo(['volver' => '/panel/inventario?estado=bajo']))
        ->assertRedirect('/panel/inventario?estado=bajo')
        ->assertSessionHas('success', '«SAMSUNG A13 OLED C/M Azul» creado.');
});

test('no permite usar "volver" para mandar al usuario a otro sitio', function (string $volver) {
    $articulo = articuloMigrado();

    $this->actingAs($this->user)->put(route('panel.inventario.update', $articulo), datosArticulo(['volver' => $volver]))
        ->assertRedirect('/panel/inventario');
})->with([
    'https://sitio-malicioso.example/panel/inventario',
    '//sitio-malicioso.example/panel/inventario',
    '/panel/usuarios',
    '/panel/inventario/../usuarios',
    '/panel/inventario
X: y',
]);
