<?php

/**
 * Órdenes de compra (la listita): pedir desde la orden, ponerla en curso (con o sin efectivo), cerrarla al volver con
 * lo comprado (a la orden o al inventario) y lo no comprado, anularla, y la plata a apartar por repuesto.
 */

use App\Models\Ajuste;
use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\Faltante;
use App\Models\OrdenCompra;
use App\Models\OrdenCompraItem;
use App\Models\OrdenRepuesto;
use App\Models\Pedido;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\RetiroCaja;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Compras\OrdenesCompra;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\FondoModulos;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Notificaciones\TiposNotificacion;
use App\Support\Tesoreria\Bolsillo;
use App\Support\Tesoreria\Compras;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Socios;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->socio = e17Usuario('socio', ['name' => 'Socia']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico']);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => 'efectivo', 'concepto' => 'Fondo inicial'], $this->admin);
    $this->bateria = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'categoria' => 'bateria', 'precio_venta' => 20000, 'stock' => 0, 'activo' => true]);
    $this->proveedor = Proveedor::create(['nombre' => 'CASA DE REPUESTOS', 'activo' => true]);
    $this->otroProveedor = Proveedor::create(['nombre' => 'MAYORISTA', 'activo' => true]);
    $this->orden = e17Orden($this->admin);
});

function ocComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** El técnico pide la batería (sin stock) para la orden y un repuesto que no está en el inventario. */
function ocPedidos(): void
{
    ocComo(test()->tecnico)->post(route('panel.ordenes.pedir_repuesto', test()->orden), ['articulo_inventario_id' => test()->bateria->id, 'cantidad' => 1])
        ->assertSessionHasNoErrors();
    ocComo(test()->tecnico)->post(route('panel.ordenes.pedir_repuesto', test()->orden), ['descripcion' => 'Flex de carga A13', 'cantidad' => 2, 'nota' => 'el original'])
        ->assertSessionHasNoErrors();
}

function ocConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

test('el técnico pide desde la orden aunque no haya stock; otro suma un faltante; todo queda en la lista abierta', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.faltantes.store'), ['descripcion' => 'Pegamento B7000', 'cantidad' => 3])->assertSessionHasNoErrors();

    $abierta = OrdenesCompra::abierta();
    expect($abierta->pluck('descripcion')->all())->toBe([$abierta[0]->descripcion, 'Flex de carga A13', 'Pegamento B7000'])
        ->and($abierta->where('orden_id', $this->orden->id))->toHaveCount(2)
        ->and(OrdenesCompra::texto('Lista', $abierta))->toContain("2 × Flex de carga A13 (orden {$this->orden->numero}) — el original");

    // Nueva compra muestra la lista abierta en «Órdenes en curso».
    ocComo($this->socio)->get(route('panel.compras.create'))->assertInertia(fn ($p) => $p->component('Compras/Create')->has('lista.abierta', 3));
});

test('ponerla en curso con efectivo: nace la OC con su retiro; lo pedido después va a la próxima lista', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['tomada_por' => $this->tecnico->id, 'enviada' => true, 'efectivo' => '30000'])
        ->assertSessionHasNoErrors();

    $oc = OrdenCompra::query()->sole();
    expect($oc->numero)->toBe('OC-000001')
        ->and($oc->estado)->toBe('en_curso')
        ->and($oc->tomada_por)->toBe($this->tecnico->id)
        ->and($oc->items()->count())->toBe(2)
        ->and($oc->retiro->user_id)->toBe($this->tecnico->id)
        ->and(Faltante::query()->where('estado', 'pedido')->count())->toBe(2)
        ->and(OrdenesCompra::abierta())->toHaveCount(0);

    ocComo($this->tecnico)->post(route('panel.ordenes.pedir_repuesto', $this->orden), ['descripcion' => 'Tornillos', 'cantidad' => 4])->assertSessionHasNoErrors();
    expect(OrdenesCompra::abierta()->pluck('descripcion')->all())->toBe(['Tornillos']);
});

test('cerrar con el efectivo: lo de la orden queda en la orden con el costo real, lo demás al stock, no comprado vuelve y el vuelto a la caja', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['tomada_por' => $this->tecnico->id, 'efectivo' => '30000'])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    [$bateria, $flex] = $oc->items()->get()->all();

    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), [
        'pago' => 'retiro', 'vuelto' => '18000',
        'items' => [
            $bateria->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'costo_unitario' => '12000',
                'precio_venta' => '22000', 'proveedor_id' => $this->proveedor->id, 'destino' => 'orden'],
            $flex->id => ['resultado' => 'no_comprado'],
        ],
    ])->assertSessionHasNoErrors();

    $repuesto = OrdenRepuesto::query()->where('orden_id', $this->orden->id)->sole();
    expect($oc->fresh()->estado)->toBe('cerrada')
        ->and($repuesto->articulo_inventario_id)->toBe($this->bateria->id)
        ->and((float) $repuesto->costo_unitario)->toBe(12000.0)
        ->and($this->bateria->fresh()->stock)->toBe(0) // entró y salió para la orden
        ->and($bateria->fresh()->resultado)->toBe('comprado')
        ->and($flex->fresh()->resultado)->toBe('no_comprado')
        ->and($flex->faltante->fresh()->estado)->toBe('pendiente')
        ->and(OrdenesCompra::abierta()->pluck('descripcion')->all())->toBe(['Flex de carga A13'])
        ->and(RetiroCaja::query()->sole()->estado())->toBe('rendido') // 12.000 comprado + 18.000 de vuelto
        ->and(Compras::pendientes($this->proveedor->id, true))->toHaveCount(0);
    // La batería usada en la orden entra a la plata a apartar (ya no solo los módulos).
    expect(FondoModulos::situacion($repuesto->fresh()))->toBe('por_apartar');
    ocConsistente();
});

