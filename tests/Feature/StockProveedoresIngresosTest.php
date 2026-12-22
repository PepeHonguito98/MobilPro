<?php

/**
 * Stock, precios y costos por proveedor (etapa 2): el desplegable del inventario, los ingresos de mercadería con
 * proveedor, costo y precio de venta, y la compra pagada con la caja del día.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\CliniCarga;
use App\Models\Proveedor;
use App\Models\RetiroCaja;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Clini\Cargas;
use App\Support\Finanzas\Tesoreria;
use App\Support\Inventario\Stock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->socio = e17Usuario('socio');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico');
    $this->provA = Proveedor::create(['nombre' => 'PROV A', 'activo' => true]);
    $this->provB = Proveedor::create(['nombre' => 'PROV B', 'activo' => true]);
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 15000, 'stock' => 0, 'activo' => true, 'calidad' => 'INCELL']);
    $this->modulo->proveedores()->attach($this->provA->id, ['preferido' => true, 'precio_venta' => 15000, 'coste_usdt' => 9000]);
    $this->modulo->proveedores()->attach($this->provB->id, ['preferido' => false, 'precio_venta' => 18000]);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => 'efectivo', 'concepto' => 'Fondo'], $this->admin);
});

function sp2Como(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Vínculo del módulo con un proveedor: precio de venta y costo como texto. */
function sp2Vinculo(Proveedor $p): array
{
    $v = DB::table('articulo_proveedor')->where('articulo_inventario_id', test()->modulo->id)->where('proveedor_id', $p->id)->first();

    return ['precio' => $v?->precio_venta === null ? null : Dinero::normalizar((string) $v->precio_venta),
        'costo' => $v?->coste_usdt === null ? null : Dinero::normalizar((string) $v->coste_usdt)];
}

function sp2Stock(?Proveedor $p): int
{
    return (int) DB::table('stock_proveedor')->where('articulo_inventario_id', test()->modulo->id)
        ->where('proveedor_id', $p?->id)->value('cantidad');
}

function sp2Comprar(User $u, Proveedor $p, array $linea, array $extra = []): mixed
{
    return sp2Como($u)->post(route('panel.compras.store'), $extra + [
        'proveedor_id' => $p->id, 'importe' => '30000', 'ingresar_stock' => true, 'comprobante_tipo' => 'factura',
        'lineas' => [$linea + ['tipo' => 'articulo', 'id' => test()->modulo->id, 'descripcion' => 'Módulo A10', 'cantidad' => 3, 'costo_unitario' => '10000']],
    ]);
}

test('la compra entra al renglón de su proveedor con su costo y su precio de venta', function () {
    sp2Comprar($this->socio, $this->provB, ['precio_venta' => '19500'])->assertSessionHasNoErrors();

    expect(sp2Stock($this->provB))->toBe(3)
        ->and(sp2Stock($this->provA))->toBe(0)
        ->and(sp2Vinculo($this->provB))->toBe(['precio' => '19500.00', 'costo' => '10000.00'])
        // PROV B no es el preferido: el precio del artículo sigue siendo el de PROV A.
        ->and(Dinero::normalizar((string) $this->modulo->fresh()->getRawOriginal('precio_venta')))->toBe('15000.00');

    // Con el preferido, el precio del artículo también cambia.
    sp2Comprar($this->socio, $this->provA, ['precio_venta' => '16000'])->assertSessionHasNoErrors();
    expect(Dinero::normalizar((string) $this->modulo->fresh()->getRawOriginal('precio_venta')))->toBe('16000.00')
        ->and(sp2Stock($this->provA))->toBe(3)
        ->and($this->modulo->fresh()->stock)->toBe(6);
});

test('una compra a un proveedor que el artículo no tenía lo vincula; sin precio no cambia ninguno', function () {
    $nuevo = Proveedor::create(['nombre' => 'PROV C', 'activo' => true]);
    sp2Comprar($this->socio, $nuevo, [])->assertSessionHasNoErrors();

    expect(sp2Vinculo($nuevo))->toBe(['precio' => null, 'costo' => '10000.00'])
        ->and(sp2Stock($nuevo))->toBe(3)
        ->and(sp2Vinculo($this->provA)['precio'])->toBe('15000.00');
});

