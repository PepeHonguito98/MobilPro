<?php

/**
 * Complemento de P01 — categorías del inventario, línea «Otro» en ventas y proveedor del repuesto.
 * SQLite en memoria, por las rutas reales.
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\MedioPago;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\Proveedor;
use App\Models\Venta;
use App\Models\VentaDetalle;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->medio = MedioPago::claves()[0];
});

function pcComo($u)
{
    auth()->forgetGuards();

    return test()->actingAs($u);
}

function pcArticulo(string $categoria = 'modulo', int $stock = 5, array $mas = []): ArticuloInventario
{
    return ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 20000, 'stock' => $stock, 'activo' => true, 'categoria' => $categoria] + $mas);
}

function pcEnReparacion($quien): OrdenReparacion
{
    $o = e17Orden(test()->vendedor, ['autorizacion_previa_importe' => '50000', 'autorizacion_previa_detalle' => 'Cambio de batería']);
    pcComo($quien)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();

    return $o->fresh();
}

// ------------------------------------------------------------------ 1. Categorías del inventario

test('categorías: los artículos existentes quedan como módulos y se crean glass, baterías, subplacas y tapas en la misma tabla', function () {
    $viejo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 1, 'stock' => 1, 'activo' => true]);
    expect($viejo->fresh()->categoria)->toBe('modulo')
        ->and(array_keys(ArticuloInventario::CATEGORIAS))->toBe(['modulo', 'glass', 'bateria', 'subplaca', 'tapa', 'refaccionado', 'insumo', 'accesorio', 'otro']);

    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $a13 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A13']);
    $datos = ['marca_id' => $samsung->id, 'dispositivo_principal_id' => $a13->id, 'precio_venta' => 9000, 'stock' => 4, 'stock_minimo' => 1, 'en_camino' => 0,
        'activo' => true, 'con_marco' => false, 'dispositivos' => [], 'proveedores' => []];

    pcComo($this->programador)->post(route('panel.inventario.store'), $datos + ['categoria' => 'bateria'])->assertSessionHasNoErrors();
    pcComo($this->programador)->post(route('panel.inventario.store'), $datos + ['categoria' => 'cargador'])->assertSessionHasErrors('categoria');
    // Sin categoría (formulario viejo): módulo, como siempre.
    pcComo($this->programador)->post(route('panel.inventario.store'), $datos)->assertSessionHasNoErrors();

    expect(ArticuloInventario::query()->where('categoria', 'bateria')->count())->toBe(1)
        ->and(ArticuloInventario::query()->latest('id')->first()->categoria)->toBe('modulo');

    // Editar sin mandar la categoría no la cambia; mandarla sí (y el aviso la nombra).
    $bateria = ArticuloInventario::query()->where('categoria', 'bateria')->sole();
    pcComo($this->programador)->put(route('panel.inventario.update', $bateria), $datos + ['stock' => 9])->assertSessionHasNoErrors();
    expect($bateria->fresh()->categoria)->toBe('bateria');
    pcComo($this->programador)->put(route('panel.inventario.update', $bateria), $datos + ['categoria' => 'tapa'])
        ->assertSessionHas('success', fn ($m) => str_contains($m, 'categoría Baterías → Tapas'));
    expect($bateria->fresh()->categoria)->toBe('tapa');
});

test('categorías: el listado filtra por categoría y el formulario ofrece el selector', function () {
    pcArticulo('modulo');
    pcArticulo('glass');
    pcArticulo('glass');
    pcArticulo('subplaca');

    pcComo($this->programador)->get(route('panel.inventario', ['categoria' => 'glass']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Inventario/Index')->where('filtros.categoria', 'glass')
            ->has('articulos.data', 2)->where('articulos.data.0.categoria', 'glass')
            // Las subcategorías de Repuestos (la clasificación de glass).
            ->where('categorias', array_intersect_key(ArticuloInventario::CATEGORIAS, array_flip(ArticuloInventario::CLASIFICACIONES['repuestos']['categorias']))));
    // Categoría desconocida = todos los repuestos.
    pcComo($this->programador)->get(route('panel.inventario', ['categoria' => 'x']))
        ->assertInertia(fn (Assert $p) => $p->where('filtros.categoria', '')->has('articulos.data', 4));
    pcComo($this->programador)->get(route('panel.inventario.create'))
        ->assertInertia(fn (Assert $p) => $p->component('Inventario/Form')->where('categorias', ArticuloInventario::CATEGORIAS));
});

test('categorías: el buscador de productos filtra por categoría y la nombra', function () {
    pcArticulo('modulo');
    $b = pcArticulo('bateria');

    $todos = pcComo($this->programador)->getJson(route('panel.buscar.productos', ['q' => 'A13']))->assertOk()->json();
    expect(collect($todos)->pluck('categoria')->sort()->values()->all())->toBe(['Batería', 'Módulo']);
    $baterias = pcComo($this->programador)->getJson(route('panel.buscar.productos', ['q' => 'A13', 'categoria' => 'bateria']))->json();
    expect(collect($baterias)->pluck('id')->all())->toBe([$b->id]);
});

// ------------------------------------------------------------------ 2. «Otro» en ventas

test('venta «Otro»: se guarda la descripción, sin producto ni stock, y aparece en el historial, el detalle y el comprobante', function () {
    $articulo = pcArticulo('modulo', 3);

    pcComo($this->programador)->post(route('panel.ventas.store'), [
        'lineas' => [
            ['tipo' => 'articulo', 'id' => $articulo->id, 'cantidad' => 1],
            ['tipo' => 'otro', 'descripcion' => '  Funda   de silicona ', 'cantidad' => 2, 'precio' => '1500'],
            ['tipo' => 'otro', 'descripcion' => 'Instalación de app', 'cantidad' => 1, 'precio' => '800'],
        ],
        'pagos' => [['medio' => $this->medio, 'importe' => '23800']], 'descuento' => '0',
    ])->assertSessionHasNoErrors();

    $venta = Venta::query()->sole();
    $otros = VentaDetalle::query()->where('producto_tipo', 'otro')->orderBy('id')->get();
    expect((string) $venta->getRawOriginal('total'))->toStartWith('23800')
        ->and($otros)->toHaveCount(2)
        ->and($otros[0]->descripcion)->toBe('Funda de silicona')->and($otros[0]->producto_id)->toBeNull()
        ->and($otros[0]->cantidad)->toBe(2)->and((string) $otros[0]->getRawOriginal('subtotal'))->toStartWith('3000')
        ->and($otros[0]->costo_unitario)->toBeNull()->and($otros[0]->producto())->toBeNull()
        ->and($articulo->fresh()->stock)->toBe(2)
        // Solo el artículo del inventario movió stock (las líneas «Otro» no generan movimiento).
        ->and(InventarioMovimiento::query()->where('tipo', 'venta')->count())->toBe(1);

    pcComo($this->programador)->get(route('panel.ventas.index'))
        ->assertInertia(fn (Assert $p) => $p->where('ventas.data.0.resumen', fn ($r) => str_contains($r, '2 × Funda de silicona'))
            ->where('mas_vendidos', fn ($m) => collect($m)->every(fn ($x) => $x['tipo'] !== 'otro')));
    pcComo($this->programador)->get(route('panel.ventas.show', $venta))
        ->assertInertia(fn (Assert $p) => $p->where('venta.detalles', fn ($d) => collect($d)->contains(fn ($x) => $x['tipo'] === 'otro' && $x['descripcion'] === 'Instalación de app')));
    pcComo($this->programador)->get(route('panel.ventas.comprobante', $venta))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Ventas/Comprobante')->where('venta.numero', $venta->numero)
            ->where('venta.detalles', fn ($d) => collect($d)->pluck('descripcion')->contains('Funda de silicona')));
});

test('venta «Otro»: sin descripción o sin precio no se acepta, y se anula sin tocar el stock', function () {
    pcComo($this->programador)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'otro', 'descripcion' => '', 'cantidad' => 1, 'precio' => '100']],
        'pagos' => [['medio' => $this->medio, 'importe' => '100']], 'descuento' => '0',
    ])->assertSessionHasErrors('lineas.0.descripcion');
    pcComo($this->programador)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'otro', 'descripcion' => 'Funda', 'cantidad' => 1]],
        'pagos' => [], 'descuento' => '0',
    ])->assertSessionHasErrors('lineas.0');
    expect(Venta::query()->count())->toBe(0);

    pcComo($this->programador)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'otro', 'descripcion' => 'Funda', 'cantidad' => 1, 'precio' => '100']],
        'pagos' => [['medio' => $this->medio, 'importe' => '100']], 'descuento' => '0',
    ])->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => ! str_contains($m, 'stock'));
    $venta = Venta::query()->sole();
    pcComo($this->programador)->post(route('panel.ventas.anular', $venta), ['motivo' => 'Error', 'vuelve_al_stock' => true])->assertSessionHasNoErrors();
    expect($venta->fresh()->estado)->toBe('anulada')->and(InventarioMovimiento::query()->whereIn('tipo', ['venta', 'anulacion_venta'])->count())->toBe(0);
});

// ------------------------------------------------------------------ 3. Proveedor del repuesto

test('proveedor del repuesto: se guarda en los del inventario y en los externos, y es opcional', function () {
    $byte = Proveedor::create(['nombre' => 'BYTE']);
    $jm = Proveedor::create(['nombre' => 'JM']);
    $bateria = pcArticulo('bateria', 3);
    $o = pcEnReparacion($this->tecnico);

    pcComo($this->tecnico)->post(route('panel.ordenes.cerrar', $o), [
        'resultado' => 'ok', 'trabajo' => 'Cambio de batería',
        'repuestos' => [['articulo_inventario_id' => $bateria->id, 'cantidad' => 1, 'proveedor_id' => $byte->id]],
        'externos' => [
            ['descripcion' => 'Flex comprado afuera', 'costo' => '3500', 'cantidad' => 1, 'proveedor_id' => $jm->id],
            ['descripcion' => 'Tornillos', 'costo' => '0', 'cantidad' => 1],
        ],
    ])->assertSessionHasNoErrors();

    $r = OrdenRepuesto::query()->where('orden_id', $o->id)->get()->keyBy('descripcion');
    expect($r->firstWhere('articulo_inventario_id', $bateria->id)->proveedor_id)->toBe($byte->id)
        ->and($r['Flex comprado afuera']->proveedor_id)->toBe($jm->id)
        ->and($r['Tornillos']->proveedor_id)->toBeNull()
        ->and($bateria->fresh()->stock)->toBe(2);

    $props = null;
    pcComo($this->programador)->get(route('panel.ordenes.show', $o))->assertInertia(function (Assert $p) use (&$props) {
        $props = $p->toArray()['props']['orden'];
    });
    expect($props['proveedor_repuesto'])->toBeTrue()
        ->and(collect($props['repuestos'])->pluck('proveedor', 'descripcion')->all())->toMatchArray(['Flex comprado afuera' => 'JM', 'Tornillos' => null]);
});

test('proveedor del repuesto: uno inexistente se rechaza y el formulario avanzado también lo guarda', function () {
    $o = pcEnReparacion($this->tecnico);
    pcComo($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio',
        'externos' => [['descripcion' => 'Flex', 'costo' => '100', 'proveedor_id' => 999]]])
        ->assertSessionHasErrors('externos.0.proveedor_id');
    expect(OrdenRepuesto::query()->count())->toBe(0);

    $byte = Proveedor::create(['nombre' => 'BYTE']);
    pcComo($this->tecnico)->post(route('panel.ordenes.repuestos.store', $o), ['descripcion' => 'Pin de carga', 'cantidad' => 1, 'proveedor_id' => $byte->id])
        ->assertSessionHasNoErrors();
    pcComo($this->tecnico)->post(route('panel.ordenes.repuestos.store', $o), ['descripcion' => 'Pegamento', 'cantidad' => 1])->assertSessionHasNoErrors();
    expect(OrdenRepuesto::query()->pluck('proveedor_id', 'descripcion')->all())->toBe(['Pin de carga' => $byte->id, 'Pegamento' => null]);
});

test('proveedor rápido: busca por nombre y da de alta en el registro general sin duplicar', function () {
    // La migración ya trae ITECNICO y CROWN.
    $antes = Proveedor::query()->count();
    Proveedor::create(['nombre' => 'BYTE']);
    Proveedor::create(['nombre' => 'EL REPARADOR']);
    Proveedor::create(['nombre' => 'VIEJO', 'activo' => false]);

    $encontrados = pcComo($this->tecnico)->getJson(route('panel.proveedores.opciones', ['q' => 'repa']))->assertOk()->json();
    expect(collect($encontrados)->pluck('nombre')->all())->toBe(['EL REPARADOR']);
    $todos = collect(pcComo($this->tecnico)->getJson(route('panel.proveedores.opciones'))->json())->pluck('nombre');
    expect($todos->all())->toBe($todos->sort()->values()->all())->and($todos)->toContain('BYTE')->not->toContain('VIEJO');

    pcComo($this->tecnico)->postJson(route('panel.proveedores.rapido'), ['nombre' => '  mercado   libre '])->assertCreated()
        ->assertJson(['nombre' => 'MERCADO LIBRE', 'creado' => true]);
    pcComo($this->tecnico)->postJson(route('panel.proveedores.rapido'), ['nombre' => 'Mercado Libre'])->assertOk()->assertJson(['creado' => false]);
    pcComo($this->tecnico)->postJson(route('panel.proveedores.rapido'), ['nombre' => 'byte'])->assertOk()->assertJson(['nombre' => 'BYTE', 'creado' => false]);
    // Uno desactivado se reutiliza (no se duplica ni se reactiva solo).
    pcComo($this->tecnico)->postJson(route('panel.proveedores.rapido'), ['nombre' => 'viejo'])->assertOk()->assertJson(['creado' => false, 'activo' => false]);
    pcComo($this->tecnico)->postJson(route('panel.proveedores.rapido'), ['nombre' => '   '])->assertUnprocessable();

    expect(Proveedor::query()->count())->toBe($antes + 4)
        ->and(Proveedor::query()->where('nombre', 'MERCADO LIBRE')->count())->toBe(1);
});

test('proveedor rápido: sin permiso para trabajar órdenes no se usa', function () {
    $antes = Proveedor::query()->count();
    $sinNada = e17Usuario(null, ['name' => 'Sin rol']);
    pcComo($sinNada)->getJson(route('panel.proveedores.opciones'))->assertForbidden();
    pcComo($sinNada)->postJson(route('panel.proveedores.rapido'), ['nombre' => 'X'])->assertForbidden();
    expect(Proveedor::query()->count())->toBe($antes);
});