test('cerrar desde dos cuentas con dos proveedores: una compra por proveedor, los pagos repartidos y el resto en Por pagar', function () {
    ocPedidos();
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    $mp = Cuentas::crearCuenta(['nombre' => 'Mercado Pago', 'tipo' => 'billetera'], $this->admin);
    foreach ([$banco, $mp] as $c) {
        Tesoreria::ingreso(['importe' => '50000', 'medio' => $c->medio, 'cuenta_financiera_id' => $c->id, 'concepto' => 'Fondo'], $this->admin);
    }
    $flexArticulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13 FLEX', 'categoria' => 'flex', 'precio_venta' => 8000, 'stock' => 0, 'activo' => true]);
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), [])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    [$bateria, $flex] = $oc->items()->get()->all();

    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), [
        'pago' => 'cuentas',
        'pagos' => [['cuenta_financiera_id' => $banco->id, 'importe' => '10000'], ['cuenta_financiera_id' => $mp->id, 'importe' => '5000']],
        'items' => [
            $bateria->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'costo_unitario' => '12000',
                'proveedor_id' => $this->proveedor->id, 'destino' => 'inventario'],
            $flex->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $flexArticulo->id, 'cantidad' => 2, 'costo_unitario' => '3000',
                'proveedor_id' => $this->otroProveedor->id, 'destino' => 'orden'],
        ],
    ])->assertSessionHasNoErrors();

    expect(ProveedorMovimiento::query()->where('tipo', 'compra')->count())->toBe(2)
        ->and($this->bateria->fresh()->stock)->toBe(1)
        ->and($flexArticulo->fresh()->stock)->toBe(0)
        ->and(OrdenRepuesto::query()->where('orden_id', $this->orden->id)->sole()->cantidad)->toBe(2)
        ->and(Cuentas::saldo($banco->id))->toBe('40000.00')
        ->and(Cuentas::saldo($mp->id))->toBe('45000.00')
        // 12.000 + 6.000 = 18.000 comprado, 15.000 pagado: quedan 3.000 en Por pagar.
        ->and(Compras::pendientes($this->otroProveedor->id, true)->sum(fn ($c) => (float) $c['pendiente']))->toBe(3000.0)
        ->and(Compras::pendientes($this->proveedor->id, true))->toHaveCount(0);
    ocConsistente();
});

test('lo pagado no puede pasar lo comprado; sin proveedor no se paga desde cuentas', function () {
    ocPedidos();
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), [])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    [$bateria, $flex] = $oc->items()->get()->all();
    $comprada = ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'costo_unitario' => '12000', 'destino' => 'inventario'];

    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['pago' => 'cuentas', 'items' => [$bateria->id => $comprada, $flex->id => ['resultado' => 'no_comprado']]])
        ->assertSessionHasErrors("items.{$bateria->id}.proveedor_id");
    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['pago' => 'cuentas', 'pagos' => [['cuenta_financiera_id' => $banco->id, 'importe' => '20000']],
        'items' => [$bateria->id => $comprada + ['proveedor_id' => $this->proveedor->id], $flex->id => ['resultado' => 'no_comprado']]])
        ->assertSessionHasErrors('pagos');

    expect($oc->fresh()->estado)->toBe('en_curso')
        ->and(ProveedorMovimiento::query()->count())->toBe(0)
        ->and($this->bateria->fresh()->stock)->toBe(0);
});

test('anular devuelve los renglones a la lista y anula el retiro', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['efectivo' => '10000'])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();

    ocComo($this->socio)->post(route('panel.compras.ordenes.anular', $oc), ['motivo' => 'no'])->assertSessionHasErrors('motivo');
    ocComo($this->socio)->post(route('panel.compras.ordenes.anular', $oc), ['motivo' => 'Hoy no se sale a comprar'])->assertSessionHasNoErrors();

    expect($oc->fresh()->estado)->toBe('anulada')
        ->and($oc->retiro->fresh()->estado())->toBe('anulado')
        ->and(OrdenesCompra::abierta())->toHaveCount(2)
        ->and(OrdenCompraItem::query()->where('resultado', 'pendiente')->count())->toBe(2);
    ocConsistente();
});

test('permisos: el técnico pide pero no pone en curso ni cierra; sin trabajar órdenes no se pide', function () {
    ocPedidos();
    ocComo($this->tecnico)->post(route('panel.compras.ordenes.store'), [])->assertForbidden();
    $vendedor = e17Usuario('vendedor');
    ocComo($vendedor)->post(route('panel.ordenes.pedir_repuesto', $this->orden), ['descripcion' => 'Algo', 'cantidad' => 1])->assertForbidden();

    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), [])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    ocComo($this->tecnico)->get(route('panel.compras.ordenes.show', $oc))->assertForbidden();
    ocComo($this->tecnico)->post(route('panel.compras.ordenes.cerrar', $oc), ['pago' => 'cuentas', 'items' => []])->assertForbidden();
});

