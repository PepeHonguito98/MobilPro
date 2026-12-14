<?php

/**
 * Etapa 12 — Ventas (módulos y equipos) e integración con inventario y cuenta corriente.
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Inventario\Stock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 15000, 'stock' => 5, 'activo' => true, 'calidad' => 'INCELL']);
    $this->otro = ArticuloInventario::create(['marca' => 'MOTOROLA', 'modelo' => 'G20', 'precio_venta' => 20000, 'stock' => 1, 'activo' => true, 'calidad' => 'OLED']);
    $marca = Marca::obtenerOCrear('Apple');
    $d = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'iPhone 11', 'clave' => Dispositivo::claveDe('Apple', 'iPhone 11')]);
    $this->equipo = EquipoVenta::create(['dispositivo_id' => $d->id, 'condicion' => 'usado', 'almacenamiento_gb' => 64, 'precio_venta' => 300000, 'stock' => 2]);
    $this->sinStock = EquipoVenta::create(['dispositivo_id' => $d->id, 'condicion' => 'nuevo', 'almacenamiento_gb' => 128, 'precio_venta' => 500000]);
    $this->cliente = Cliente::create(['nombre' => 'Mario', 'apellido' => 'Díaz']);
});

function vtVender(array $datos)
{
    return test()->actingAs(test()->user)->post(route('panel.ventas.store'), $datos + ['descuento' => '0']);
}

function vtLinea(Model $p, int $cantidad = 1, ?string $precio = null): array
{
    return ['tipo' => $p instanceof EquipoVenta ? 'equipo' : 'articulo', 'id' => $p->id, 'cantidad' => $cantidad, 'precio' => $precio];
}

test('confirmar descuenta el stock de cada tabla, con un movimiento por línea, numera y guarda precios históricos', function () {
    vtVender([
        'lineas' => [vtLinea($this->modulo, 2), vtLinea($this->equipo, 1)],
        'pagos' => [['medio' => 'efectivo', 'importe' => '330000']],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $venta = Venta::sole();
    expect($venta->numero)->toBe('VT-000001') // etapa 16B
        ->and($venta->total)->toBe('330000.00')
        ->and($venta->estado)->toBe('pagada')
        ->and($this->modulo->fresh()->stock)->toBe(3)
        ->and($this->equipo->fresh()->stock)->toBe(1)
        ->and(InventarioMovimiento::where('tipo', 'venta')->count())->toBe(2)
        ->and(InventarioMovimiento::where('tipo', 'venta')->where('inventariable_type', 'equipo')->sole()->stock_posterior)->toBe(1)
        ->and(Stock::diferencias())->toBe([]);

    // Cambiar el precio del inventario no cambia la venta.
    $this->modulo->update(['precio_venta' => 99999]);
    expect($venta->detalles()->where('producto_tipo', 'articulo')->value('precio_unitario'))->toEqual('15000.00');
});

test('si una línea no tiene stock, no se guarda nada (ni venta, ni stock, ni número usado)', function () {
    vtVender([
        'lineas' => [vtLinea($this->modulo, 2), vtLinea($this->otro, 3)],
        'pagos' => [['medio' => 'efectivo', 'importe' => '90000']],
    ])->assertSessionHasErrors();

    expect(Venta::count())->toBe(0)
        ->and($this->modulo->fresh()->stock)->toBe(5)
        ->and($this->otro->fresh()->stock)->toBe(1)
        ->and(InventarioMovimiento::where('tipo', 'venta')->count())->toBe(0);

    vtVender(['lineas' => [vtLinea($this->modulo)], 'pagos' => [['medio' => 'efectivo', 'importe' => '15000']]])->assertSessionHasNoErrors();
    expect(Venta::sole()->numero)->toEndWith('-000001');
});

test('un equipo con stock sin cargar no se vende y un módulo inactivo tampoco', function () {
    vtVender(['lineas' => [vtLinea($this->sinStock)], 'pagos' => [['medio' => 'efectivo', 'importe' => '500000']]])->assertSessionHasErrors();
    $this->modulo->update(['activo' => false]);
    vtVender(['lineas' => [vtLinea($this->modulo)], 'pagos' => [['medio' => 'efectivo', 'importe' => '15000']]])->assertSessionHasErrors();
    expect(Venta::count())->toBe(0)->and($this->sinStock->fresh()->stock)->toBeNull();
});

test('el mismo producto agregado dos veces se suma en una línea', function () {
    vtVender(['lineas' => [vtLinea($this->modulo, 1), vtLinea($this->modulo, 2)], 'pagos' => [['medio' => 'efectivo', 'importe' => '45000']]])->assertSessionHasNoErrors();
    expect(Venta::sole()->detalles()->sole()->cantidad)->toBe(3)->and($this->modulo->fresh()->stock)->toBe(2);
});

test('sin cliente se cobra completo (admite pago combinado); no se inventa un cliente', function () {
    vtVender(['lineas' => [vtLinea($this->modulo)], 'pagos' => [['medio' => 'efectivo', 'importe' => '10000']]])->assertSessionHasErrors('pagos');
    vtVender(['lineas' => [vtLinea($this->modulo)], 'pagos' => [['medio' => 'efectivo', 'importe' => '10000'], ['medio' => 'tarjeta', 'importe' => '5000']]])->assertSessionHasNoErrors();

    $v = Venta::sole();
    expect($v->cliente_id)->toBeNull()->and($v->pagos()->count())->toBe(2)
        ->and(Cliente::count())->toBe(1)
        ->and(ClienteMovimiento::count())->toBe(0);
});

test('con cliente, lo no cobrado queda como deuda en su cuenta corriente y se cobra después', function () {
    vtVender(['cliente_id' => $this->cliente->id, 'lineas' => [vtLinea($this->modulo, 2)], 'pagos' => [['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '10000']]])->assertSessionHasNoErrors();
    $v = Venta::sole();
    expect($v->estado)->toBe('pendiente')
        ->and(CuentaCorriente::totalesDeOrigen($v)['pendiente'])->toBe('20000.00')
        ->and(CuentaCorriente::resumenDe($this->cliente)['deuda'])->toBe('20000.00')
        ->and(ClienteMovimiento::where('origen_type', 'venta')->count())->toBe(2);

    $this->actingAs($this->user)->post(route('panel.ventas.pagos', $v), ['importe' => '20000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    expect($v->fresh()->estado)->toBe('pagada')->and(CuentaCorriente::resumenDe($this->cliente)['estado'])->toBe('al_dia');
});

test('el descuento necesita motivo y quién lo autoriza, y no puede superar el subtotal', function () {
    vtVender(['lineas' => [vtLinea($this->modulo)], 'descuento' => '1000', 'pagos' => [['medio' => 'efectivo', 'importe' => '14000']]])->assertSessionHasErrors('descuento');
    vtVender(['lineas' => [vtLinea($this->modulo)], 'descuento' => '20000', 'descuento_motivo' => 'x', 'descuento_autorizado_por' => 'Jefe', 'pagos' => []])->assertSessionHasErrors('descuento');
    vtVender(['lineas' => [vtLinea($this->modulo)], 'descuento' => '1000,00', 'descuento_motivo' => 'Cliente frecuente', 'descuento_autorizado_por' => 'Encargado',
        'pagos' => [['medio' => 'efectivo', 'importe' => '14000']]])->assertSessionHasNoErrors();
    expect(Venta::sole()->total)->toBe('14000.00')->and(Venta::sole()->descuento_autorizado_por)->toBe('Encargado');
});

test('anular devuelve el stock con movimientos inversos, revierte la cuenta corriente y no se repite', function () {
    vtVender(['cliente_id' => $this->cliente->id, 'lineas' => [vtLinea($this->modulo, 2)], 'pagos' => [['medio' => 'efectivo', 'importe' => '30000']]]);
    $v = Venta::sole();
    $this->actingAs($this->user)->post(route('panel.ventas.anular', $v), ['motivo' => 'Se equivocó de modelo', 'vuelve_al_stock' => true])->assertSessionHasNoErrors();

    expect($v->fresh()->estado)->toBe('anulada')
        ->and($this->modulo->fresh()->stock)->toBe(5)
        ->and(InventarioMovimiento::where('tipo', 'anulacion_venta')->sole()->cantidad)->toBe(2)
        ->and(CuentaCorriente::resumenDe($this->cliente)['saldo'])->toBe('0.00')
        ->and(Venta::count())->toBe(1);

    $this->actingAs($this->user)->post(route('panel.ventas.anular', $v), ['motivo' => 'Otra vez más', 'vuelve_al_stock' => true])->assertSessionHasErrors('motivo');
    expect($this->modulo->fresh()->stock)->toBe(5);
});

test('anular con productos separados para revisión no los devuelve al stock', function () {
    vtVender(['lineas' => [vtLinea($this->equipo)], 'pagos' => [['medio' => 'efectivo', 'importe' => '300000']]]);
    $this->actingAs($this->user)->post(route('panel.ventas.anular', Venta::sole()), ['motivo' => 'Falla de fábrica', 'vuelve_al_stock' => false])->assertSessionHasNoErrors();
    expect($this->equipo->fresh()->stock)->toBe(1)->and(InventarioMovimiento::where('tipo', 'anulacion_venta')->count())->toBe(0);
});

test('devolución parcial: al stock o a revisión, sin devolver más de lo vendido; con cliente queda a favor', function () {
    vtVender(['cliente_id' => $this->cliente->id, 'lineas' => [vtLinea($this->modulo, 3)], 'pagos' => [['medio' => 'efectivo', 'importe' => '45000']]]);
    $v = Venta::sole();
    $det = $v->detalles()->sole();

    $this->actingAs($this->user)->post(route('panel.ventas.devoluciones', $v), ['motivo' => 'No era', 'items' => [['detalle_id' => $det->id, 'cantidad' => 1, 'destino' => 'stock']]])->assertSessionHasNoErrors();
    $this->actingAs($this->user)->post(route('panel.ventas.devoluciones', $v), ['motivo' => 'Falla', 'items' => [['detalle_id' => $det->id, 'cantidad' => 1, 'destino' => 'revision']]])->assertSessionHasNoErrors();
    $this->actingAs($this->user)->post(route('panel.ventas.devoluciones', $v), ['motivo' => 'Más', 'items' => [['detalle_id' => $det->id, 'cantidad' => 2, 'destino' => 'stock']]])->assertSessionHasErrors('items.0.cantidad');

    expect($det->fresh()->cantidad_devuelta)->toBe(2)
        ->and($this->modulo->fresh()->stock)->toBe(3) // 5 − 3 + 1 (la de revisión no vuelve)
        ->and(InventarioMovimiento::where('tipo', 'devolucion_venta')->count())->toBe(1)
        ->and(CuentaCorriente::resumenDe($this->cliente)['a_favor'])->toBe('30000.00')
        ->and(Stock::diferencias())->toBe([]);
});

test('los movimientos de stock no se pueden modificar ni borrar', function () {
    vtVender(['lineas' => [vtLinea($this->modulo)], 'pagos' => [['medio' => 'efectivo', 'importe' => '15000']]]);
    $id = InventarioMovimiento::where('tipo', 'venta')->value('id');
    // En un savepoint: en PostgreSQL el error no aborta la transacción de la prueba.
    expect(fn () => DB::transaction(fn () => DB::table('inventario_movimientos')->where('id', $id)->update(['cantidad' => 5])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('inventario_movimientos')->where('id', $id)->delete()))->toThrow(QueryException::class)
        ->and(InventarioMovimiento::find($id)->cantidad)->toBe(-1);
});

test('un cambio de stock desde el formulario queda como ajuste manual', function () {
    $this->actingAs($this->user);
    $this->modulo->update(['stock' => 8]);
    $m = InventarioMovimiento::where('tipo', 'ajuste_manual')->where('inventariable_id', $this->modulo->id)->latest('id')->first();
    expect($m->cantidad)->toBe(3)->and($m->stock_anterior)->toBe(5)->and($m->stock_posterior)->toBe(8)->and($m->user_id)->toBe($this->user->id);
});

test('panel, punto de venta, ficha y buscador de productos responden', function () {
    vtVender(['lineas' => [vtLinea($this->modulo)], 'pagos' => [['medio' => 'efectivo', 'importe' => '15000']]]);
    $v = Venta::sole();

    $this->actingAs($this->user)->get(route('panel.ventas.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Ventas/Index')->where('indicadores.total_hoy', '15000.00')->where('indicadores.operaciones_hoy', 1)->has('ventas.data', 1)
            ->where('ventas.data.0.medios', ['Efectivo'])->where('ventas.data.0.resumen', $v->detalles()->value('descripcion')));
    $this->actingAs($this->user)->get(route('panel.ventas.create'))->assertOk()->assertInertia(fn (Assert $p) => $p->component('Ventas/Create'));
    $this->actingAs($this->user)->get(route('panel.ventas.show', $v))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Ventas/Show')->has('venta.movimientos_stock', 1));

    $this->actingAs($this->user)->getJson(route('panel.buscar.productos', ['q' => 'iphone']))->assertOk()
        ->assertJsonCount(2)->assertJsonPath('0.tipo', 'equipo');
    $this->actingAs($this->user)->getJson(route('panel.buscar.productos', ['q' => 'a10', 'tipo' => 'articulo']))->assertOk()
        ->assertJsonPath('0.stock', 4)->assertJsonPath('0.precio', '15000.00');

    auth()->logout();
    $this->get(route('panel.ventas.index'))->assertRedirect(route('login'));
});

test('los errores de línea usan el índice original, no el posterior a agrupar y ordenar', function () {
    $pagos = [['medio' => 'efectivo', 'importe' => '515000']];

    // Equipo sin stock en la posición 0; el artículo (que se bloquea primero) va en la 1.
    vtVender(['lineas' => [vtLinea($this->sinStock), vtLinea($this->modulo)], 'pagos' => $pagos])
        ->assertSessionHasErrors('lineas.0')->assertSessionDoesntHaveErrors('lineas.1');

    // Artículo inactivo en la posición 1; ordenado quedaría primero.
    $this->modulo->update(['activo' => false]);
    vtVender(['lineas' => [vtLinea($this->equipo), vtLinea($this->modulo)], 'pagos' => $pagos])
        ->assertSessionHasErrors('lineas.1')->assertSessionDoesntHaveErrors('lineas.0');

    expect(Venta::count())->toBe(0);
});
