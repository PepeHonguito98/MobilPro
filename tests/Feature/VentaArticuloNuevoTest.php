<?php

/**
 * V1: un artículo que está en el local pero nunca se cargó se crea desde «Nueva venta», con las unidades que hay, y se
 * vende en el momento sin pasar por Inventario.
 */

use App\Models\ArticuloInventario;
use App\Models\InventarioMovimiento;
use App\Models\Venta;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico');
});

function vanComo($u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function vanCrear($u, array $datos = []): mixed
{
    return vanComo($u)->postJson(route('panel.ventas.articulo_nuevo'), $datos + [
        'categoria' => 'accesorio', 'nombre' => 'Cargador 20W tipo C', 'precio_venta' => '15000', 'stock' => 3, 'stock_minimo' => 0, 'en_camino' => 0,
    ]);
}

test('el vendedor crea el artículo con sus unidades y lo vende en la misma venta', function () {
    $r = vanCrear($this->vendedor)->assertOk()->assertJson(['stock' => 3, 'precio' => '15000.00']);
    $articulo = ArticuloInventario::findOrFail($r->json('id'));

    expect(InventarioMovimiento::query()->where('inventariable_id', $articulo->id)->sole()->observaciones)->toBe('Carga inicial de stock');

    vanComo($this->vendedor)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $articulo->id, 'cantidad' => 1]], 'descuento' => '0',
        'pagos' => [['medio' => 'efectivo', 'importe' => '15000.00']],
    ])->assertSessionHasNoErrors();

    expect(Venta::query()->count())->toBe(1)->and($articulo->fresh()->stock)->toBe(2);
});

test('sin unidades no se crea, y quien no vende no crea artículos desde la venta', function () {
    vanCrear($this->vendedor, ['stock' => 0])->assertUnprocessable()->assertJsonValidationErrors('stock');
    vanCrear($this->tecnico)->assertForbidden();

    expect(ArticuloInventario::query()->count())->toBe(0);
});