test('el WhatsApp del usuario se guarda normalizado y arma el enlace con la lista', function () {
    ocComo($this->admin)->put(route('panel.usuarios.update', $this->tecnico), [
        'nombre' => 'Técnico', 'email' => $this->tecnico->email, 'rol' => 'tecnico', 'whatsapp' => '261 635 0112',
    ])->assertSessionHasNoErrors();
    $numero = $this->tecnico->fresh()->whatsapp;

    expect($numero)->toStartWith('+549')
        ->and(collect(OrdenesCompra::destinatarios())->firstWhere('id', $this->tecnico->id)['whatsapp'])->toBe($numero)
        ->and(OrdenesCompra::enlace($numero, "Lista\n• 1 × Batería"))->toContain('wa.me/'.substr($numero, 1).'?text=Lista%0A');

    ocComo($this->admin)->put(route('panel.usuarios.update', $this->tecnico), [
        'nombre' => 'Técnico', 'email' => $this->tecnico->email, 'rol' => 'tecnico', 'whatsapp' => '12',
    ])->assertSessionHasErrors('whatsapp');
});

// ------------------------------------------------------------------ Lista de compras (Nueva compra)

test('la lista: agregar para el stock, cambiar unidades y proveedor, y quitar', function () {
    ocComo($this->socio)->post(route('panel.compras.lista.agregar'), ['articulo_inventario_id' => $this->bateria->id, 'cantidad' => 2])->assertSessionHasNoErrors();
    ocComo($this->socio)->post(route('panel.compras.lista.agregar'), ['descripcion' => 'Pegamento B7000', 'cantidad' => 1])->assertSessionHasNoErrors();
    [$bateria, $pegamento] = Faltante::query()->orderBy('id')->get()->all();

    ocComo($this->socio)->put(route('panel.compras.lista.editar', $bateria), ['cantidad' => 3, 'proveedor_id' => $this->proveedor->id])->assertSessionHasNoErrors();
    expect($bateria->fresh()->cantidad)->toBe(3)->and($bateria->fresh()->proveedor_id)->toBe($this->proveedor->id);

    ocComo($this->socio)->delete(route('panel.compras.lista.quitar', $pegamento))->assertSessionHasNoErrors();
    expect(Faltante::query()->find($pegamento->id))->toBeNull()->and(OrdenesCompra::abierta())->toHaveCount(1);
    // Lo pedido por una orden no se borra: queda descartado (la orden ve en qué quedó).
    ocPedidos();
    $deOrden = Faltante::query()->whereNotNull('orden_id')->first();
    ocComo($this->socio)->delete(route('panel.compras.lista.quitar', $deOrden))->assertSessionHasNoErrors();
    expect($deOrden->fresh()->estado)->toBe('descartado');

    ocComo($this->tecnico)->post(route('panel.compras.lista.agregar'), ['descripcion' => 'Algo', 'cantidad' => 1])->assertForbidden();
    // La compra ya hecha (con comprobante) se anota aparte.
    ocComo($this->socio)->get(route('panel.compras.anotar'))->assertOk()->assertInertia(fn ($p) => $p->component('Compras/Anotar')->missing('pedidos'));
    ocComo($this->tecnico)->get(route('panel.compras.anotar'))->assertForbidden();
});

test('tomarla en efectivo: se le da plata de la caja y de una cuenta, todo a rendir; anular la devuelve a las dos', function () {
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    Tesoreria::ingreso(['importe' => '50000', 'medio' => $banco->medio, 'cuenta_financiera_id' => $banco->id, 'concepto' => 'Fondo'], $this->admin);
    ocPedidos();

    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'efectivo'])->assertSessionHasErrors('origenes');
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'efectivo', 'tomada_por' => $this->tecnico->id,
        'origenes' => [['cuenta_financiera_id' => null, 'importe' => '20000'], ['cuenta_financiera_id' => $banco->id, 'importe' => '15000']]])
        ->assertRedirect()->assertSessionHasNoErrors();

    $oc = OrdenCompra::query()->sole();
    $retiro = $oc->retiro;
    expect($oc->medio)->toBe('efectivo')
        ->and((float) $retiro->importe)->toBe(35000.0)
        ->and($retiro->user_id)->toBe($this->tecnico->id)
        ->and(CajaMovimiento::query()->where('tipo', 'retiro_personal')->count())->toBe(2)
        ->and(Cuentas::saldo($banco->id))->toBe('35000.00');
    ocConsistente();

    ocComo($this->socio)->post(route('panel.compras.ordenes.anular', $oc), ['motivo' => 'Al final no se sale'])->assertSessionHasNoErrors();
    expect($retiro->fresh()->estado())->toBe('anulado')
        ->and(Cuentas::saldo($banco->id))->toBe('50000.00')
        ->and(CajaMovimiento::query()->where('tipo', 'reversion')->count())->toBe(2);
    ocConsistente();
});

test('tomarla por transferencia no mueve plata; al cerrar se anota de qué cuenta salió y lo demás queda en Por pagar', function () {
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    Tesoreria::ingreso(['importe' => '50000', 'medio' => $banco->medio, 'cuenta_financiera_id' => $banco->id, 'concepto' => 'Fondo'], $this->admin);
    ocComo($this->socio)->post(route('panel.compras.lista.agregar'), ['articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'proveedor_id' => $this->proveedor->id]);
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'transferencia'])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    expect($oc->retiro_caja_id)->toBeNull()->and(CajaMovimiento::query()->where('tipo', 'retiro_personal')->count())->toBe(0);

    $item = $oc->items()->sole();
    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), [
        'pagos' => [['cuenta_financiera_id' => $banco->id, 'importe' => '10000']],
        'items' => [$item->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'costo_unitario' => '12000',
            'proveedor_id' => $this->proveedor->id]],
    ])->assertSessionHasNoErrors();

    expect($oc->fresh()->pago)->toBe('cuentas')
        ->and($this->bateria->fresh()->stock)->toBe(1)
        ->and(Cuentas::saldo($banco->id))->toBe('40000.00')
        ->and(Compras::pendientes($this->proveedor->id, true)->sum(fn ($c) => (float) $c['pendiente']))->toBe(2000.0);
    ocConsistente();
});

