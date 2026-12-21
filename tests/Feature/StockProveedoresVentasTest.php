<?php

/**
 * Stock, precios y costos por proveedor (etapa 3): la venta y el repuesto de una orden eligen el proveedor, y la
 * entrega de un pedido sale del proveedor de su compra.
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Tesoreria;
use App\Support\Inventario\Stock;
use App\Support\Ordenes\TallerOrden;
use App\Support\Ventas\RegistroVentas;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico');
    $this->provA = Proveedor::create(['nombre' => 'PROV A', 'activo' => true]);
    $this->provB = Proveedor::create(['nombre' => 'PROV B', 'activo' => true]);
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 15000, 'stock' => 0, 'activo' => true, 'calidad' => 'INCELL']);
    $this->modulo->proveedores()->attach($this->provA->id, ['preferido' => true, 'precio_venta' => 15000, 'coste_usdt' => 9000]);
    $this->modulo->proveedores()->attach($this->provB->id, ['preferido' => false, 'precio_venta' => 18000, 'coste_usdt' => 11000]);
    Stock::mover($this->modulo, 4, 'ingreso_mercaderia', null, $this->admin, 'Compra', proveedor: $this->provA->id);
    Stock::mover($this->modulo, 3, 'ingreso_mercaderia', null, $this->admin, 'Compra', proveedor: $this->provB->id);
});

function sp3Como(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function sp3Stock(?Proveedor $p): int
{
    return (int) DB::table('stock_proveedor')->where('articulo_inventario_id', test()->modulo->id)->where('proveedor_id', $p?->id)->value('cantidad');
}

function sp3Precio(): string
{
    return Dinero::normalizar((string) test()->modulo->fresh()->getRawOriginal('precio_venta'));
}

function sp3Vender(?Proveedor $p, int $cantidad, string $importe): mixed
{
    return sp3Como(test()->vendedor)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => test()->modulo->id, 'cantidad' => $cantidad, 'precio' => null, 'proveedor_id' => $p?->id]],
        'pagos' => [['medio' => 'efectivo', 'importe' => $importe]], 'descuento' => '0',
    ]);
}

test('la venta con otro proveedor cobra su precio, registra su costo, saca su stock y lo vuelve el preferido', function () {
    sp3Vender($this->provB, 2, '36000')->assertSessionHasNoErrors();

    $detalle = Venta::query()->latest('id')->firstOrFail()->detalles()->sole();
    expect(Dinero::normalizar((string) $detalle->getRawOriginal('precio_unitario')))->toBe('18000.00')
        ->and(Dinero::normalizar((string) $detalle->getRawOriginal('costo_unitario')))->toBe('11000.00')
        ->and((int) $detalle->proveedor_id)->toBe($this->provB->id)
        ->and(sp3Stock($this->provB))->toBe(1)
        ->and(sp3Stock($this->provA))->toBe(4)
        // PROV B pasa a ser el preferido y el artículo toma su precio.
        ->and(Stock::proveedorPrincipal($this->modulo->id))->toBe($this->provB->id)
        ->and(sp3Precio())->toBe('18000.00');

    // La anulación devuelve las unidades a PROV B.
    RegistroVentas::anular(Venta::query()->latest('id')->firstOrFail(), 'Se arrepintió', true, $this->admin);
    expect(sp3Stock($this->provB))->toBe(3)->and(sp3Stock($this->provA))->toBe(4);
});

test('sin elegir proveedor sale del preferido, con su precio, y el preferido no cambia', function () {
    sp3Vender(null, 1, '15000')->assertSessionHasNoErrors();

    expect(sp3Stock($this->provA))->toBe(3)
        ->and(sp3Stock($this->provB))->toBe(3)
        ->and(Stock::proveedorPrincipal($this->modulo->id))->toBe($this->provA->id)
        ->and(Dinero::normalizar((string) Venta::query()->latest('id')->firstOrFail()->detalles()->sole()->getRawOriginal('precio_unitario')))->toBe('15000.00');
});

test('se vende con cualquier proveedor: sale primero lo que hay de él y el resto del preferido; queda vinculado y preferido', function () {
    // PROV B tiene 3: se venden 4, salen 3 de PROV B y 1 de PROV A.
    sp3Vender($this->provB, 4, '72000')->assertSessionHasNoErrors();
    expect(sp3Stock($this->provB))->toBe(0)->and(sp3Stock($this->provA))->toBe(3);

    // PROV C no era del artículo: se vende igual (precio del artículo), sale del preferido y queda vinculado y preferido.
    $otro = Proveedor::create(['nombre' => 'PROV C', 'activo' => true]);
    sp3Vender($otro, 1, '18000')->assertSessionHasNoErrors();
    $detalle = Venta::query()->latest('id')->firstOrFail()->detalles()->sole();
    expect((int) $detalle->proveedor_id)->toBe($otro->id)
        ->and(DB::table('articulo_proveedor')->where('articulo_inventario_id', $this->modulo->id)->where('proveedor_id', $otro->id)->exists())->toBeTrue()
        ->and(Stock::proveedorPrincipal($this->modulo->id))->toBe($otro->id)
        ->and($this->modulo->fresh()->stock)->toBe(2);

    // Un proveedor que no existe se rechaza.
    sp3Como($this->vendedor)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1, 'precio' => null, 'proveedor_id' => 999999]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '15000']], 'descuento' => '0',
    ])->assertSessionHasErrors('lineas.0');
});

test('en una línea «Otro» el proveedor queda anotado', function () {
    sp3Como($this->vendedor)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'otro', 'descripcion' => 'Funda', 'cantidad' => 1, 'precio' => '3000.00', 'proveedor_id' => $this->provB->id]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '3000']], 'descuento' => '0',
    ])->assertSessionHasNoErrors();
    expect((int) Venta::query()->latest('id')->firstOrFail()->detalles()->sole()->proveedor_id)->toBe($this->provB->id);
});

test('desde la ficha se agrega cualquier proveedor al artículo, con su precio', function () {
    $otro = Proveedor::create(['nombre' => 'PROV C', 'activo' => true]);
    sp3Como($this->admin)->post(route('panel.inventario.proveedor.agregar', $this->modulo), ['proveedor_id' => $otro->id, 'precio' => '17000'])
        ->assertSessionHasNoErrors();
    expect(DB::table('articulo_proveedor')->where('articulo_inventario_id', $this->modulo->id)->where('proveedor_id', $otro->id)->value('precio_venta'))
        ->not->toBeNull()
        ->and(Stock::proveedorPrincipal($this->modulo->id))->toBe($this->provA->id);

    sp3Como($this->admin)->post(route('panel.inventario.proveedor.agregar', $this->modulo), ['proveedor_id' => $otro->id])
        ->assertSessionHasErrors('proveedor_id');
    sp3Como($this->vendedor)->post(route('panel.inventario.proveedor.agregar', $this->modulo), ['proveedor_id' => $this->provB->id])
        ->assertForbidden();

    // Un artículo sin proveedores: el agregado queda como preferido.
    $sin = ArticuloInventario::create(['marca' => 'MOTOROLA', 'modelo' => 'G54', 'precio_venta' => 20000, 'stock' => 0, 'activo' => true]);
    sp3Como($this->admin)->post(route('panel.inventario.proveedor.agregar', $sin), ['proveedor_id' => $otro->id])->assertSessionHasNoErrors();
    expect(Stock::proveedorPrincipal($sin->id))->toBe($otro->id);
});

test('el buscador de productos trae el stock y el precio de cada proveedor, sin costos', function () {
    $fila = collect(sp3Como($this->vendedor)->getJson(route('panel.buscar.productos', ['q' => 'a10']))->assertOk()->json())
        ->firstWhere('id', $this->modulo->id);

    expect($fila['proveedores'])->toHaveCount(2)
        ->and($fila['proveedores'][1])->toMatchArray(['id' => $this->provB->id, 'stock' => 3, 'precio' => '18000.00'])
        ->and($fila['proveedores'][1])->not->toHaveKey('costo');
});

test('el repuesto de una orden con proveedor sale de su stock con su precio y su costo', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    sp3Como($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();

    $r = TallerOrden::usarRepuesto($o->fresh(), ['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'proveedor_id' => $this->provB->id], $this->tecnico);
    expect(Dinero::normalizar((string) $r->getRawOriginal('precio_unitario')))->toBe('18000.00')
        ->and(Dinero::normalizar((string) $r->getRawOriginal('costo_unitario')))->toBe('11000.00')
        ->and(sp3Stock($this->provB))->toBe(2)
        // En una orden el preferido no cambia.
        ->and(Stock::proveedorPrincipal($this->modulo->id))->toBe($this->provA->id);

    // Devolverlo vuelve a PROV B; sin proveedor, sale del preferido.
    TallerOrden::devolverRepuesto($r->fresh(), 'No era', $this->tecnico);
    expect(sp3Stock($this->provB))->toBe(3);
    TallerOrden::usarRepuesto($o->fresh(), ['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1], $this->tecnico);
    expect(sp3Stock($this->provA))->toBe(3);
});

test('la entrega de un pedido sale del proveedor de su compra, con el precio pactado y sin cambiar el preferido', function () {
    $cliente = Cliente::create(['nombre' => 'Lucía', 'apellido' => 'Pérez']);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => 'efectivo', 'concepto' => 'Fondo'], $this->admin);
    sp3Como($this->admin)->post(route('panel.pedidos.store'), [
        'cliente_id' => $cliente->id, 'lineas' => [['id' => $this->modulo->id, 'cantidad' => 1, 'precio' => '20000']],
        'pagos' => [['medio' => 'efectivo', 'importe' => '5000']],
    ])->assertSessionHasNoErrors();
    $pedido = Pedido::query()->latest('id')->firstOrFail();
    sp3Como($this->admin)->post(route('panel.compras.store'), [
        'proveedor_id' => $this->provB->id, 'pedido_id' => $pedido->id, 'importe' => '11000', 'ingresar_stock' => true, 'comprobante_tipo' => 'factura',
        'lineas' => [['tipo' => 'articulo', 'id' => $this->modulo->id, 'descripcion' => 'A10', 'cantidad' => 1, 'costo_unitario' => '11000']],
    ])->assertSessionHasNoErrors();
    expect(sp3Stock($this->provB))->toBe(4);

    sp3Como($this->admin)->post(route('panel.pedidos.entregar', $pedido), ['pagos' => [['medio' => 'efectivo', 'importe' => '15000']]])->assertSessionHasNoErrors();

    $detalle = Venta::query()->latest('id')->firstOrFail()->detalles()->sole();
    expect(sp3Stock($this->provB))->toBe(3)
        ->and(sp3Stock($this->provA))->toBe(4)
        ->and(Dinero::normalizar((string) $detalle->getRawOriginal('precio_unitario')))->toBe('20000.00')
        ->and(Stock::proveedorPrincipal($this->modulo->id))->toBe($this->provA->id)
        ->and(sp3Precio())->toBe('15000.00');
});

test('el pedido guarda el proveedor elegido, toma su precio y la compra del pedido arranca con él', function () {
    $cliente = Cliente::create(['nombre' => 'Lucía', 'apellido' => 'Pérez']);
    sp3Como($this->admin)->post(route('panel.pedidos.store'), [
        'cliente_id' => $cliente->id, 'lineas' => [['id' => $this->modulo->id, 'cantidad' => 10, 'precio' => null, 'proveedor_id' => $this->provB->id]],
    ])->assertSessionHasNoErrors();

    $item = Pedido::query()->latest('id')->firstOrFail()->items()->sole();
    expect((int) $item->proveedor_id)->toBe($this->provB->id)
        ->and(Dinero::normalizar((string) $item->getRawOriginal('precio')))->toBe('18000.00')
        // Un encargo no cambia el preferido.
        ->and(Stock::proveedorPrincipal($this->modulo->id))->toBe($this->provA->id)
        ->and(sp3Precio())->toBe('15000.00');

    $pedido = Pedido::query()->latest('id')->firstOrFail();
    sp3Como($this->admin)->get(route('panel.pedidos.show', $pedido))->assertOk()
        ->assertInertia(fn ($p) => $p->where('pedido.items.0.proveedor', 'PROV B'));
    // Lo que falta del pedido pasa a la lista de compras con el proveedor elegido en el pedido.
    sp3Como($this->admin)->post(route('panel.pedidos.a_la_lista', $pedido))->assertSessionHasNoErrors();
    sp3Como($this->admin)->get(route('panel.compras.create'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('lista.abierta.0.proveedor_elegido', ['id' => $this->provB->id, 'nombre' => 'PROV B']));
});

test('el pedido acepta cualquier proveedor (también uno nuevo) con el precio del artículo, y rechaza uno que no existe', function () {
    $cliente = Cliente::create(['nombre' => 'Lucía', 'apellido' => 'Pérez']);
    sp3Como($this->admin)->postJson(route('panel.pedidos.proveedor_nuevo'), ['nombre' => 'prov nuevo'])->assertSuccessful();
    $nuevo = Proveedor::query()->where('nombre', 'PROV NUEVO')->sole();

    sp3Como($this->admin)->post(route('panel.pedidos.store'), [
        'cliente_id' => $cliente->id, 'lineas' => [['id' => $this->modulo->id, 'cantidad' => 1, 'precio' => null, 'proveedor_id' => $nuevo->id]],
    ])->assertSessionHasNoErrors();
    $item = Pedido::query()->latest('id')->firstOrFail()->items()->sole();
    expect((int) $item->proveedor_id)->toBe($nuevo->id)
        ->and(Dinero::normalizar((string) $item->getRawOriginal('precio')))->toBe('15000.00')
        // El vínculo con el artículo lo crea la compra, no el pedido.
        ->and(DB::table('articulo_proveedor')->where('proveedor_id', $nuevo->id)->exists())->toBeFalse();

    sp3Como($this->admin)->post(route('panel.pedidos.store'), [
        'cliente_id' => $cliente->id, 'lineas' => [['id' => $this->modulo->id, 'cantidad' => 1, 'precio' => null, 'proveedor_id' => 999999]],
    ])->assertSessionHasErrors('lineas.0');
    expect(Pedido::query()->count())->toBe(1);
});
