<?php

/**
 * Pedidos a importadores: lo pedido suma «En camino»; lo que llega entra al stock del proveedor y resta «En camino»;
 * llega en partes; lo pedido como texto elige el artículo al llegar; lo que no llega se cancela. Nunca toca la deuda.
 */

use App\Ai\Tools\Clini\ProponerPedidoImportador;
use App\Models\ArticuloInventario;
use App\Models\AvatarIntervencion;
use App\Models\CliniPropuesta;
use App\Models\InventarioMovimiento;
use App\Models\PedidoImportador;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clini\Chat;
use App\Support\Inventario\EliminarArticulo;
use App\Support\Inventario\Stock;
use App\Support\Inventario\UnirArticulos;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->u = e17Usuario('socio');
    $this->proveedor = Proveedor::create(['nombre' => 'Importadora Sur', 'moneda' => 'USD', 'activo' => true]);
    $this->a13 = ArticuloInventario::create(['categoria' => 'modulo', 'marca' => 'Samsung', 'modelo' => 'A13 Incell', 'precio_venta' => 25000,
        'stock' => 2, 'stock_minimo' => 0, 'en_camino' => 1, 'activo' => true]);
    $this->a15 = ArticuloInventario::create(['categoria' => 'modulo', 'marca' => 'Samsung', 'modelo' => 'A15 OLED', 'precio_venta' => 40000,
        'stock' => 0, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
});

function piCrear(array $items, array $extra = []): PedidoImportador
{
    test()->actingAs(test()->u)->post(route('panel.compras.importadores.store'), ['proveedor_id' => test()->proveedor->id, 'items' => $items] + $extra)
        ->assertSessionHasNoErrors()->assertRedirect();

    return PedidoImportador::query()->latest('id')->firstOrFail();
}

test('lo pedido suma «En camino»; llega en partes al stock del importador y resta «En camino», sin tocar la deuda', function () {
    $p = piCrear([['articulo_id' => $this->a13->id, 'cantidad' => 10, 'costo' => '12,50'], ['descripcion' => 'Módulo A15 OLED con marco', 'cantidad' => 3]]);
    [$i13, $iTexto] = $p->items;
    expect($this->a13->fresh()->en_camino)->toBe(11)->and($i13->costo)->toBe('12.50')->and($iTexto->articulo_inventario_id)->toBeNull();

    // Primera parte: 6 del A13. El renglón de texto todavía no llegó.
    $this->actingAs($this->u)->post(route('panel.compras.importadores.recibir', $p), ['llegadas' => [$i13->id => ['cantidad' => 6]]])->assertSessionHasNoErrors();
    expect($this->a13->fresh()->only(['stock', 'en_camino']))->toBe(['stock' => 8, 'en_camino' => 5])->and($p->fresh()->estado)->toBe('parcial');
    $m = InventarioMovimiento::query()->latest('id')->first();
    expect($m->tipo)->toBe('ingreso_mercaderia')->and($m->cantidad)->toBe(6);
    expect(DB::table('stock_proveedor')->where('articulo_inventario_id', $this->a13->id)->where('proveedor_id', $this->proveedor->id)->value('cantidad'))->toBe(6);

    // Más de lo que falta, no.
    $this->actingAs($this->u)->post(route('panel.compras.importadores.recibir', $p), ['llegadas' => [$i13->id => ['cantidad' => 5]]])
        ->assertSessionHasErrors("llegadas.{$i13->id}.cantidad");
    // Lo pedido como texto exige elegir el artículo.
    $this->actingAs($this->u)->post(route('panel.compras.importadores.recibir', $p), ['llegadas' => [$iTexto->id => ['cantidad' => 3]]])
        ->assertSessionHasErrors("llegadas.{$iTexto->id}.articulo_id");

    $this->actingAs($this->u)->post(route('panel.compras.importadores.recibir', $p), ['llegadas' => [
        $i13->id => ['cantidad' => 4], $iTexto->id => ['cantidad' => 3, 'articulo_id' => $this->a15->id],
    ]])->assertSessionHasNoErrors();
    expect($p->fresh()->estado)->toBe('recibido')
        ->and($this->a13->fresh()->only(['stock', 'en_camino']))->toBe(['stock' => 12, 'en_camino' => 1]) // el 1 cargado a mano se respeta
        ->and($this->a15->fresh()->stock)->toBe(3)->and($iTexto->fresh()->articulo_inventario_id)->toBe($this->a15->id)
        ->and(ProveedorMovimiento::query()->count())->toBe(0);
    // Recibido: ya no se carga nada más.
    $this->actingAs($this->u)->post(route('panel.compras.importadores.recibir', $p), ['llegadas' => [$i13->id => ['cantidad' => 1]]])->assertSessionHasErrors('pedido');
});