test('un pedido de cliente suma lo que le falta a la lista; al comprarlo entra al stock y queda apartado para el pedido', function () {
    $cliente = Cliente::create(['nombre' => 'Lucía', 'apellido' => 'Pérez']);
    $vendedor = e17Usuario('vendedor');
    ocComo($vendedor)->post(route('panel.pedidos.store'), ['cliente_id' => $cliente->id,
        'lineas' => [['id' => $this->bateria->id, 'cantidad' => 2, 'precio' => '25000']]])->assertSessionHasNoErrors();
    $pedido = Pedido::query()->sole();

    ocComo($this->socio)->post(route('panel.pedidos.a_la_lista', $pedido))->assertSessionHasNoErrors();
    // Dos veces no: ya está en la lista.
    ocComo($this->socio)->post(route('panel.pedidos.a_la_lista', $pedido))->assertSessionHasErrors('pedido');
    $f = Faltante::query()->sole();
    expect($f->cantidad)->toBe(2)->and($f->pedido_item_id)->toBe($pedido->items()->sole()->id);

    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'efectivo', 'origenes' => [['importe' => '30000']]])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    $item = $oc->items()->sole();
    expect(OrdenesCompra::texto('Lista', $oc->items))->toContain("(pedido {$pedido->numero})");

    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['vuelto' => '6000',
        'items' => [$item->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 2, 'costo_unitario' => '12000',
            'proveedor_id' => $this->proveedor->id]],
    ])->assertSessionHasNoErrors();

    expect($item->fresh()->destino)->toBe('pedido')
        ->and($this->bateria->fresh()->stock)->toBe(2)
        ->and($pedido->items()->sole()->reservado)->toBe(2)
        ->and($oc->fresh()->pago)->toBe('retiro');
    ocConsistente();
});

// ------------------------------------------------------------------ Pedidos y órdenes a la lista vigente o en curso; solo locales

function ocPedidoNuevo(User $u, array $extra = []): mixed
{
    $cliente = Cliente::query()->firstOrCreate(['nombre' => 'Lucía', 'apellido' => 'Pérez']);

    return ocComo($u)->post(route('panel.pedidos.store'), $extra + ['cliente_id' => $cliente->id,
        'lineas' => [['id' => test()->bateria->id, 'cantidad' => 2, 'precio' => '25000']]]);
}

test('al crear un pedido, sin seña, lo que falta va a la lista abierta con la casilla; sin ella, no', function () {
    $vendedor = e17Usuario('vendedor');
    ocPedidoNuevo($vendedor, ['a_la_lista' => false])->assertSessionHasNoErrors();
    expect(Faltante::query()->count())->toBe(0);

    ocPedidoNuevo($vendedor, ['a_la_lista' => true])->assertSessionHasNoErrors();
    $f = Faltante::query()->sole();
    expect($f->cantidad)->toBe(2)->and($f->pedido_item_id)->not->toBeNull()->and($f->estado)->toBe('pendiente');

    // El vendedor manda lo que falta de un pedido a la lista, pero no la toma ni la cierra.
    $otro = Pedido::query()->orderBy('id')->first();
    ocComo($vendedor)->post(route('panel.pedidos.a_la_lista', $otro))->assertSessionHasNoErrors();
    ocComo($vendedor)->post(route('panel.compras.ordenes.store'), ['medio' => 'transferencia'])->assertForbidden();
    ocComo(e17Usuario('asistente'))->post(route('panel.pedidos.a_la_lista', $otro))->assertForbidden();
});

test('a una orden de compra en curso: desde un pedido nuevo y desde una orden; una cerrada se rechaza', function () {
    ocComo($this->socio)->post(route('panel.compras.lista.agregar'), ['descripcion' => 'Pegamento', 'cantidad' => 1])->assertSessionHasNoErrors();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'transferencia'])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    expect(OrdenesCompra::enCurso())->toBe([['id' => $oc->id, 'numero' => $oc->numero, 'tiene' => 'Socia']]);

    ocPedidoNuevo(e17Usuario('vendedor'), ['a_la_lista' => true, 'orden_compra_id' => $oc->id])->assertSessionHasNoErrors();
    ocComo($this->tecnico)->post(route('panel.ordenes.pedir_repuesto', $this->orden), ['descripcion' => 'Flex', 'cantidad' => 1, 'orden_compra_id' => $oc->id])
        ->assertSessionHasNoErrors();

    expect($oc->items()->count())->toBe(3)
        ->and($oc->items()->whereNotNull('pedido_item_id')->count())->toBe(1)
        ->and($oc->items()->where('orden_id', $this->orden->id)->count())->toBe(1)
        ->and(Faltante::query()->where('estado', 'pedido')->count())->toBe(3)
        ->and(OrdenesCompra::abierta())->toHaveCount(0);
    ocComo($this->tecnico)->get(route('panel.ordenes.show', $this->orden))->assertInertia(fn ($p) => $p->where('orden.compras_en_curso.0.numero', $oc->numero));

    ocComo($this->socio)->post(route('panel.compras.ordenes.anular', $oc), ['motivo' => 'Se canceló la salida'])->assertSessionHasNoErrors();
    ocComo($this->tecnico)->post(route('panel.ordenes.pedir_repuesto', $this->orden), ['descripcion' => 'Otro', 'cantidad' => 1, 'orden_compra_id' => $oc->id])
        ->assertSessionHasErrors('orden_compra_id');
    expect(Faltante::query()->where('descripcion', 'Otro')->exists())->toBeFalse();
});

