<?php

/**
 * Stock, precios y costos por proveedor (etapa 1): un mismo artículo con renglones de stock por proveedor.
 */

use App\Models\ArticuloInventario;
use App\Models\InventarioMovimiento;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Esquema\StockProveedores;
use App\Support\Inventario\Stock;
use App\Support\Inventario\ValoresArticulo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->crown = Proveedor::create(['nombre' => 'PROV A']);
    $this->itec = Proveedor::create(['nombre' => 'PROV B']);
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 15000, 'stock' => 0, 'activo' => true, 'calidad' => 'INCELL']);
    $this->modulo->proveedores()->attach($this->crown->id, ['preferido' => true, 'precio_venta' => 15000]);
    $this->modulo->proveedores()->attach($this->itec->id, ['preferido' => false, 'precio_venta' => 18000]);
});

/** Stock por renglón: ['PROV A' => 5, 'PROV B' => 3, 'sin' => 2] (sin los vacíos). */
function spRenglones(ArticuloInventario $a): array
{
    $nombres = DB::table('proveedores')->pluck('nombre', 'id');

    return DB::table('stock_proveedor')->where('articulo_inventario_id', $a->id)->where('cantidad', '>', 0)->orderBy('id')->get()
        ->mapWithKeys(fn ($r) => [$r->proveedor_id === null ? 'sin' : $nombres[$r->proveedor_id] => (int) $r->cantidad])->all();
}

/** La suma de los renglones es el total en todos los artículos. */
function spCuadra(): void
{
    foreach (ArticuloInventario::all() as $a) {
        expect((int) DB::table('stock_proveedor')->where('articulo_inventario_id', $a->id)->sum('cantidad'))->toBe((int) $a->stock, "artículo {$a->id}");
    }
    expect(Stock::diferencias())->toBe([]);
}

function spCargar(): void
{
    $u = test()->user;
    Stock::mover(test()->modulo, 5, 'ingreso_mercaderia', null, $u, 'Compra', proveedor: test()->crown->id);
    Stock::mover(test()->modulo, 3, 'ingreso_mercaderia', null, $u, 'Compra', proveedor: test()->itec->id);
    Stock::mover(test()->modulo, 2, 'ajuste_manual', null, $u, 'Ajuste', proveedor: null);
}

test('cada ingreso va al renglón de su proveedor y el total es la suma', function () {
    spCargar();

    expect($this->modulo->fresh()->stock)->toBe(10)
        ->and(spRenglones($this->modulo))->toBe(['PROV A' => 5, 'PROV B' => 3, 'sin' => 2]);
    // Cada movimiento deja su reparto.
    expect(DB::table('inventario_movimiento_proveedores')->count())->toBe(3);
    spCuadra();
});

test('sin elegir, se descuenta del preferido, después de «Sin proveedor» y después de los demás', function () {
    spCargar();
    $mov = Stock::mover($this->modulo, -6, 'venta', null, $this->user, 'Venta');

    expect(spRenglones($this->modulo))->toBe(['PROV B' => 3, 'sin' => 1])
        ->and(DB::table('inventario_movimiento_proveedores')->where('movimiento_id', $mov->id)->orderBy('id')->pluck('cantidad', 'proveedor_id')->all())
        ->toBe([$this->crown->id => -5, '' => -1]);

    Stock::mover($this->modulo, -3, 'venta', null, $this->user, 'Venta');
    expect(spRenglones($this->modulo))->toBe(['PROV B' => 1]);
    spCuadra();
});

test('con un proveedor elegido sale solo de ese renglón, y si no alcanza lo dice', function () {
    spCargar();
    Stock::mover($this->modulo, -2, 'venta', null, $this->user, 'Venta', proveedor: $this->itec->id);
    expect(spRenglones($this->modulo))->toBe(['PROV A' => 5, 'PROV B' => 1, 'sin' => 2]);

    expect(fn () => Stock::mover($this->modulo, -2, 'venta', null, $this->user, 'Venta', 'lineas.0', $this->itec->id))
        ->toThrow(ValidationException::class, 'de PROV B: hay 1 y se necesitan 2');
    expect($this->modulo->fresh()->stock)->toBe(8);
    spCuadra();
});

