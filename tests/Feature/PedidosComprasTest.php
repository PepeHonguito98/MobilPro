<?php

/**
 * Compras en su propio lugar (Nueva compra y listado) y Pedidos: el cliente encarga algo que no hay, deja una seña,
 * la compra lo trae reservado y al entregar se crea la venta con la seña aplicada.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Numerador;
use App\Support\Reseteo\ReseteoDatos;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->socio = e17Usuario('socio');
    $this->prov = Proveedor::create(['nombre' => 'Otro Proveedor', 'activo' => true]);
    $this->cliente = Cliente::create(['nombre' => 'Lucía', 'apellido' => 'Pérez']);
    // El módulo que no hay: sin stock y con un precio de lista distinto del que se pacta.
    $this->modulo = ArticuloInventario::create(['marca' => 'MOTOROLA', 'modelo' => 'G54', 'precio_venta' => 30000, 'stock' => 0, 'activo' => true, 'calidad' => 'OLED']);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => 'efectivo', 'concepto' => 'Fondo'], $this->admin);
});

function pycComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Pedido del módulo a $34.000 con $20.000 de seña en efectivo. */
function pycPedido(User $u, array $extra = []): Pedido
{
    pycComo($u)->post(route('panel.pedidos.store'), $extra + [
        'cliente_id' => test()->cliente->id,
        'lineas' => [['id' => test()->modulo->id, 'cantidad' => 1, 'precio' => '34000']],
        'pagos' => [['medio' => 'efectivo', 'importe' => '20000']],
    ])->assertRedirect()->assertSessionHasNoErrors();

    return Pedido::query()->latest('id')->firstOrFail();
}

/** Compra del módulo a $28.000, pagada en efectivo, para el pedido. */
function pycComprar(User $u, ?Pedido $pedido): mixed
{
    return pycComo($u)->post(route('panel.compras.store'), [
        'proveedor_id' => test()->prov->id, 'pedido_id' => $pedido?->id, 'importe' => '28000', 'ingresar_stock' => true, 'pagar_ahora' => 'efectivo',
        'comprobante_tipo' => 'factura', 'comprobante_numero' => 'A-1',
        'lineas' => [['tipo' => 'articulo', 'id' => test()->modulo->id, 'descripcion' => 'Módulo G54', 'cantidad' => 1, 'costo_unitario' => '28000']],
    ]);
}

/** Importe como texto con dos decimales (SQLite devuelve los decimales como número). */
function pycImporte(mixed $valor): string
{
    return Dinero::normalizar((string) $valor);
}

function pycConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

test('el ejemplo completo: seña de 20.000, compra de 28.000 y venta de 34.000 al retirar', function () {
    $pedido = pycPedido($this->vendedor);

    // La seña entra a la caja y queda a favor del cliente; no hay venta ni stock movido.
    expect($pedido->numero)->toBe(Numerador::formato(Numerador::PEDIDO, 1))
        ->and(CajaMovimiento::where('origen_type', 'pedido')->where('origen_id', $pedido->id)->sole()->tipo)->toBe('cobro_cuenta')
        ->and(pycImporte(CajaMovimiento::where('origen_type', 'pedido')->where('origen_id', $pedido->id)->sole()->importe))->toBe('20000.00')
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('20000.00')
        ->and(Venta::count())->toBe(0)
        ->and($pedido->items->sole()->reservado)->toBe(0);
    pycComo($this->vendedor)->get(route('panel.pedidos.show', $pedido))->assertOk()
        ->assertInertia(fn ($p) => $p->component('Ventas/Pedido')->where('pedido.situacion', 'Esperando mercadería')
            ->where('pedido.senia', '20000.00')->where('pedido.falta', '14000.00'));

    // La compra con el pedido elegido entra al stock y queda reservada.
    pycComprar($this->socio, $pedido)->assertRedirect(route('panel.pedidos.show', $pedido))->assertSessionHasNoErrors();
    $compra = ProveedorMovimiento::where('tipo', 'compra')->sole();
    expect($this->modulo->fresh()->stock)->toBe(1)
        ->and($pedido->items()->sole()->only(['reservado', 'compra_id']))->toBe(['reservado' => 1, 'compra_id' => $compra->id]);

    // Al retirar: cobra los 14.000 que faltan y se crea la venta por 34.000 con la seña aplicada.
    pycComo($this->vendedor)->post(route('panel.pedidos.entregar', $pedido), ['pagos' => [['medio' => 'efectivo', 'importe' => '14000']]])
        ->assertRedirect()->assertSessionHasNoErrors();
    $venta = Venta::sole();
    $detalle = $venta->detalles()->sole();
    expect(pycImporte($venta->total))->toBe('34000.00')
        ->and($venta->estado)->toBe('pagada')
        ->and(pycImporte($detalle->precio_unitario))->toBe('34000.00')
        ->and(pycImporte($detalle->costo_unitario))->toBe('28000.00')
        ->and($venta->pagos()->pluck('importe', 'medio')->map(fn ($i) => pycImporte($i))->all())->toBe(['saldo' => '20000.00', 'efectivo' => '14000.00'])
        ->and($this->modulo->fresh()->stock)->toBe(0)
        ->and($pedido->fresh()->only(['estado', 'venta_id']))->toBe(['estado' => 'entregado', 'venta_id' => $venta->id])
        ->and($pedido->items()->sole()->reservado)->toBe(0)
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('0.00');
    pycConsistente();
});