test('en la lista solo van proveedores locales: un importador se rechaza y el preferido importador queda vacío', function () {
    $importador = Proveedor::create(['nombre' => 'IMPORTADORA', 'activo' => true, 'categoria' => 'importador']);
    $this->bateria->proveedores()->attach($importador->id, ['preferido' => true]);

    ocComo($this->socio)->post(route('panel.compras.lista.agregar'), ['descripcion' => 'Algo', 'cantidad' => 1, 'proveedor_id' => $importador->id])
        ->assertSessionHasErrors('proveedor_id');
    ocComo($this->socio)->post(route('panel.compras.lista.agregar'), ['articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1])->assertSessionHasNoErrors();
    $f = Faltante::query()->sole();
    expect($f->proveedor_id)->toBeNull();
    ocComo($this->socio)->put(route('panel.compras.lista.editar', $f), ['proveedor_id' => $importador->id])->assertSessionHasErrors('proveedor_id');

    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'transferencia'])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['items' => [$oc->items()->sole()->id => [
        'resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'costo_unitario' => '1000', 'proveedor_id' => $importador->id,
    ]]])->assertSessionHasErrors();
    expect($oc->fresh()->estado)->toBe('en_curso');
});

// ------------------------------------------------------------------ Historial, texto para pasar, aviso a todos y carga a la orden

test('tomarla para otra persona sin WhatsApp: queda a su nombre, el detalle trae la lista para copiar y todos reciben el aviso sin importes', function () {
    $asistente = e17Usuario('asistente', ['name' => 'Asistente']);
    ocPedidos();
    Faltante::query()->where('descripcion', 'Flex de carga A13')->update(['proveedor_id' => $this->proveedor->id]);
    // El asistente no ve el inventario: no puede llevar efectivo a rendir, pero sí salir a comprar por transferencia.
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['tomada_por' => $asistente->id, 'efectivo' => '30000'])->assertSessionHasErrors('tomada_por');
    expect(OrdenCompra::query()->count())->toBe(0);
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['tomada_por' => $this->tecnico->id, 'efectivo' => '30000'])
        ->assertSessionHasNoErrors()->assertRedirect(route('panel.compras.ordenes.show', OrdenCompra::query()->sole()));
    $oc = OrdenCompra::query()->sole();
    expect($oc->tomada_por)->toBe($this->tecnico->id);

    ocComo($this->socio)->get(route('panel.compras.ordenes.show', $oc))->assertInertia(fn ($p) => $p
        ->where('texto_para_pasar', fn (string $t) => str_contains($t, "Orden de compra {$oc->numero} · la tiene Técnico")
            && str_contains($t, 'Flex de carga A13') && str_contains($t, 'CASA DE REPUESTOS') && str_contains($t, 'llevás $ 30.000')));

    // Aviso en la campanita de todos (menos quien la puso en curso, que no es programador), sin importes.
    $avisados = DB::table('notificaciones')->where('tipo', 'orden_compra_tomada')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    expect($avisados)->toContain($asistente->id, $this->tecnico->id, $this->admin->id)->not->toContain($this->socio->id);
    $datos = json_decode((string) DB::table('notificaciones')->where('user_id', $this->tecnico->id)->value('datos'), true);
    expect($datos)->toBe(['numero' => $oc->numero, 'tiene' => 'Técnico', 'medio' => null, 'renglones' => 2]);
    ocComo($asistente)->getJson(route('panel.notificaciones.recientes'))->assertOk()
        ->assertJsonFragment(['orden_compra_id' => $oc->id, 'numero' => $oc->numero, 'texto' => 'la tomó Técnico para salir a comprar · 2 renglones']);
});

test('el aviso de la orden de compra tomada no se manda si está desactivado en la configuración', function () {
    Ajuste::guardar(TiposNotificacion::AJUSTE, [TiposNotificacion::COMPRA_TOMADA => ['activa' => false]]);
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'transferencia'])->assertSessionHasNoErrors();
    expect(DB::table('notificaciones')->where('tipo', 'orden_compra_tomada')->count())->toBe(0);
});

test('historial de órdenes de compra: filtra por estado, el total lo ve quien ve precios y sin compras no se entra', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'transferencia'])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    [$bateria, $flex] = $oc->items()->get()->all();
    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['items' => [
        $bateria->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 2, 'costo_unitario' => '12000',
            'proveedor_id' => $this->proveedor->id, 'destino' => 'inventario'],
        $flex->id => ['resultado' => 'no_comprado'],
    ]])->assertSessionHasNoErrors();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'transferencia'])->assertSessionHasNoErrors();

    ocComo($this->socio)->get(route('panel.compras.ordenes.index'))->assertOk()->assertInertia(fn ($p) => $p
        ->component('Compras/Ordenes')->has('ordenes.data', 2)
        ->where('ordenes.data.1.numero', $oc->numero)->where('ordenes.data.1.total', '24000.00')
        ->where('ordenes.data.1.comprados', 1)->where('ordenes.data.1.renglones', 2));
    ocComo($this->socio)->get(route('panel.compras.ordenes.index', ['estado' => 'en_curso']))->assertInertia(fn ($p) => $p
        ->has('ordenes.data', 1)->where('ordenes.data.0.estado', 'en_curso'));
    ocComo($this->tecnico)->get(route('panel.compras.ordenes.index'))->assertForbidden();
});

