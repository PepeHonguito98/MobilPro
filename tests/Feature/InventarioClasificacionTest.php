<?php

/**
 * Mejoras de inventario: clasificación comercial (Repuestos · Equipos · Insumos · Accesorios ·
 * Otros), artículos con nombre propio, navegación por marca de los equipos, paginación con
 * filtros conservados y proveedores paginados. SQLite en memoria, por las rutas reales.
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Support\Inventario\ClasificacionInventario;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
});

function icComo($u)
{
    auth()->forgetGuards();

    return test()->actingAs($u);
}

function icArticulo(string $categoria = 'modulo', array $mas = []): ArticuloInventario
{
    return ArticuloInventario::create($mas + ['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 20000, 'stock' => 5, 'activo' => true, 'categoria' => $categoria]);
}

function icEquipo(string $marca, string $modelo): EquipoVenta
{
    $d = Dispositivo::create(['marca_id' => Marca::obtenerOCrear($marca)->id, 'modelo' => $modelo]);

    return EquipoVenta::create(['dispositivo_id' => $d->id]);
}

test('las cinco categorías de siempre son Repuestos y la correspondencia no cambia datos', function () {
    foreach (['modulo', 'glass', 'bateria', 'subplaca', 'tapa', 'refaccionado'] as $c) {
        expect(ArticuloInventario::clasificacionDe($c))->toBe('repuestos');
    }
    expect(ArticuloInventario::clasificacionDe(null))->toBe('repuestos')
        ->and(ArticuloInventario::clasificacionDe('insumo'))->toBe('insumos')
        ->and(ArticuloInventario::clasificacionDe('accesorio'))->toBe('accesorios')
        ->and(ArticuloInventario::clasificacionDe('otro'))->toBe('otros');

    icArticulo('modulo');
    icArticulo('glass');
    icArticulo('insumo', ['marca' => null, 'modelo' => 'Alcohol isopropílico']);
    icEquipo('APPLE', 'iPhone 13');

    $antes = ArticuloInventario::query()->orderBy('id')->get()->toArray();
    $resumen = collect(ClasificacionInventario::resumen())->pluck('cantidad', 'clave')->all();

    expect($resumen)->toBe(['repuestos' => 2, 'equipos' => 1, 'insumos' => 1, 'accesorios' => 0, 'otros' => 0])
        ->and(collect(ClasificacionInventario::resumen())->pluck('clave')->all())->toBe(ClasificacionInventario::ORDEN)
        ->and(ArticuloInventario::query()->orderBy('id')->get()->toArray())->toBe($antes);
});

test('el listado muestra Repuestos por defecto y filtra por clasificación con sus cantidades', function () {
    icArticulo('modulo');
    icArticulo('tapa');
    icArticulo('accesorio', ['marca' => null, 'modelo' => 'Cable USB-C']);

    icComo($this->programador)->get(route('panel.inventario'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Inventario/Index')
            ->where('filtros.clasificacion', 'repuestos')
            ->has('articulos.data', 2)
            ->has('categorias', 6)
            ->has('clasificaciones', 5)
            ->where('clasificaciones.0.clave', 'repuestos')->where('clasificaciones.0.cantidad', 2)
            ->where('clasificaciones.3.clave', 'accesorios')->where('clasificaciones.3.cantidad', 1));

    icComo($this->programador)->get(route('panel.inventario', ['clasificacion' => 'accesorios']))
        ->assertInertia(fn (Assert $p) => $p->where('filtros.clasificacion', 'accesorios')
            ->has('articulos.data', 1)
            ->where('articulos.data.0.categoria', 'accesorio')
            ->where('articulos.data.0.nombre.texto', 'Cable USB-C')
            ->where('categorias', ['accesorio' => 'Accesorios']));

    // Una subcategoría manda sobre la clasificación (glass → Repuestos); una desconocida = Repuestos.
    icComo($this->programador)->get(route('panel.inventario', ['clasificacion' => 'otros', 'categoria' => 'tapa']))
        ->assertInertia(fn (Assert $p) => $p->where('filtros.clasificacion', 'repuestos')->has('articulos.data', 1));
    icComo($this->programador)->get(route('panel.inventario', ['clasificacion' => 'x']))
        ->assertInertia(fn (Assert $p) => $p->where('filtros.clasificacion', 'repuestos')->has('articulos.data', 2));
});

test('insumos, accesorios y otros se crean con nombre propio, sin marca ni modelo obligatorios', function () {
    $datos = ['precio_venta' => 1500, 'stock' => 3, 'stock_minimo' => 1, 'en_camino' => 0, 'activo' => true, 'con_marco' => false,
        'dispositivos' => [], 'proveedores' => []];

    icComo($this->programador)->post(route('panel.inventario.store'), $datos + ['categoria' => 'insumo'])->assertSessionHasErrors('nombre');
    icComo($this->programador)->post(route('panel.inventario.store'), $datos + ['categoria' => 'insumo', 'nombre' => '  Flux en jeringa  '])
        ->assertSessionHasNoErrors();

    $insumo = ArticuloInventario::query()->where('categoria', 'insumo')->sole();
    expect($insumo->modelo)->toBe('Flux en jeringa')->and($insumo->marca_id)->toBeNull();

    // Editar: el nombre cambia, la categoría se conserva si no se manda.
    icComo($this->programador)->get(route('panel.inventario.edit', $insumo))
        ->assertInertia(fn (Assert $p) => $p->where('articulo.nombre', 'Flux en jeringa')->where('categorias_libres', ['insumo', 'accesorio', 'otro']));
    icComo($this->programador)->put(route('panel.inventario.update', $insumo), $datos + ['nombre' => 'Flux 10 cc'])->assertSessionHasNoErrors();
    expect($insumo->fresh()->modelo)->toBe('Flux 10 cc')->and($insumo->fresh()->categoria)->toBe('insumo');

    // Los repuestos siguen exigiendo marca y modelo principal.
    icComo($this->programador)->post(route('panel.inventario.store'), $datos + ['categoria' => 'bateria', 'nombre' => 'Algo'])
        ->assertSessionHasErrors(['marca_id', 'dispositivo_principal_id']);
});

test('editar un repuesto no toca su texto original aunque llegue un nombre', function () {
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $a13 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A13']);
    $modulo = icArticulo('modulo');

    icComo($this->programador)->put(route('panel.inventario.update', $modulo), [
        'marca_id' => $samsung->id, 'dispositivo_principal_id' => $a13->id, 'nombre' => 'Otro texto',
        'precio_venta' => 20000, 'stock' => 5, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true, 'con_marco' => false,
        'dispositivos' => [], 'proveedores' => [],
    ])->assertSessionHasNoErrors();

    expect($modulo->fresh()->modelo)->toBe('A13')->and((float) $modulo->fresh()->precio_venta)->toBe(20000.0)->and($modulo->fresh()->stock)->toBe(5);
});

test('equipos: marcas con cantidades, filtro por marca, búsqueda y páginas dentro de la marca', function () {
    foreach (range(1, 12) as $i) {
        icEquipo('SAMSUNG', "Galaxy A{$i}");
    }
    icEquipo('APPLE', 'iPhone 13');
    icEquipo('APPLE', 'iPhone 14');
    $samsung = Marca::query()->where('nombre', 'SAMSUNG')->sole();

    icComo($this->programador)->get(route('panel.equipos.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Equipos/Index')
            ->where('marcas', [
                ['id' => Marca::query()->where('nombre', 'APPLE')->value('id'), 'nombre' => 'APPLE', 'cantidad' => 2],
                ['id' => $samsung->id, 'nombre' => 'SAMSUNG', 'cantidad' => 12],
            ])
            ->where('clasificaciones.1.clave', 'equipos')->where('clasificaciones.1.cantidad', 14));

    icComo($this->programador)->get(route('panel.equipos.index', ['marca' => $samsung->id, 'por_pagina' => 10, 'page' => 2]))
        ->assertInertia(fn (Assert $p) => $p->where('filtros.marca', (string) $samsung->id)
            ->where('equipos.total', 12)->where('equipos.current_page', 2)->has('equipos.data', 2));

    // Búsqueda dentro de la marca: «A1» en SAMSUNG (A1, A10, A11, A12); nada de APPLE.
    icComo($this->programador)->get(route('panel.equipos.index', ['marca' => $samsung->id, 'buscar' => 'a1']))
        ->assertInertia(fn (Assert $p) => $p->where('equipos.total', 4));
});

test('la paginación del inventario conserva búsqueda y filtros en los enlaces de página', function () {
    foreach (range(1, 15) as $i) {
        icArticulo('glass', ['modelo' => "A{$i}"]);
    }
    icArticulo('modulo');

    icComo($this->programador)->get(route('panel.inventario', ['categoria' => 'glass', 'buscar' => 'a', 'por_pagina' => 10, 'page' => 2]))
        ->assertInertia(fn (Assert $p) => $p->where('articulos.total', 15)->where('articulos.current_page', 2)->has('articulos.data', 5)
            ->where('articulos.prev_page_url', fn ($url) => str_contains($url, 'categoria=glass') && str_contains($url, 'buscar=a') && str_contains($url, 'page=1')));
});

test('proveedores: paginados, con búsqueda por nombre', function () {
    $previos = Proveedor::query()->count();
    foreach (range(1, 12) as $i) {
        Proveedor::create(['nombre' => sprintf('Proveedor %02d', $i), 'activo' => true]);
    }
    Proveedor::create(['nombre' => 'Repuestos Centro', 'activo' => false]);

    icComo($this->programador)->get(route('panel.proveedores.index', ['por_pagina' => 10]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Proveedores/Index')
            ->where('proveedores.total', $previos + 13)->has('proveedores.data', 10)->where('filtros.por_pagina', 10));
    icComo($this->programador)->get(route('panel.proveedores.index', ['buscar' => 'repuestos centro']))
        ->assertInertia(fn (Assert $p) => $p->where('proveedores.total', 1)->where('proveedores.data.0.activo', false));
});