test('lo reservado para un pedido no se le vende a otro cliente', function () {
    $this->modulo->update(['stock' => 1]);
    $pedido = pycPedido($this->vendedor);
    expect($pedido->items()->sole()->reservado)->toBe(1);

    pycComo($this->vendedor)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1, 'precio' => null]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '30000']], 'descuento' => '0',
    ])->assertSessionHasErrors('lineas.0');
    expect(Venta::count())->toBe(0)->and($this->modulo->fresh()->stock)->toBe(1);

    // Cancelado el pedido, la unidad vuelve a estar libre.
    pycComo($this->admin)->post(route('panel.pedidos.cancelar', $pedido), ['motivo' => 'El cliente ya no lo quiere', 'senia' => 'a_favor'])
        ->assertSessionHasNoErrors();
    pycComo($this->vendedor)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1, 'precio' => null]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '30000']], 'descuento' => '0',
    ])->assertSessionHasNoErrors();
    expect($this->modulo->fresh()->stock)->toBe(0);
});

test('cancelar: la seña queda a favor o se devuelve por caja, siempre con motivo', function () {
    $aFavor = pycPedido($this->vendedor);
    pycComo($this->admin)->post(route('panel.pedidos.cancelar', $aFavor), ['motivo' => '', 'senia' => 'a_favor'])->assertSessionHasErrors('motivo');
    pycComo($this->admin)->post(route('panel.pedidos.cancelar', $aFavor), ['motivo' => 'Consiguió en otro lado', 'senia' => 'a_favor'])->assertSessionHasNoErrors();
    expect($aFavor->fresh()->estado)->toBe('cancelado')
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('20000.00');

    $devuelto = pycPedido($this->vendedor);
    pycComo($this->admin)->post(route('panel.pedidos.cancelar', $devuelto), ['motivo' => 'No llegó a tiempo', 'senia' => 'devolver', 'medio' => 'efectivo'])
        ->assertSessionHasNoErrors();
    expect(CajaMovimiento::where('origen_type', 'pedido')->where('origen_id', $devuelto->id)->where('tipo', 'devolucion_cuenta')->sole()->importe)->toEqual(20000)
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('20000.00');

    // Un pedido cancelado ya no recibe seña ni se entrega.
    pycComo($this->vendedor)->post(route('panel.pedidos.senia', $devuelto), ['pagos' => [['medio' => 'efectivo', 'importe' => '1000']]])->assertSessionHasErrors('pedido');
    pycConsistente();
});

test('sin que llegue la mercadería no se entrega; un pedido necesita cliente', function () {
    $pedido = pycPedido($this->vendedor);
    pycComo($this->vendedor)->post(route('panel.pedidos.entregar', $pedido), [])->assertSessionHasErrors('pedido');
    expect(Venta::count())->toBe(0);

    pycComo($this->vendedor)->post(route('panel.pedidos.store'), [
        'lineas' => [['id' => $this->modulo->id, 'cantidad' => 1]],
    ])->assertSessionHasErrors('cliente_id');
});

test('«Apartar del stock» reserva lo que entró por otro lado; el precio se pacta después', function () {
    $pedido = pycPedido($this->vendedor, ['lineas' => [['id' => $this->modulo->id, 'cantidad' => 1, 'precio' => null]], 'pagos' => []]);
    expect(pycImporte($pedido->items()->sole()->precio))->toBe('30000.00');

    pycComo($this->vendedor)->put(route('panel.pedidos.precios', $pedido), ['precios' => [$pedido->items()->sole()->id => '34000']])->assertSessionHasNoErrors();
    $this->modulo->update(['stock' => 2]);
    pycComo($this->vendedor)->post(route('panel.pedidos.reservar', $pedido))->assertSessionHasNoErrors();
    expect($pedido->items()->sole()->reservado)->toBe(1)
        ->and(pycImporte($pedido->items()->sole()->precio))->toBe('34000.00');

    // Sin seña ni cobro, la venta queda pendiente en la cuenta corriente del cliente.
    pycComo($this->vendedor)->post(route('panel.pedidos.entregar', $pedido), [])->assertSessionHasNoErrors();
    expect(pycImporte(Venta::sole()->total))->toBe('34000.00')
        ->and(Venta::sole()->estado)->toBe('pendiente')
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('-34000.00');
});