test('comprado para la orden pero cargado al inventario: la ficha lo avisa y el socio lo carga a la orden con el costo real', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'transferencia'])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    [$bateria, $flex] = $oc->items()->get()->all();
    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['items' => [
        $bateria->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'costo_unitario' => '12000',
            'proveedor_id' => $this->proveedor->id, 'destino' => 'inventario'],
        $flex->id => ['resultado' => 'no_comprado'],
    ]])->assertSessionHasNoErrors();
    expect($this->bateria->fresh()->stock)->toBe(1)->and(OrdenRepuesto::query()->where('orden_id', $this->orden->id)->count())->toBe(0);

    ocComo($this->tecnico)->get(route('panel.ordenes.show', $this->orden))->assertInertia(fn ($p) => $p
        ->where('orden.pedidos_compra.0.texto', "Comprado, quedó en el inventario ({$oc->numero}): falta cargarlo a la orden")
        ->where('orden.pedidos_compra.0.falta_cargar', $bateria->id));

    ocComo($this->tecnico)->post(route('panel.compras.ordenes.a_la_orden', $bateria))->assertForbidden();
    ocComo($this->socio)->post(route('panel.compras.ordenes.a_la_orden', $bateria))->assertSessionHasNoErrors();

    $repuesto = OrdenRepuesto::query()->where('orden_id', $this->orden->id)->sole();
    expect((float) $repuesto->costo_unitario)->toBe(12000.0)
        ->and($this->bateria->fresh()->stock)->toBe(0)
        ->and($bateria->fresh()->destino)->toBe('orden');
    ocComo($this->tecnico)->get(route('panel.ordenes.show', $this->orden))->assertInertia(fn ($p) => $p
        ->where('orden.pedidos_compra.0.texto', "Comprado y cargado en la orden ({$oc->numero})")
        ->where('orden.pedidos_compra.0.falta_cargar', null));

    // No se carga dos veces.
    ocComo($this->socio)->post(route('panel.compras.ordenes.a_la_orden', $bateria))->assertSessionHasErrors('item');
    expect(OrdenRepuesto::query()->where('orden_id', $this->orden->id)->count())->toBe(1);
    ocConsistente();
});

test('asignarla a otra persona con efectivo: queda en curso a su nombre; sin de dónde sale el efectivo no se crea nada', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['tomada_por' => $this->tecnico->id, 'enviada' => true, 'medio' => 'efectivo', 'origenes' => []])
        ->assertSessionHasErrors('origenes');
    expect(OrdenCompra::query()->count())->toBe(0)->and(Faltante::query()->where('estado', 'pendiente')->count())->toBe(2);

    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['tomada_por' => $this->tecnico->id, 'enviada' => true, 'medio' => 'efectivo',
        'origenes' => [['cuenta_financiera_id' => null, 'importe' => '15000']]])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    expect($oc->estado)->toBe('en_curso')
        ->and($oc->tomada_por)->toBe($this->tecnico->id)
        ->and($oc->enviada_por)->toBe($this->socio->id)
        ->and(RetiroCaja::query()->sole()->user_id)->toBe($this->tecnico->id);
    ocConsistente();
});

// ------------------------------------------------------------------ C2: cerrar en efectivo con plata de otras cuentas o de un socio

test('al cerrar en efectivo, lo gastado de más sale de otra cuenta de efectivo y del bolsillo de un socio', function () {
    $fuerte = Cuentas::crearCuenta(['nombre' => 'Caja fuerte', 'tipo' => 'efectivo'], $this->admin);
    Tesoreria::ingreso(['importe' => '50000', 'medio' => 'efectivo', 'cuenta_financiera_id' => $fuerte->id, 'concepto' => 'Fondo'], $this->admin);
    $ana = Socios::crear('Ana', $this->admin);
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'efectivo', 'origenes' => [['importe' => '20000']]])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    [$bateria, $flex] = $oc->items()->orderBy('id')->get()->all();
    $items = [$bateria->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'costo_unitario' => '30000',
        'proveedor_id' => $this->proveedor->id], $flex->id => ['resultado' => 'no_comprado']];

    // Sin la plata extra no alcanza lo que se llevó.
    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['items' => $items])->assertSessionHasErrors();
    // Una cuenta que no es de efectivo no se acepta como efectivo.
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['items' => $items,
        'extras' => [['tipo' => 'cuenta', 'cuenta_financiera_id' => $banco->id, 'importe' => '10000']]])->assertSessionHasErrors('extras.0.cuenta_financiera_id');

    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['items' => $items, 'vuelto' => '0', 'extras' => [
        ['tipo' => 'cuenta', 'cuenta_financiera_id' => $fuerte->id, 'importe' => '6000'],
        ['tipo' => 'socio', 'socio_id' => $ana->id, 'modo' => 'devolver', 'importe' => '4000'],
    ]])->assertSessionHasNoErrors();

    $retiro = RetiroCaja::query()->sole();
    expect($oc->fresh()->estado)->toBe('cerrada')
        ->and(Dinero::normalizar($retiro->getRawOriginal('importe')))->toBe('30000.00')
        ->and($retiro->fresh()->rendido_at)->not->toBeNull()
        ->and(Cuentas::saldo($fuerte->id))->toBe('44000.00')
        ->and(Bolsillo::deudas())->toBe([$ana->id => '4000.00'])
        ->and($bateria->fresh()->resultado)->toBe('comprado')
        ->and(Dinero::normalizar((string) $bateria->fresh()->costo_unitario))->toBe('30000.00');
    // La cuenta interna del bolsillo queda en cero.
    expect(Cuentas::saldo(Bolsillo::id()))->toBe('0.00');
    ocConsistente();
});