test('el precio de venta de una línea exige poder cambiar precios', function () {
    expect(fn () => Tesoreria::movimientoProveedor($this->provB, ['tipo' => 'compra', 'importe' => '10000', 'ingresar_stock' => true,
        'lineas' => [['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1, 'costo_unitario' => '10000', 'precio_venta' => '20000']]], $this->vendedor))
        ->toThrow(ValidationException::class, 'No tenés permiso para cambiar precios de venta');
    expect($this->modulo->fresh()->stock)->toBe(0);
});

test('pagar con la caja del día exige la caja abierta y queda como pago en efectivo de hoy', function () {
    sp2Comprar($this->socio, $this->provB, [], ['pagar_ahora' => Tesoreria::PAGAR_CON_CAJA])
        ->assertSessionHasErrors(['pagar_ahora' => 'Para pagar con la caja del día, primero abrí la caja de hoy.']);
    expect($this->modulo->fresh()->stock)->toBe(0);

    sp2Como($this->socio)->post(route('panel.caja_dia.apertura'), ['contado' => '100000'])->assertSessionHasNoErrors();
    sp2Comprar($this->socio, $this->provB, [], ['pagar_ahora' => Tesoreria::PAGAR_CON_CAJA])->assertSessionHasNoErrors();

    $pago = CajaMovimiento::query()->where('tipo', 'pago_proveedor')->sole();
    expect($pago->medio)->toBe('efectivo')
        ->and(Dinero::normalizar((string) $pago->getRawOriginal('importe')))->toBe('30000.00')
        ->and($pago->concepto)->toBe('Pago a PROV B')
        ->and($this->modulo->fresh()->stock)->toBe(3);
});

test('la compra con un retiro de caja entra a su proveedor (o a «Sin proveedor») con costo y precio', function () {
    sp2Como($this->socio)->post(route('panel.caja_dia.retiros.store'), ['importe' => '50000', 'motivo' => 'Comprar repuestos'])->assertSessionHasNoErrors();
    $retiro = RetiroCaja::query()->latest('id')->firstOrFail();
    sp2Como($this->socio)->post(route('panel.caja_dia.retiros.compra', $retiro), ['lineas' => [
        ['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 2, 'importe' => '22000', 'proveedor_id' => $this->provB->id, 'precio_venta' => '21000'],
        ['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'importe' => '9000'],
    ]])->assertSessionHasNoErrors();

    expect(sp2Stock($this->provB))->toBe(2)
        ->and(sp2Stock(null))->toBe(1)
        ->and(sp2Vinculo($this->provB))->toBe(['precio' => '21000.00', 'costo' => '11000.00']);
});

test('Clini: la compra confirmada deja el precio de venta de cada renglón en ese proveedor', function () {
    $carga = CliniCarga::create(['estado' => 'borrador', 'user_id' => $this->socio->id, 'texto' => 'x']);
    $r = $carga->renglones()->create(['orden' => 0, 'articulo_inventario_id' => $this->modulo->id, 'cantidad' => 2, 'costo' => '8000']);
    Cargas::confirmar($carga, [['id' => $r->id, 'articulo_id' => $this->modulo->id, 'cantidad' => 2, 'costo' => '8000', 'precio_venta' => '17500']],
        ['destino' => 'compra', 'proveedor_id' => $this->provB->id], $this->socio);

    expect(sp2Stock($this->provB))->toBe(2)
        ->and(sp2Vinculo($this->provB))->toBe(['precio' => '17500.00', 'costo' => '8000.00']);
});

test('el listado del inventario trae el stock y los precios por proveedor; el técnico ve precios pero no costos', function () {
    Stock::mover($this->modulo, 4, 'ingreso_mercaderia', null, $this->admin, 'Compra', proveedor: $this->provA->id);
    Stock::mover($this->modulo, 2, 'ingreso_mercaderia', null, $this->admin, 'Compra', proveedor: $this->provB->id);

    $fila = fn (User $u) => collect(sp2Como($u)->get(route('panel.inventario'))->assertOk()->inertiaProps('articulos.data'))
        ->firstWhere('id', $this->modulo->id)['por_proveedor'];

    $socio = $fila($this->socio);
    expect($socio)->toHaveCount(2)
        ->and($socio[0])->toMatchArray(['nombre' => 'PROV A', 'preferido' => true, 'stock' => 4, 'precio' => '15000.00'])
        ->and($socio[0]['costo']['precio'])->toBe('9000.00')
        ->and($socio[1])->toMatchArray(['nombre' => 'PROV B', 'preferido' => false, 'stock' => 2, 'precio' => '18000.00']);

    $tecnico = $fila($this->tecnico);
    // I1 (21/12/2026): el técnico ve el precio de venta; el costo, no.
    expect($tecnico[0])->toMatchArray(['precio' => '15000.00'])->not->toHaveKey('costo')
        ->and($tecnico[0]['stock'])->toBe(4);
});

test('desde el inventario se elige el proveedor, se cambia su precio y se pasa stock entre proveedores', function () {
    Stock::mover($this->modulo, 4, 'ingreso_mercaderia', null, $this->admin, 'Compra', proveedor: $this->provA->id);

    // Elegir PROV B: el artículo pasa a tener su precio.
    sp2Como($this->admin)->put(route('panel.inventario.proveedor', $this->modulo), ['proveedor_id' => $this->provB->id])->assertSessionHasNoErrors();
    expect(Dinero::normalizar((string) $this->modulo->fresh()->getRawOriginal('precio_venta')))->toBe('18000.00');

    sp2Como($this->socio)->patch(route('panel.inventario.proveedor.precio', $this->modulo), ['proveedor_id' => $this->provB->id, 'precio' => '18500'])
        ->assertSessionHasNoErrors();
    expect(Dinero::normalizar((string) $this->modulo->fresh()->getRawOriginal('precio_venta')))->toBe('18500.00');
    // Sin «inventario.valores» no se cambia el precio.
    sp2Como($this->vendedor)->patch(route('panel.inventario.proveedor.precio', $this->modulo), ['proveedor_id' => $this->provB->id, 'precio' => '1'])
        ->assertForbidden();

    sp2Como($this->vendedor)->post(route('panel.inventario.pasar_stock', $this->modulo), ['de' => $this->provA->id, 'a' => $this->provB->id, 'cantidad' => 3, 'motivo' => 'x'])
        ->assertForbidden();
    sp2Como($this->admin)->post(route('panel.inventario.pasar_stock', $this->modulo), ['de' => $this->provA->id, 'a' => $this->provB->id, 'cantidad' => 3, 'motivo' => ''])
        ->assertSessionHasErrors('motivo');
    sp2Como($this->admin)->post(route('panel.inventario.pasar_stock', $this->modulo), ['de' => $this->provA->id, 'a' => $this->provB->id, 'cantidad' => 3, 'motivo' => 'Estaban mal cargadas'])
        ->assertSessionHasNoErrors();
    expect(sp2Stock($this->provA))->toBe(1)
        ->and(sp2Stock($this->provB))->toBe(3)
        ->and($this->modulo->fresh()->stock)->toBe(4);
});
