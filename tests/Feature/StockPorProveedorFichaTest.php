<?php

/**
 * Stock por proveedor desde la ficha del artículo: se escribe cuántas unidades hay de cada proveedor y el total es la suma.
 * Cada renglón que cambia es un ajuste de ese proveedor en el historial. Sin proveedores, el total se edita como siempre.
 */

use App\Models\ArticuloInventario;
use App\Models\InventarioMovimiento;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Inventario\Stock;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->provA = Proveedor::create(['nombre' => 'PROV A']);
    $this->provB = Proveedor::create(['nombre' => 'PROV B']);
    $this->funda = ArticuloInventario::create(['categoria' => 'accesorio', 'modelo' => 'Funda', 'precio_venta' => 1000, 'stock' => 0, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
    $this->funda->proveedores()->attach($this->provA->id, ['preferido' => true]);
    $this->funda->proveedores()->attach($this->provB->id, ['preferido' => false]);
    Stock::mover($this->funda, 4, 'ingreso_mercaderia', null, $this->user, 'Compra', proveedor: $this->provA->id);
    Stock::mover($this->funda, 2, 'ingreso_mercaderia', null, $this->user, 'Compra', proveedor: $this->provB->id);
});

function spfDatos(array $cambios = []): array
{
    return array_merge([
        'categoria' => 'accesorio', 'nombre' => 'Funda', 'precio_venta' => 1000, 'stock' => 6, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true,
        'dispositivos' => [],
        'proveedores' => [
            ['proveedor_id' => test()->provA->id, 'preferido' => true],
            ['proveedor_id' => test()->provB->id, 'preferido' => false],
        ],
    ], $cambios);
}

/** [proveedor => cantidad] de los renglones con unidades. */
function spfRenglones(): array
{
    return DB::table('stock_proveedor')->where('articulo_inventario_id', test()->funda->id)->where('cantidad', '>', 0)->get()
        ->mapWithKeys(fn ($r) => [$r->proveedor_id === null ? 'sin' : DB::table('proveedores')->where('id', $r->proveedor_id)->value('nombre') => (int) $r->cantidad])
        ->sortKeys()->all();
}

test('la ficha trae el stock de cada proveedor y «Sin proveedor»', function () {
    $filas = $this->actingAs($this->user)->get(route('panel.inventario.edit', $this->funda))->assertOk()
        ->viewData('page')['props']['articulo']['stock_proveedores'];

    expect($filas)->toBe([
        ['proveedor_id' => $this->provA->id, 'nombre' => 'PROV A', 'cantidad' => 4],
        ['proveedor_id' => $this->provB->id, 'nombre' => 'PROV B', 'cantidad' => 2],
        ['proveedor_id' => null, 'nombre' => 'Sin proveedor', 'cantidad' => 0],
    ]);
});

test('cambiar el stock de un proveedor ajusta solo ese renglón y el total es la suma', function () {
    $movimientos = InventarioMovimiento::count();
    $this->actingAs($this->user)->put(route('panel.inventario.update', $this->funda), spfDatos([
        // El «stock» que llega se ignora: manda la suma de los renglones.
        'stock' => 999,
        'stock_proveedores' => [
            ['proveedor_id' => $this->provA->id, 'cantidad' => 1],
            ['proveedor_id' => $this->provB->id, 'cantidad' => 5],
            ['proveedor_id' => null, 'cantidad' => 2],
        ],
    ]))->assertSessionHasNoErrors();

    expect($this->funda->fresh()->stock)->toBe(8)
        ->and(spfRenglones())->toBe(['PROV A' => 1, 'PROV B' => 5, 'sin' => 2])
        // Un ajuste por renglón que cambió, con su proveedor.
        ->and(InventarioMovimiento::count() - $movimientos)->toBe(3)
        ->and(DB::table('inventario_movimiento_proveedores')->whereIn('movimiento_id', InventarioMovimiento::query()->where('tipo', 'ajuste_manual')->pluck('id'))
            ->orderBy('cantidad')->pluck('cantidad', 'proveedor_id')->all())
        ->toBe([$this->provA->id => -3, null => 2, $this->provB->id => 3])
        ->and(Stock::diferencias())->toBe([]);
});

test('pasar unidades de un proveedor a otro no cambia el total', function () {
    $this->actingAs($this->user)->put(route('panel.inventario.update', $this->funda), spfDatos(['stock_proveedores' => [
        ['proveedor_id' => $this->provA->id, 'cantidad' => 3],
        ['proveedor_id' => $this->provB->id, 'cantidad' => 3],
        ['proveedor_id' => null, 'cantidad' => 0],
    ]]))->assertSessionHasNoErrors();

    expect($this->funda->fresh()->stock)->toBe(6)->and(spfRenglones())->toBe(['PROV A' => 3, 'PROV B' => 3]);
});

test('no se aceptan cantidades negativas ni un proveedor repetido', function () {
    $this->actingAs($this->user)->put(route('panel.inventario.update', $this->funda), spfDatos(['stock_proveedores' => [
        ['proveedor_id' => $this->provA->id, 'cantidad' => -1],
    ]]))->assertSessionHasErrors('stock_proveedores.0.cantidad');
    $this->actingAs($this->user)->put(route('panel.inventario.update', $this->funda), spfDatos(['stock_proveedores' => [
        ['proveedor_id' => $this->provA->id, 'cantidad' => 1],
        ['proveedor_id' => $this->provA->id, 'cantidad' => 2],
    ]]))->assertSessionHasErrors('stock_proveedores');

    expect($this->funda->fresh()->stock)->toBe(6)->and(spfRenglones())->toBe(['PROV A' => 4, 'PROV B' => 2]);
});

test('sin renglones por proveedor, el total se edita como siempre', function () {
    $this->actingAs($this->user)->put(route('panel.inventario.update', $this->funda), spfDatos(['stock' => 10]))->assertSessionHasNoErrors();

    expect($this->funda->fresh()->stock)->toBe(10)
        ->and(array_sum(spfRenglones()))->toBe(10)
        ->and(Stock::diferencias())->toBe([]);
});