// ------------------------------------------------------------------ C1: sumar a una compra en curso lo que no estaba en la lista

test('a una compra en curso se le suma lo comprado de más y se cierra junto con lo demás', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'efectivo', 'origenes' => [['importe' => '50000']]])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();

    ocComo($this->socio)->post(route('panel.compras.ordenes.items.store', $oc), ['cantidad' => 2])->assertSessionHasErrors('descripcion');
    ocComo($this->socio)->post(route('panel.compras.ordenes.items.store', $oc), ['articulo_inventario_id' => $this->bateria->id, 'cantidad' => 2])
        ->assertSessionHasNoErrors();
    $extra = $oc->items()->reorder('id', 'desc')->firstOrFail();
    expect($oc->items()->count())->toBe(3)->and($extra->cantidad_pedida)->toBe(2)
        ->and($extra->faltante->estado)->toBe('pedido')
        // No queda nada en la lista abierta: fue directo a esta compra.
        ->and(OrdenesCompra::abierta())->toHaveCount(0);

    $items = $oc->items()->orderBy('id')->get()->mapWithKeys(fn ($i) => [$i->id => $i->id === $extra->id
        ? ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 2, 'costo_unitario' => '10000', 'proveedor_id' => $this->proveedor->id]
        : ['resultado' => 'no_comprado']])->all();
    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['items' => $items, 'vuelto' => '30000'])->assertSessionHasNoErrors();

    expect($oc->fresh()->estado)->toBe('cerrada')->and($this->bateria->fresh()->stock)->toBe(2);
    ocConsistente();
});

test('no se suma nada a una compra cerrada o anulada, ni lo hace quien no registra compras', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), [])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();

    ocComo($this->tecnico)->post(route('panel.compras.ordenes.items.store', $oc), ['descripcion' => 'Pegamento', 'cantidad' => 1])->assertForbidden();
    ocComo($this->socio)->post(route('panel.compras.ordenes.anular', $oc), ['motivo' => 'No se salió a comprar'])->assertSessionHasNoErrors();
    ocComo($this->socio)->post(route('panel.compras.ordenes.items.store', $oc), ['descripcion' => 'Pegamento', 'cantidad' => 1])
        ->assertSessionHasErrors('orden_compra_id');

    expect($oc->items()->count())->toBe(2)->and(Faltante::query()->where('descripcion', 'Pegamento')->count())->toBe(0);
});

test('al tomarla en efectivo se ofrecen las cuentas de efectivo creadas a mano y se saca plata de varias', function () {
    $cajon = Cuentas::crearCuenta(['nombre' => 'Cajón', 'tipo' => 'efectivo'], $this->admin);
    $fuerte = Cuentas::crearCuenta(['nombre' => 'Caja fuerte', 'tipo' => 'efectivo'], $this->admin);
    foreach ([$cajon, $fuerte] as $c) {
        Tesoreria::ingreso(['importe' => '30000', 'medio' => $c->medio, 'cuenta_financiera_id' => $c->id, 'concepto' => 'Fondo'], $this->admin);
    }
    ocPedidos();

    ocComo($this->socio)->get(route('panel.compras.create'))->assertInertia(fn ($p) => $p->component('Compras/Create')
        ->where('cuentas', fn ($cuentas) => collect($cuentas)->pluck('valor')->intersect([(string) $cajon->id, (string) $fuerte->id])->count() === 2));

    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['medio' => 'efectivo',
        'origenes' => [['cuenta_financiera_id' => $cajon->id, 'importe' => '10000'], ['cuenta_financiera_id' => $fuerte->id, 'importe' => '5000']]])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect((float) OrdenCompra::query()->sole()->retiro->importe)->toBe(15000.0)
        ->and(Cuentas::saldo($cajon->id))->toBe('20000.00')
        ->and(Cuentas::saldo($fuerte->id))->toBe('25000.00');
    ocConsistente();
});