test('cancelar lo que no llegó resta «En camino» y deja lo recibido', function () {
    $p = piCrear([['articulo_id' => $this->a13->id, 'cantidad' => 5]]);
    $item = $p->items->first();
    $this->actingAs($this->u)->post(route('panel.compras.importadores.recibir', $p), ['llegadas' => [$item->id => ['cantidad' => 2]]])->assertSessionHasNoErrors();
    $this->actingAs($this->u)->post(route('panel.compras.importadores.cancelar', $p), ['motivo' => ''])->assertSessionHasErrors('motivo');
    $this->actingAs($this->u)->post(route('panel.compras.importadores.cancelar', $p), ['motivo' => 'Se quedaron sin stock'])->assertSessionHasNoErrors();

    expect($p->fresh()->estado)->toBe('recibido')->and($item->fresh()->cancelada)->toBe(3)
        ->and($this->a13->fresh()->only(['stock', 'en_camino']))->toBe(['stock' => 4, 'en_camino' => 1]);

    // Todo cancelado sin que llegue nada: «Cancelado».
    $otro = piCrear([['articulo_id' => $this->a15->id, 'cantidad' => 2]]);
    $this->actingAs($this->u)->post(route('panel.compras.importadores.cancelar', $otro), ['motivo' => 'No lo mandan'])->assertSessionHasNoErrors();
    expect($otro->fresh()->estado)->toBe('cancelado')->and($this->a15->fresh()->en_camino)->toBe(0);
});

test('validaciones al pedir y permisos', function () {
    $this->actingAs($this->u)->post(route('panel.compras.importadores.store'), ['proveedor_id' => $this->proveedor->id, 'items' => [['cantidad' => 2]]])
        ->assertSessionHasErrors('items.0.descripcion');
    $this->actingAs($this->u)->post(route('panel.compras.importadores.store'), ['items' => [['articulo_id' => $this->a13->id, 'cantidad' => 0]]])
        ->assertSessionHasErrors(['proveedor_id', 'items.0.cantidad']);

    $this->actingAs($this->u)->get(route('panel.compras.importadores.index'))->assertOk()
        ->assertInertia(fn ($pagina) => $pagina->component('Compras/Importadores')->where('migrada', true));
    // El vendedor no registra compras: no ve ni carga pedidos.
    $vendedor = e17Usuario('vendedor');
    $this->actingAs($vendedor)->get(route('panel.compras.importadores.index'))->assertForbidden();
    $this->actingAs($vendedor)->post(route('panel.compras.importadores.store'), ['proveedor_id' => $this->proveedor->id, 'items' => [['articulo_id' => $this->a13->id, 'cantidad' => 1]]])
        ->assertForbidden();
    expect(PedidoImportador::query()->count())->toBe(0);
});

