<?php

/**
 * Caja: los movimientos de una venta llevan a la venta (si el usuario puede abrirla) y el buscador de ventas
 * encuentra por número, cliente o producto, respetando el historial que ve cada uno.
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\User;
use App\Models\Venta;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 10000, 'stock' => 5, 'activo' => true, 'calidad' => 'INCELL']);
    $this->cliente = Cliente::create(['nombre' => 'Mario', 'apellido' => 'Díaz']);
});

function cvComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function cvVender(?int $clienteId = null): Venta
{
    cvComo(test()->admin)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => test()->articulo->id, 'cantidad' => 1, 'precio' => null]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '10000']], 'descuento' => '0', 'cliente_id' => $clienteId,
    ])->assertSessionHasNoErrors();

    return Venta::query()->latest('id')->firstOrFail();
}

test('en la caja, el cobro de una venta lleva a la venta', function () {
    $venta = cvVender($this->cliente->id);

    cvComo($this->admin)->get(route('panel.finanzas.caja'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('movimientos.data.0.venta', ['id' => $venta->id, 'numero' => $venta->numero, 'eliminada' => false, 'abrible' => true]));
});

test('una venta en la papelera del MODO AVATAR se abre desde su registro; sin el modo, queda marcada sin enlace', function () {
    $venta = cvVender($this->cliente->id);
    DB::table('ventas')->where('id', $venta->id)->update(['avatar_eliminada_at' => now(), 'avatar_eliminada_por' => $this->admin->id]);
    $fila = ['id' => $venta->id, 'numero' => $venta->numero, 'eliminada' => true];

    cvComo($this->admin)->get(route('panel.finanzas.caja'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('movimientos.data.0.venta', $fila + ['abrible' => false]));
    expect(cvComo($this->admin)->getJson(route('panel.buscar.ventas', ['q' => $venta->numero]))->json())->toBe([]);

    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    cvComo($this->admin)->get(route('panel.finanzas.caja'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('movimientos.data.0.venta', $fila + ['abrible' => true]));
    expect(cvComo($this->admin)->getJson(route('panel.buscar.ventas', ['q' => $venta->numero]))->json('0.eliminada'))->toBeTrue();
    cvComo($this->admin)->get(route('panel.avatar.show', ['modulo' => 'venta', 'id' => $venta->id]))->assertOk();
});

test('el buscador encuentra ventas por número, cliente y producto', function () {
    $venta = cvVender($this->cliente->id);
    cvVender();

    $ids = fn (string $q) => collect(cvComo($this->admin)->getJson(route('panel.buscar.ventas', ['q' => $q]))->assertOk()->json())->pluck('id')->all();

    expect($ids($venta->numero))->toBe([$venta->id])
        ->and($ids('Díaz'))->toBe([$venta->id])
        ->and($ids('a10'))->toHaveCount(2)
        ->and($ids('x'))->toBe([]);
});

test('sin el historial completo solo encuentra las ventas que puede abrir, y sin ver ventas no busca', function () {
    $vieja = cvVender($this->cliente->id);
    $vieja->forceFill(['fecha' => now()->subDays(10)])->save();
    $hoy = cvVender($this->cliente->id);
    $vendedor = e17Usuario('vendedor');

    expect(collect(cvComo($vendedor)->getJson(route('panel.buscar.ventas', ['q' => 'Díaz']))->assertOk()->json())->pluck('id')->all())->toBe([$hoy->id]);
    cvComo(e17Usuario('tecnico'))->getJson(route('panel.buscar.ventas', ['q' => 'Díaz']))->assertForbidden();
});
