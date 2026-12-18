<?php

/**
 * Un producto con varios proveedores en una sola fila: proveedor elegido en la ficha (de él sale el costo) y unión de
 * productos repetidos (inventario:unir), que deja la copia inactiva sin borrarla.
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Inventario\Recuentos;
use App\Support\Inventario\Stock;
use App\Support\Inventario\UnirArticulos;
use App\Support\Proveedores\CostosProveedor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    ipComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'USDT', 'nombre' => 'Tether', 'valor' => '1000'])->assertSessionHasNoErrors();
    $this->china = Proveedor::create(['nombre' => 'CHINA', 'activo' => true, 'moneda' => 'USDT']);
    $this->china->gastos()->create(['nombre' => 'Envío', 'porcentaje' => '10', 'orden' => 0]);
    $this->crown = Proveedor::updateOrCreate(['nombre' => 'CROWN'], ['activo' => true, 'moneda' => 'USDT']);
    $this->queda = ipArticulo(['A22'], ['precio_venta' => 18000, 'stock' => 8, 'stock_minimo' => 1]);
    $this->queda->proveedores()->attach($this->crown->id, ['preferido' => true]);
    $this->copia = ipArticulo(['A22', 'A22s'], ['precio_venta' => 19500, 'stock' => 5, 'stock_minimo' => 3, 'en_camino' => 40]);
    $this->copia->proveedores()->attach($this->china->id, ['coste_usdt' => '20', 'preferido' => true]);
});

function ipComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** @param list<string> $modelos el primero es el principal */
function ipArticulo(array $modelos, array $datos = []): ArticuloInventario
{
    $marca = Marca::obtenerOCrear('SAMSUNG');
    $ids = array_map(fn (string $m) => Dispositivo::firstOrCreate(['marca_id' => $marca->id, 'modelo' => $m])->id, $modelos);
    $a = ArticuloInventario::create($datos + ['categoria' => 'modulo', 'marca_id' => $marca->id, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
    $a->guardarCompatibilidades($ids[0], $ids);

    return $a->fresh();
}

test('la ficha muestra el costo de cada proveedor, y elegir otro cambia el costo del producto', function () {
    $this->queda->proveedores()->updateExistingPivot($this->crown->id, ['coste_usdt' => '15']);
    $this->queda->proveedores()->attach($this->china->id, ['coste_usdt' => '20', 'preferido' => false]);

    ipComo($this->admin)->get(route('panel.inventario'))->assertInertia(fn ($p) => $p
        ->where('articulos.data.0.costo', '15000.00')
        ->where('articulos.data.0.detalle.proveedores.0.nombre', 'CROWN')
        ->where('articulos.data.0.detalle.proveedores.1.costo', ['moneda' => 'USDT', 'precio' => '20.00', 'pesos' => '22000.00']));

    ipComo($this->admin)->from(route('panel.inventario'))->put(route('panel.inventario.proveedor', $this->queda), ['proveedor_id' => $this->china->id])
        ->assertRedirect(route('panel.inventario'))->assertSessionHasNoErrors();

    expect(DB::table('articulo_proveedor')->where('articulo_inventario_id', $this->queda->id)->where('preferido', true)->pluck('proveedor_id')->all())->toBe([$this->china->id])
        ->and(CostosProveedor::actuales([$this->queda->id])[$this->queda->id])->toBe('22000.00')
        ->and(DB::table('actividades')->where('accion', 'proveedor_elegido')->count())->toBe(1);
});

test('solo se elige un proveedor que el producto ya tiene', function () {
    ipComo($this->admin)->put(route('panel.inventario.proveedor', $this->queda), ['proveedor_id' => $this->china->id])->assertSessionHasErrors('proveedor_id');

    expect($this->queda->fresh()->proveedores->sole()->id)->toBe($this->crown->id);
});

test('sin permiso no se elige proveedor, y sin permiso de costos el costo no se envía', function () {
    $vendedor = e17Usuario('vendedor');

    ipComo($vendedor)->put(route('panel.inventario.proveedor', $this->copia), ['proveedor_id' => $this->china->id])->assertForbidden();
    ipComo($vendedor)->get(route('panel.inventario'))->assertOk()
        ->assertInertia(fn ($p) => $p->has('articulos.data.1.detalle.proveedores.0.nombre')->missing('articulos.data.1.detalle.proveedores.0.costo'));
});

test('los inactivos no figuran en la lista ni en las cantidades; se ven con su filtro', function () {
    $this->copia->update(['activo' => false]);

    ipComo($this->admin)->get(route('panel.inventario'))->assertInertia(fn ($p) => $p
        ->has('articulos.data', 1)->where('articulos.data.0.id', $this->queda->id)->where('clasificaciones.0.cantidad', 1));
    ipComo($this->admin)->get(route('panel.inventario', ['estado' => 'inactivo']))->assertInertia(fn ($p) => $p
        ->has('articulos.data', 1)->where('articulos.data.0.id', $this->copia->id));
});

test('unir pasa stock, en camino, proveedores y modelos, y deja la copia inactiva', function () {
    $this->artisan('inventario:unir', ['queda' => $this->queda->id, 'copia' => $this->copia->id, '--precio' => '19500'])->assertSuccessful();

    $q = $this->queda->fresh();
    $c = $this->copia->fresh();
    expect($q->only(['stock', 'stock_minimo', 'en_camino', 'activo', 'precio_venta']))
        ->toBe(['stock' => 13, 'stock_minimo' => 3, 'en_camino' => 40, 'activo' => true, 'precio_venta' => '19500.00'])
        ->and($c->only(['stock', 'en_camino', 'activo']))->toBe(['stock' => 0, 'en_camino' => 0, 'activo' => false])
        ->and($q->dispositivos->pluck('modelo')->sort()->values()->all())->toBe(['A22', 'A22s'])
        ->and($q->dispositivos->where('pivot.principal', true)->pluck('modelo')->all())->toBe(['A22'])
        // Queda elegido el que tiene costo cargado.
        ->and($q->proveedores->mapWithKeys(fn ($p) => [$p->nombre => (bool) $p->pivot->preferido])->all())->toEqual(['CROWN' => false, 'CHINA' => true])
        ->and(CostosProveedor::actuales([$q->id])[$q->id])->toBe('22000.00')
        ->and(InventarioMovimiento::query()->where('observaciones', 'like', '%mismo producto%')->orderBy('id')->pluck('cantidad', 'inventariable_id')->all())->toBe([$c->id => -5, $q->id => 5])
        ->and(Stock::diferencias())->toBe([]);
});

test('la simulación no cambia nada', function () {
    $antes = [DB::table('articulos_inventario')->get(), DB::table('articulo_proveedor')->get(), DB::table('articulo_dispositivo')->get(), InventarioMovimiento::query()->count()];

    $this->artisan('inventario:unir', ['queda' => $this->queda->id, 'copia' => $this->copia->id, '--precio' => '18000', '--dry-run' => true])
        ->expectsOutputToContain('stock 13 · en camino 40')->assertSuccessful();

    expect([DB::table('articulos_inventario')->get(), DB::table('articulo_proveedor')->get(), DB::table('articulo_dispositivo')->get(), InventarioMovimiento::query()->count()])->toEqual($antes);
});

test('no une si algo lo impide, y no cambia nada', function (Closure $preparar, ?string $precio, string $motivo) {
    $preparar($this);

    expect(fn () => UnirArticulos::unir($this->queda->fresh(), $this->copia->fresh(), $precio))->toThrow(ValidationException::class, $motivo)
        ->and($this->copia->fresh()->stock)->toBe(5)
        ->and($this->queda->fresh()->stock)->toBe(8);
})->with([
    'distinto precio sin indicar cuál' => [fn ($t) => null, null, 'distinto precio'],
    'precio inválido' => [fn ($t) => null, 'abc', 'Precio inválido'],
    'distinta calidad' => [fn ($t) => $t->copia->update(['calidad' => 'OLED']), '18000', 'No son el mismo producto'],
    'sin modelos en común' => [fn ($t) => $t->copia->guardarCompatibilidades(null, [ipArticulo(['A99'])->dispositivos->first()->id]), '18000', 'ningún modelo'],
    'copia inactiva' => [fn ($t) => $t->copia->update(['activo' => false]), '18000', 'activos'],
    'recuento abierto' => [fn ($t) => Recuentos::abrir(Recuentos::GENERAL, $t->admin), '18000', 'recuento'],
    'orden sin terminar' => [fn ($t) => DB::table('orden_repuestos')->insert(['orden_id' => e17Orden($t->admin)->id, 'articulo_inventario_id' => $t->copia->id,
        'descripcion' => 'Módulo', 'cantidad' => 1, 'estado' => 'usado', 'user_id' => $t->admin->id]), '18000', 'orden sin terminar'],
]);