test('MODO AVATAR: corregir deshace lo que llegó y vuelve a «Enviado»; eliminar lo revierte y lo borra', function () {
    $p = piCrear([['articulo_id' => $this->a13->id, 'cantidad' => 5]]);
    $item = $p->items->first();
    $this->actingAs($this->u)->post(route('panel.compras.importadores.recibir', $p), ['llegadas' => [$item->id => ['cantidad' => 3]]])->assertSessionHasNoErrors();
    $this->actingAs($this->u)->post(route('panel.compras.importadores.cancelar', $p), ['motivo' => 'No mandan más'])->assertSessionHasNoErrors();
    expect($this->a13->fresh()->only(['stock', 'en_camino']))->toBe(['stock' => 5, 'en_camino' => 1]);

    $admin = e17Usuario('admin_programador');
    $reabrir = fn ($u) => $this->actingAs($u)->post(route('panel.avatar.importadores.reabrir', $p), ['motivo' => 'Se cargó mal lo que llegó']);
    $reabrir($admin)->assertForbidden(); // modo avatar apagado
    $admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    ModoAvatar::olvidar();
    $reabrir($this->u)->assertForbidden();

    $reabrir($admin)->assertSessionHasNoErrors();
    expect($p->fresh()->estado)->toBe('enviado')->and($item->fresh()->only(['recibida', 'cancelada', 'en_camino']))->toBe(['recibida' => 0, 'cancelada' => 0, 'en_camino' => 5])
        ->and($this->a13->fresh()->only(['stock', 'en_camino']))->toBe(['stock' => 2, 'en_camino' => 6]);

    $this->actingAs($this->u)->post(route('panel.compras.importadores.recibir', $p), ['llegadas' => [$item->id => ['cantidad' => 4]]])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post(route('panel.avatar.importadores.eliminar', $p), ['motivo' => 'Pedido repetido'])->assertRedirect(route('panel.compras.importadores.index'));
    expect(PedidoImportador::query()->count())->toBe(0)->and($this->a13->fresh()->only(['stock', 'en_camino']))->toBe(['stock' => 2, 'en_camino' => 1])
        ->and(Stock::diferencias())->toBe([])
        ->and(AvatarIntervencion::query()->orderBy('id')->pluck('operacion')->all())->toBe(['pedido_importador_reabrir', 'pedido_importador_eliminar']);
});

test('un artículo con pedidos a importadores no se borra (se da de baja), y al unir repetidos lo pedido pasa al que queda', function () {
    $p = piCrear([['articulo_id' => $this->a15->id, 'cantidad' => 2]]);
    expect(EliminarArticulo::simular($this->a15->fresh())['usos'])->toContain('pedidos a importadores');

    $copia = ArticuloInventario::create(['categoria' => 'modulo', 'marca' => 'Samsung', 'modelo' => 'A15 OLED', 'precio_venta' => 40000,
        'stock' => 0, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
    [, $disp] = e17Base();
    $this->a15->dispositivos()->attach($disp->id, ['principal' => true]);
    $copia->dispositivos()->attach($disp->id, ['principal' => true]);
    UnirArticulos::unir($copia, $this->a15->fresh(), null, $this->u);
    expect($p->items->first()->fresh()->articulo_inventario_id)->toBe($copia->id)->and($copia->fresh()->en_camino)->toBe(2);
});

test('Clini propone el pedido a un importador y se carga al confirmar', function () {
    $conv = Chat::nueva($this->u);
    $r = (string) (new ProponerPedidoImportador($this->u, false, $conv))->handle(new Request([
        'proveedor' => 'importadora', 'renglones' => [['articulo_id' => $this->a13->id, 'cantidad' => 4, 'costo' => '11,5'], ['descripcion' => 'Batería A15', 'cantidad' => 2]],
    ]));
    expect($r)->toContain('Propuesta creada')->and(PedidoImportador::query()->count())->toBe(0);
    $p = CliniPropuesta::query()->sole();
    expect($p->resumen)->toContain('4 ×')->toContain('USD 11,5 c/u')->toContain('«Batería A15»');

    $this->actingAs($this->u)->postJson(route('panel.clini.chat.propuestas.confirmar', $p))->assertOk()->assertJsonPath('propuesta.estado', 'confirmada');
    $pedido = PedidoImportador::query()->sole();
    expect($pedido->items)->toHaveCount(2)->and($this->a13->fresh()->en_camino)->toBe(5);
});