test('Compras: la registran Programador y socio; el listado muestra todas las compras', function () {
    pycComprar($this->socio, null)->assertRedirect(route('panel.compras.index'))->assertSessionHasNoErrors();
    expect($this->modulo->fresh()->stock)->toBe(1);
    pycComo($this->socio)->get(route('panel.compras.index'))->assertOk()
        ->assertInertia(fn ($p) => $p->component('Compras/Index')->where('compras.data.0.estado', 'pagada')
            ->where('compras.data.0.stock', true)->where('totales.importe', '28000.00'));
    pycComo($this->admin)->get(route('panel.compras.create'))->assertOk();

    // Una compra que queda a pagar.
    pycComo($this->admin)->post(route('panel.compras.store'), ['proveedor_id' => $this->prov->id, 'importe' => '5000'])->assertSessionHasNoErrors();
    pycComo($this->admin)->get(route('panel.compras.index', ['estado' => 'pendiente']))->assertOk()
        ->assertInertia(fn ($p) => $p->has('compras.data', 1)->where('totales.pendiente', '5000.00'));
    pycConsistente();
});

test('permisos: vendedor, técnico y asistente no registran compras; el pedido lo crea quien vende y lo cancela quien anula', function () {
    foreach (['vendedor', 'tecnico', 'asistente'] as $rol) {
        $u = e17Usuario($rol);
        pycComo($u)->get(route('panel.compras.index'))->assertForbidden();
        pycComo($u)->get(route('panel.compras.create'))->assertForbidden();
        pycComprar($u, null)->assertForbidden();
    }
    $pedido = pycPedido($this->vendedor);
    pycComo($this->vendedor)->post(route('panel.pedidos.cancelar', $pedido), ['motivo' => 'Ya no lo quiere', 'senia' => 'a_favor'])->assertForbidden();
    foreach (['tecnico', 'asistente'] as $rol) {
        pycComo(e17Usuario($rol))->get(route('panel.pedidos.show', $pedido))->assertForbidden();
        pycComo(e17Usuario($rol))->post(route('panel.pedidos.store'), ['cliente_id' => $this->cliente->id, 'lineas' => [['id' => $this->modulo->id, 'cantidad' => 1]]])->assertForbidden();
    }
    // El socio no vende ni cobra: ve el pedido pero no lo crea.
    pycComo($this->socio)->get(route('panel.pedidos.show', $pedido))->assertOk();
    pycComo($this->socio)->post(route('panel.pedidos.store'), ['cliente_id' => $this->cliente->id, 'lineas' => [['id' => $this->modulo->id, 'cantidad' => 1]]])->assertForbidden();
});

test('el reseteo de ventas borra también los pedidos, sus señas y su numeración', function () {
    config(['reseteo.permitir_base_real' => true]);
    $entregado = pycPedido($this->vendedor);
    pycComprar($this->admin, $entregado)->assertSessionHasNoErrors();
    pycComo($this->vendedor)->post(route('panel.pedidos.entregar', $entregado), ['pagos' => [['medio' => 'efectivo', 'importe' => '14000']]])->assertSessionHasNoErrors();
    pycPedido($this->vendedor);

    ReseteoDatos::ejecutar(['ventas'], $this->admin);

    expect(Pedido::count())->toBe(0)
        ->and(DB::table('pedido_items')->count())->toBe(0)
        ->and(Venta::count())->toBe(0)
        ->and(CajaMovimiento::where('origen_type', 'pedido')->count())->toBe(0)
        ->and(DB::table('cliente_movimientos')->where('origen_type', 'pedido')->count())->toBe(0)
        ->and(pycPedido($this->vendedor)->numero)->toBe(Numerador::formato(Numerador::PEDIDO, 1));
});