test('en la orden de compra cerrada, el proveedor de lo comprado pasa a ser el favorito del artículo', function () {
    // La batería tenía otro proveedor favorito.
    DB::table('articulo_proveedor')->insert(['articulo_inventario_id' => $this->bateria->id, 'proveedor_id' => $this->proveedor->id, 'preferido' => true,
        'created_at' => now(), 'updated_at' => now()]);
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), [])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    [$bateria, $flex] = $oc->items()->get()->all();
    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), [
        'pago' => 'cuentas', 'pagos' => [],
        'items' => [
            $bateria->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'costo_unitario' => '12000',
                'proveedor_id' => $this->otroProveedor->id, 'destino' => 'inventario'],
            $flex->id => ['resultado' => 'no_comprado'],
        ],
    ])->assertSessionHasNoErrors();

    $renglon = fn () => collect(ocComo($this->socio)->get(route('panel.compras.ordenes.show', $oc))->assertOk()
        ->viewData('page')['props']['items'])->firstWhere('id', $bateria->id);
    $favorito = fn () => $renglon()['favorito'];
    $preferido = fn () => DB::table('articulo_proveedor')->where('articulo_inventario_id', $this->bateria->id)->where('preferido', true)->pluck('proveedor_id')->all();
    expect($favorito())->toBeFalse()
        // «Ver en el inventario» para quien no edita la ficha: el listado buscando el artículo.
        ->and($renglon()['articulo'])->toMatchArray(['categoria' => 'bateria', 'buscar' => 'SAMSUNG A13']);

    // Alcanza con registrar compras (el socio no edita el inventario). El técnico no registra compras; lo no comprado no tiene proveedor que elegir.
    ocComo($this->tecnico)->post(route('panel.compras.ordenes.favorito', $bateria))->assertForbidden();
    ocComo($this->socio)->post(route('panel.compras.ordenes.favorito', $flex))->assertSessionHasErrors('item');

    ocComo($this->socio)->post(route('panel.compras.ordenes.favorito', $bateria))->assertSessionHasNoErrors();
    expect($preferido())->toBe([$this->otroProveedor->id])
        ->and($favorito())->toBeTrue();
});

test('volvió más vuelto del esperado: sin confirmar se rechaza; confirmado, el retiro queda rendido y la diferencia entra como sobrante', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['tomada_por' => $this->tecnico->id, 'efectivo' => '30000'])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    [$bateria, $flex] = $oc->items()->get()->all();
    $items = [
        $bateria->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'costo_unitario' => '12000',
            'precio_venta' => '22000', 'proveedor_id' => $this->proveedor->id, 'destino' => 'orden'],
        $flex->id => ['resultado' => 'no_comprado'],
    ];

    // Esperado: 30.000 − 12.000 = 18.000; volvieron 18.500.
    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['pago' => 'retiro', 'vuelto' => '18500', 'items' => $items])
        ->assertSessionHasErrors('lineas');
    expect($oc->fresh()->estado)->toBe('en_curso');

    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['pago' => 'retiro', 'vuelto' => '18500', 'sobrante' => true, 'items' => $items])
        ->assertSessionHasNoErrors();

    $sobrante = CajaMovimiento::query()->where('tipo', 'ajuste')->sole();
    expect($oc->fresh()->estado)->toBe('cerrada')
        ->and(RetiroCaja::query()->sole()->estado())->toBe('rendido')
        ->and((float) $sobrante->importe)->toBe(500.0)
        ->and($sobrante->sentido)->toBe(1)
        ->and($sobrante->medio)->toBe('efectivo')
        ->and((float) CajaMovimiento::query()->where('tipo', 'rendicion_fondos')->sum('importe'))->toBe(18000.0);
    ocConsistente();
});

test('el sobrante no tapa una compra mayor que lo que se llevó', function () {
    ocPedidos();
    ocComo($this->socio)->post(route('panel.compras.ordenes.store'), ['tomada_por' => $this->tecnico->id, 'efectivo' => '10000'])->assertSessionHasNoErrors();
    $oc = OrdenCompra::query()->sole();
    [$bateria, $flex] = $oc->items()->get()->all();

    ocComo($this->socio)->post(route('panel.compras.ordenes.cerrar', $oc), ['pago' => 'retiro', 'vuelto' => '100', 'sobrante' => true, 'items' => [
        $bateria->id => ['resultado' => 'comprado', 'articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'costo_unitario' => '12000',
            'precio_venta' => '22000', 'proveedor_id' => $this->proveedor->id, 'destino' => 'orden'],
        $flex->id => ['resultado' => 'no_comprado'],
    ]])->assertSessionHasErrors('lineas');

    expect(CajaMovimiento::query()->where('tipo', 'ajuste')->exists())->toBeFalse()
        ->and($oc->fresh()->estado)->toBe('en_curso');
});

test('en la lista de compras se asigna la orden al agregar o después; solo órdenes abiertas', function () {
    ocComo($this->socio)->post(route('panel.compras.lista.agregar'), ['articulo_inventario_id' => $this->bateria->id, 'cantidad' => 1, 'orden' => $this->orden->numero])
        ->assertSessionHasNoErrors();
    $f = Faltante::query()->latest('id')->firstOrFail();
    expect($f->orden_id)->toBe($this->orden->id);

    ocComo($this->socio)->post(route('panel.compras.lista.agregar'), ['descripcion' => 'Flex de carga', 'cantidad' => 1, 'orden' => '999999'])->assertSessionHasErrors('orden');

    $suelto = Faltante::query()->create(['descripcion' => 'Pegamento', 'cantidad' => 1, 'estado' => 'pendiente', 'user_id' => $this->socio->id]);
    ocComo($this->socio)->put(route('panel.compras.lista.editar', $suelto), ['orden' => $this->orden->numero])->assertSessionHasNoErrors();
    expect($suelto->fresh()->orden_id)->toBe($this->orden->id);
    ocComo($this->socio)->put(route('panel.compras.lista.editar', $suelto), ['orden' => ''])->assertSessionHasNoErrors();
    expect($suelto->fresh()->orden_id)->toBeNull();

    $this->orden->forceFill(['estado' => 'entregado'])->save();
    ocComo($this->socio)->put(route('panel.compras.lista.editar', $suelto), ['orden' => $this->orden->numero])->assertSessionHasErrors('orden');
    expect($suelto->fresh()->orden_id)->toBeNull();
});