test('deshacer vuelve a los mismos renglones, también en partes, sin pasarse', function () {
    spCargar();
    $venta = Stock::mover($this->modulo, -6, 'venta', null, $this->user, 'Venta'); // CROWN -5, sin -1
    // Mientras tanto se compra más de CROWN: no cambia a dónde vuelve lo vendido.
    Stock::mover($this->modulo, 1, 'ingreso_mercaderia', null, $this->user, 'Compra', proveedor: $this->crown->id);

    Stock::mover($this->modulo, 4, 'devolucion_venta', null, $this->user, 'Devolución', deshace: [$venta]);
    expect(spRenglones($this->modulo))->toBe(['PROV A' => 5, 'PROV B' => 3, 'sin' => 1]);

    Stock::mover($this->modulo, 2, 'anulacion_venta', null, $this->user, 'Anulación', deshace: [$venta]);
    expect(spRenglones($this->modulo))->toBe(['PROV A' => 6, 'PROV B' => 3, 'sin' => 2]);

    // Ya se deshizo todo: lo que se devuelva de más va al preferido.
    Stock::mover($this->modulo, 1, 'devolucion_venta', null, $this->user, 'Devolución', deshace: [$venta]);
    expect(spRenglones($this->modulo))->toBe(['PROV A' => 7, 'PROV B' => 3, 'sin' => 2]);
    spCuadra();
});

test('revertir un ingreso saca las unidades del proveedor por el que entraron', function () {
    spCargar();
    $compra = InventarioMovimiento::query()->where('tipo', 'ingreso_mercaderia')->where('cantidad', 3)->sole(); // ITECNICO
    Stock::mover($this->modulo, -3, 'reversion_compra', null, $this->user, 'Reversión', deshace: [$compra]);

    expect(spRenglones($this->modulo))->toBe(['PROV A' => 5, 'sin' => 2]);
    spCuadra();
});

test('un artículo con stock de antes del cambio toma lo no repartido como del preferido', function () {
    $viejo = ArticuloInventario::create(['marca' => 'MOTOROLA', 'modelo' => 'G20', 'precio_venta' => 20000, 'stock' => 0, 'activo' => true, 'calidad' => 'OLED']);
    $viejo->proveedores()->attach($this->itec->id, ['preferido' => true]);
    // Stock cargado antes de la migración: está en el total pero no en los renglones.
    DB::table('articulos_inventario')->where('id', $viejo->id)->update(['stock' => 4]);

    Stock::mover($viejo->fresh(), -1, 'venta', null, $this->user, 'Venta');

    expect(spRenglones($viejo))->toBe(['PROV B' => 3]);
    spCuadra();
});

test('el cambio de stock desde el formulario también se reparte', function () {
    spCargar();
    $this->modulo->update(['stock' => 4]); // −6: preferido, «Sin proveedor», los demás
    expect(spRenglones($this->modulo))->toBe(['PROV B' => 3, 'sin' => 1]);

    $this->modulo->update(['stock' => 7]); // +3 al preferido
    expect(spRenglones($this->modulo))->toBe(['PROV A' => 3, 'PROV B' => 3, 'sin' => 1]);
    spCuadra();
});

test('pasar stock de un proveedor a otro: una salida y una entrada, el total no cambia', function () {
    spCargar();
    $otro = Proveedor::create(['nombre' => 'NUEVO']);
    ValoresArticulo::pasarStock($this->modulo, null, $otro->id, 2, 'Eran de NUEVO', $this->user);

    expect($this->modulo->fresh()->stock)->toBe(10)
        ->and(spRenglones($this->modulo))->toBe(['PROV A' => 5, 'PROV B' => 3, 'NUEVO' => 2])
        ->and(InventarioMovimiento::where('tipo', 'cambio_proveedor')->pluck('cantidad')->all())->toBe([-2, 2])
        // El proveedor nuevo queda vinculado al artículo.
        ->and($this->modulo->fresh()->proveedores->pluck('nombre')->sort()->values()->all())->toBe(['NUEVO', 'PROV A', 'PROV B']);

    expect(fn () => ValoresArticulo::pasarStock($this->modulo, $this->itec->id, $this->crown->id, 4, 'x', $this->user))
        ->toThrow(ValidationException::class);
    expect(fn () => ValoresArticulo::pasarStock($this->modulo, $this->itec->id, $this->crown->id, 1, ' ', $this->user))
        ->toThrow(ValidationException::class, 'motivo');
    spCuadra();
});

