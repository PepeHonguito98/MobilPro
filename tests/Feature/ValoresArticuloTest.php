<?php

/**
 * Precio de venta y costo desde el «Modo edición» de la tabla de inventario y desde el recuento (Socio y Programador,
 * «inventario.valores»). El costo se carga en la moneda del proveedor preferido (ej. USDT) o, si no tiene, en pesos.
 */

use App\Models\ArticuloInventario;
use App\Models\Proveedor;
use App\Models\RecuentoStock;
use App\Models\User;
use App\Support\Finanzas\Costos;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 30000, 'stock' => 2, 'activo' => true, 'categoria' => 'modulo']);
    $this->b = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A20', 'precio_venta' => 20000, 'stock' => 3, 'activo' => true, 'categoria' => 'modulo']);
});

function vaComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** CHINA en USDT (1 USDT = $1000) con un 10 % de gastos, preferido de $this->a a 20 USDT. */
function vaChina(User $admin, ArticuloInventario $a): Proveedor
{
    vaComo($admin)->post(route('panel.divisas.store'), ['codigo' => 'USDT', 'nombre' => 'Tether', 'valor' => '1000'])->assertSessionHasNoErrors();
    $p = Proveedor::create(['nombre' => 'CHINA', 'activo' => true, 'moneda' => 'USDT']);
    $p->gastos()->create(['nombre' => 'Envío', 'porcentaje' => '10', 'orden' => 0]);
    $p->articulos()->attach($a->id, ['coste_usdt' => '20', 'preferido' => true]);

    return $p;
}

test('modo edición: cambia el precio y el costo en pesos (sin proveedor en divisa va al historial)', function () {
    foreach ([$this->admin, e17Usuario('socio')] as $u) {
        vaComo($u)->patchJson(route('panel.inventario.valores', $this->b), ['campo' => 'precio', 'valor' => '25000,50'])->assertOk()
            ->assertJsonPath('precio', '25000.50');
    }
    expect(DB::table('articulos_inventario')->where('id', $this->b->id)->value('precio_venta'))->toEqual('25000.50')
        ->and(DB::table('actividades')->where('accion', 'precio_cambiado')->count())->toBe(1);

    vaComo($this->admin)->patchJson(route('panel.inventario.valores', $this->b), ['campo' => 'costo', 'valor' => '15000'])->assertOk()
        ->assertJsonPath('costo_moneda', 'ARS')
        ->assertJsonPath('costo', '15000.00')
        ->assertJsonPath('ganancia', '10000.50');
    expect(Costos::actuales('articulo', [$this->b->id])[$this->b->id])->toBe('15000.00');

    vaComo($this->admin)->patchJson(route('panel.inventario.valores', $this->b), ['campo' => 'precio', 'valor' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('valor');
    vaComo($this->admin)->patchJson(route('panel.inventario.valores', $this->b), ['campo' => 'stock', 'valor' => '5'])->assertUnprocessable();
});

test('modo edición: con proveedor en USDT el costo se carga en USDT y se ve en pesos con sus gastos', function () {
    vaChina($this->admin, $this->a);

    vaComo($this->admin)->get(route('panel.inventario'))->assertInertia(fn ($p) => $p
        ->where('puede_valores', true)
        ->where('articulos.data.0.costo_moneda', 'USDT')
        ->where('articulos.data.0.costo_valor', '20.00')
        ->where('articulos.data.0.costo', '22000.00')
        ->where('articulos.data.1.costo_moneda', 'ARS'));

    vaComo($this->admin)->patchJson(route('panel.inventario.valores', $this->a), ['campo' => 'costo', 'valor' => '25'])->assertOk()
        ->assertJsonPath('costo_moneda', 'USDT')
        ->assertJsonPath('costo_valor', '25.00')
        ->assertJsonPath('costo_proveedor', 'CHINA')
        ->assertJsonPath('costo', '27500.00');
    expect(DB::table('articulo_proveedor')->where('articulo_inventario_id', $this->a->id)->value('coste_usdt'))->toEqual('25.00')
        ->and(DB::table('costos_historial')->count())->toBe(0);
});

test('recuento: Socio y Programador cargan precio y costo al contar; los demás no', function () {
    vaChina($this->admin, $this->a);
    vaComo($this->admin)->post(route('panel.inventario.recuentos.abrir'), ['categoria' => 'modulo'])->assertSessionHasNoErrors();
    $r = RecuentoStock::query()->sole();

    vaComo($this->admin)->getJson(route('panel.inventario.recuentos.show', $r))->assertOk()
        ->assertJsonPath('pendientes.0.valores.costo_moneda', 'USDT')
        ->assertJsonPath('pendientes.0.valores.precio', '30000.00');

    vaComo($this->admin)->postJson(route('panel.inventario.recuentos.contar', $r), ['articulo_id' => $this->a->id, 'cantidad' => 2, 'precio' => '35000', 'costo' => '21,5'])
        ->assertOk();
    expect(DB::table('articulos_inventario')->where('id', $this->a->id)->value('precio_venta'))->toEqual('35000.00')
        ->and(DB::table('articulo_proveedor')->where('articulo_inventario_id', $this->a->id)->value('coste_usdt'))->toEqual('21.50');

    // Precio inválido: no se cuenta nada.
    vaComo($this->admin)->postJson(route('panel.inventario.recuentos.contar', $r), ['articulo_id' => $this->b->id, 'cantidad' => 3, 'precio' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('precio');
    expect(DB::table('recuento_stock_items')->count())->toBe(1);
});

test('permisos: sin «inventario.valores» no hay modo edición ni valores en el recuento', function () {
    $tecnico = e17Usuario('tecnico');
    $vendedor = e17Usuario('vendedor');
    foreach ([$tecnico, $vendedor] as $u) {
        vaComo($u)->patchJson(route('panel.inventario.valores', $this->a), ['campo' => 'precio', 'valor' => '1'])->assertForbidden();
    }
    vaComo($vendedor)->get(route('panel.inventario'))->assertInertia(fn ($p) => $p
        ->where('puede_valores', false)
        ->missing('articulos.data.0.costo_valor'));

});