test('un artículo en un pedido abierto no se elimina; con el pedido cerrado se da de baja y conserva el historial', function () {
    $pedido = pycPedido($this->vendedor, ['pagos' => []]);
    pycComo($this->admin)->delete(route('panel.inventario.destroy', $this->modulo))->assertSessionHasErrors('articulo');
    expect($this->modulo->fresh()->activo)->toBeTrue();

    pycComo($this->admin)->post(route('panel.pedidos.cancelar', $pedido), ['motivo' => 'Se cargó por error', 'senia' => 'a_favor'])->assertSessionHasNoErrors();
    pycComo($this->admin)->delete(route('panel.inventario.destroy', $this->modulo))->assertSessionHasNoErrors();
    expect($this->modulo->fresh())->not->toBeNull()->and($this->modulo->fresh()->activo)->toBeFalse();
});

test('«Sin venta»: lista los pedidos abiertos y los cancelados (no los entregados), con sus días y el motivo', function () {
    $this->travelTo(now()->subDays(5));
    $abierto = pycPedido($this->vendedor);
    $cancelado = pycPedido($this->vendedor);
    $this->travelBack();
    pycComo($this->admin)->post(route('panel.pedidos.cancelar', $cancelado), ['motivo' => 'Consiguió en otro lado', 'senia' => 'a_favor'])->assertSessionHasNoErrors();
    $entregado = pycPedido($this->vendedor);
    $entregado->update(['estado' => 'entregado']);

    pycComo($this->vendedor)->get(route('panel.pedidos.index', ['estado' => 'sin_venta']))->assertOk()->assertInertia(fn ($p) => $p
        ->where('filtros.estado', 'sin_venta')
        ->has('pedidos.data', 2)
        ->where('pedidos.data.0.numero', $abierto->numero)->where('pedidos.data.0.dias', 5)->where('pedidos.data.0.motivo', null)
        ->where('pedidos.data.1.numero', $cancelado->numero)->where('pedidos.data.1.dias', 5)
        ->where('pedidos.data.1.motivo', 'Consiguió en otro lado'));
});

// ------------------------------------------------------------------ V2: comprobante para mandarle al cliente

test('el pedido y su venta traen el comprobante para enviar, con emojis, importes y sin datos internos', function () {
    $pedido = pycPedido($this->vendedor);

    $c = pycComo($this->vendedor)->get(route('panel.pedidos.show', $pedido))->assertOk()->inertiaProps('para_enviar');
    expect($c['numero'])->toBe($pedido->numero)
        ->and($c['texto'])->toContain("📦 *Pedido {$pedido->numero}*")->toContain('💰 *Total: ')->toContain('34.000')
        ->toContain('💵 Seña: ')->toContain('20.000')->toContain('⏳ Falta pagar: ')->toContain('14.000')
        ->not->toContain($this->vendedor->name)
        ->and($c['totales'])->toBe([
            ['etiqueta' => 'Total', 'importe' => '34000.00', 'destacado' => true],
            ['etiqueta' => 'Seña', 'importe' => '20000.00', 'destacado' => false],
            ['etiqueta' => 'Falta pagar', 'importe' => '14000.00', 'destacado' => false],
        ]);

    pycComprar($this->socio, $pedido)->assertSessionHasNoErrors();
    pycComo($this->vendedor)->post(route('panel.pedidos.entregar', $pedido), ['pagos' => [['medio' => 'efectivo', 'importe' => '14000']]])->assertSessionHasNoErrors();
    $venta = $pedido->fresh()->venta;

    $v = pycComo($this->vendedor)->get(route('panel.ventas.show', $venta))->assertOk()->inertiaProps('para_enviar');
    expect($v['texto'])->toContain("🧾 *Comprobante de venta {$venta->numero}*")->toContain('💰 *Total: ')->toContain('34.000')
        ->toContain('• 1 × MOTOROLA G54 OLED — ')
        // El proveedor (parte del nombre guardado del artículo) no se le muestra al cliente.
        ->not->toContain('Falta pagar')->not->toContain('Otro Proveedor')
        ->and($v['cliente'])->toBe($this->cliente->nombreCompleto());
});

test('el comprobante impreso de la venta tampoco muestra el proveedor del artículo', function () {
    $pedido = pycPedido($this->vendedor);
    pycComprar($this->socio, $pedido)->assertSessionHasNoErrors();
    pycComo($this->vendedor)->post(route('panel.pedidos.entregar', $pedido), ['pagos' => [['medio' => 'efectivo', 'importe' => '14000']]])->assertSessionHasNoErrors();
    $venta = $pedido->fresh()->venta;
    expect($venta->detalles()->sole()->descripcion)->toContain(' · ');

    $detalle = pycComo($this->socio)->get(route('panel.ventas.comprobante', $venta))->assertOk()->inertiaProps('venta.detalles.0');
    expect($detalle['descripcion'])->toBe('MOTOROLA G54 OLED');
});