test('el precio del artículo es el del preferido: elegir otro trae su precio, y cambiar uno cambia el otro', function () {
    ValoresArticulo::elegirProveedor($this->modulo, $this->itec->id, $this->user);
    expect($this->modulo->fresh()->precio_venta)->toBe('18000.00');

    // Precio del preferido = precio del artículo; el de otro proveedor no lo toca.
    ValoresArticulo::precioProveedor($this->modulo, $this->itec->id, '19000', $this->user);
    ValoresArticulo::precioProveedor($this->modulo, $this->crown->id, '14000', $this->user);
    expect($this->modulo->fresh()->precio_venta)->toBe('19000.00');

    // Cambiar el precio del artículo lo guarda en el preferido.
    ValoresArticulo::precio($this->modulo, '19500', $this->user);
    expect(DB::table('articulo_proveedor')->where('proveedor_id', $this->itec->id)->value('precio_venta'))->toEqual('19500.00')
        ->and(DB::table('articulo_proveedor')->where('proveedor_id', $this->crown->id)->value('precio_venta'))->toEqual('14000.00');
});

test('el reparto inicial: simulado no guarda; real reparte al principal o a «Sin proveedor», y repetirlo no cambia nada', function () {
    $conCrown = ArticuloInventario::create(['marca' => 'MOTOROLA', 'modelo' => 'G20', 'precio_venta' => 20000, 'stock' => 0, 'activo' => true, 'calidad' => 'OLED']);
    $conCrown->proveedores()->attach($this->crown->id, ['preferido' => false]); // único proveedor: es el principal
    $sinNadie = ArticuloInventario::create(['marca' => 'XIAOMI', 'modelo' => 'Note 8', 'precio_venta' => 9000, 'stock' => 0, 'activo' => true, 'calidad' => 'OLED']);
    // Stock anterior al cambio (sin renglones).
    DB::table('articulos_inventario')->whereIn('id', [$conCrown->id, $sinNadie->id])->update(['stock' => 4]);

    $this->artisan('inventario:stock-proveedores', ['--dry-run' => true])->assertSuccessful();
    expect(DB::table('stock_proveedor')->count())->toBe(0);

    $this->artisan('inventario:stock-proveedores')->assertSuccessful();
    expect(spRenglones($conCrown))->toBe(['PROV A' => 4])
        ->and(spRenglones($sinNadie))->toBe(['sin' => 4])
        // El precio del artículo queda como precio del proveedor principal.
        ->and(DB::table('articulo_proveedor')->where('articulo_inventario_id', $conCrown->id)->value('precio_venta'))->toEqual('20000.00');
    spCuadra();

    $this->artisan('inventario:stock-proveedores')->assertSuccessful();
    expect(DB::table('stock_proveedor')->count())->toBe(2);
});

test('en una base sin la migración, el stock funciona como antes (un solo total)', function () {
    Schema::drop('inventario_movimiento_proveedores');
    Schema::drop('stock_proveedor');
    StockProveedores::olvidar();
    try {
        Stock::mover($this->modulo, 3, 'ingreso_mercaderia', null, $this->user, 'Compra', proveedor: $this->itec->id);
        Stock::mover($this->modulo, -1, 'venta', null, $this->user, 'Venta');
        $this->modulo->update(['stock' => 5]);

        expect($this->modulo->fresh()->stock)->toBe(5)->and(Stock::diferencias())->toBe([]);
    } finally {
        StockProveedores::olvidar();
    }
});
