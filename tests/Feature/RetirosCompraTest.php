<?php

/**
 * Retiros de caja para comprar: el retiro queda a nombre de quien se lleva el dinero; esa persona (o un socio) carga lo
 * comprado, que entra al inventario (sin cambiar el costo actual del artículo) y, si va en una orden, se usa ahí con el
 * costo real de la compra. El socio rinde el resto. Una compra cargada por error se revierte.
 */

use App\Models\ArticuloInventario;
use App\Models\GastoCategoria;
use App\Models\InventarioMovimiento;
use App\Models\Proveedor;
use App\Models\RetiroCaja;
use App\Models\RetiroRendicion;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vendedora']);
    $this->otro = e17Usuario('vendedor', ['name' => 'Otro vendedor']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico']);
    $this->socio = e17Usuario('socio', ['name' => 'Socia']);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => 'efectivo', 'concepto' => 'Fondo inicial'], $this->admin);
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => 2, 'activo' => true]);
    Costos::registrar('articulo', $this->modulo->id, '6000', $this->admin);
});

function rcpComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Retiro de $importe cargado por el vendedor a nombre de $responsable. */
function rcpRetiro(User $responsable, string $importe = '20000'): RetiroCaja
{
    rcpComo(test()->vendedor)->post(route('panel.caja_dia.retiros.store'), ['importe' => $importe, 'motivo' => 'Comprar repuestos',
        'responsable_id' => $responsable->id])->assertSessionHasNoErrors();

    return RetiroCaja::query()->latest('id')->firstOrFail();
}

function rcpComprar(User $u, RetiroCaja $r, array $lineas): mixed
{
    return rcpComo($u)->post(route('panel.caja_dia.retiros.compra', $r), ['lineas' => $lineas]);
}

function rcpConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

/** Debe y haber de las líneas del asiento de una fila de rendición, por clave de cuenta. */
function rcpAsiento(int $filaId): array
{
    $asiento = DB::table('asientos')->where('origen_clave', "rendicion:{$filaId}")->first();
    expect($asiento)->not->toBeNull();

    return DB::table('asiento_lineas as l')->join('cuentas_contables as c', 'c.id', '=', 'l.cuenta_id')->where('l.asiento_id', $asiento->id)
        ->get(['c.clave', 'l.debe', 'l.haber'])->mapWithKeys(fn ($l) => [$l->clave => [(float) $l->debe, (float) $l->haber]])->all();
}

test('el retiro queda a nombre de quien se lleva el dinero; quien lo cargó queda en la caja', function () {
    $r = rcpRetiro($this->tecnico);

    expect($r->user_id)->toBe($this->tecnico->id)
        ->and($r->movimiento->user_id)->toBe($this->vendedor->id)
        ->and($r->movimiento->concepto)->toContain('Técnico (cargó Vendedora)');

    // Sin rol o con la cuenta desactivada no se puede.
    $sinRol = User::factory()->create();
    $inactivo = e17Usuario('tecnico');
    $inactivo->forceFill(['activo' => false])->save();
    foreach ([$sinRol, $inactivo] as $u) {
        rcpComo($this->vendedor)->post(route('panel.caja_dia.retiros.store'), ['importe' => '100', 'motivo' => 'Compra', 'responsable_id' => $u->id])
            ->assertSessionHasErrors('responsable_id');
    }
});

test('la compra entra al inventario sin cambiar el costo del artículo y va a Mercaderías contra Fondos a rendir', function () {
    $r = rcpRetiro($this->tecnico);

    rcpComprar($this->tecnico, $r, [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 3, 'importe' => '15000']])->assertSessionHasNoErrors();

    $compra = RetiroRendicion::query()->where('tipo', 'mercaderia')->sole();
    expect($this->modulo->fresh()->stock)->toBe(5)
        ->and(InventarioMovimiento::query()->where('tipo', 'ingreso_mercaderia')->where('inventariable_id', $this->modulo->id)->sole()->cantidad)->toBe(3)
        ->and(Costos::actual('articulo', $this->modulo->id))->toBe('6000.00')
        ->and($r->fresh()->estado())->toBe('pendiente');

    rcpConsistente();
    expect(rcpAsiento($compra->id))->toBe(['mercaderias' => [15000.0, 0.0], 'fondos_a_rendir' => [0.0, 15000.0]]);
});

test('la compra para una orden se usa en ella con el costo real; el stock queda igual', function () {
    $orden = e17Orden($this->admin);
    rcpComo($this->admin)->post(route('panel.ordenes.estado', $orden), ['estado' => 'en_diagnostico'])->assertSessionHasNoErrors();
    $r = rcpRetiro($this->tecnico);

    rcpComprar($this->tecnico, $r, [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 2, 'importe' => '18000', 'orden_id' => $orden->id, 'prueba' => true]])
        ->assertSessionHasNoErrors();

    $repuesto = $orden->repuestos()->sole();
    expect($repuesto->estado)->toBe('prueba')
        ->and($repuesto->cantidad)->toBe(2)
        ->and(Dinero::normalizar((string) $repuesto->getRawOriginal('costo_unitario')))->toBe('9000.00')
        ->and($this->modulo->fresh()->stock)->toBe(2)
        ->and(RetiroRendicion::query()->where('tipo', 'mercaderia')->sole()->orden_repuesto_id)->toBe($repuesto->id);

    // El vendedor no trabaja órdenes: no puede asignar la compra a una.
    $r2 = rcpRetiro($this->vendedor);
    rcpComprar($this->vendedor, $r2, [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'importe' => '100', 'orden_id' => $orden->id]])
        ->assertSessionHasErrors('lineas.0.orden_id');
});

test('alta rápida: el artículo nuevo nace sin stock y la compra lo suma', function () {
    $r = rcpRetiro($this->tecnico);

    $id = rcpComo($this->tecnico)->postJson(route('panel.caja_dia.retiros.articulo_nuevo', $r), [
        'categoria' => 'insumo', 'nombre' => 'Flux de soldar', 'precio_venta' => '0', 'stock' => 50, 'stock_minimo' => 0, 'en_camino' => 0,
    ])->assertOk()->json('id');

    expect(ArticuloInventario::find($id)->stock)->toBe(0);
    rcpComprar($this->tecnico, $r, [['articulo_inventario_id' => $id, 'cantidad' => 4, 'importe' => '8000']])->assertSessionHasNoErrors();
    expect(ArticuloInventario::find($id)->stock)->toBe(4);

    // Otro vendedor no da de alta artículos con un retiro ajeno.
    rcpComo($this->otro)->postJson(route('panel.caja_dia.retiros.articulo_nuevo', $r), ['categoria' => 'insumo', 'nombre' => 'Otro',
        'precio_venta' => '0', 'stock' => 0, 'stock_minimo' => 0, 'en_camino' => 0])->assertForbidden();
});

test('solo quien se llevó el dinero o un socio cargan lo comprado, sin pasar lo retirado', function () {
    $r = rcpRetiro($this->tecnico, '10000');
    $linea = fn (string $importe) => [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'importe' => $importe]];

    rcpComprar($this->otro, $r, $linea('1000'))->assertForbidden();
    rcpComprar($this->tecnico, $r, $linea('10000,01'))->assertSessionHasErrors('lineas');
    rcpComprar($this->socio, $r, $linea('4000'))->assertSessionHasNoErrors();
    rcpComprar($this->tecnico, $r, $linea('7000'))->assertSessionHasErrors('lineas'); // quedan 6000
    expect($this->modulo->fresh()->stock)->toBe(3);
});

test('el socio rinde lo que falta; si lo comprado cubre todo, solo cierra la rendición', function () {
    $categoria = GastoCategoria::query()->where('activo', true)->firstOrFail();
    $r = rcpRetiro($this->tecnico, '10000');
    rcpComprar($this->tecnico, $r, [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'importe' => '7000']])->assertSessionHasNoErrors();

    rcpComo($this->socio)->post(route('panel.caja_dia.retiros.rendir', $r), ['lineas' => [['tipo' => 'devolucion', 'importe' => '10000']]])
        ->assertSessionHasErrors('lineas');
    rcpComo($this->socio)->post(route('panel.caja_dia.retiros.rendir', $r), ['lineas' => [['tipo' => 'devolucion', 'importe' => '2000'],
        ['tipo' => 'gasto', 'importe' => '1000', 'categoria_id' => $categoria->id]]])->assertSessionHasNoErrors();
    expect($r->fresh()->estado())->toBe('rendido');

    $r2 = rcpRetiro($this->tecnico, '5000');
    rcpComprar($this->tecnico, $r2, [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'importe' => '5000']])->assertSessionHasNoErrors();
    rcpComo($this->socio)->post(route('panel.caja_dia.retiros.rendir', $r2), ['lineas' => []])->assertSessionHasNoErrors();
    expect($r2->fresh()->estado())->toBe('rendido');
    rcpConsistente();
});

test('revertir una compra: vuelve de la orden, sale del stock y el asiento se invierte; con compras no se anula el retiro', function () {
    $orden = e17Orden($this->admin);
    rcpComo($this->admin)->post(route('panel.ordenes.estado', $orden), ['estado' => 'en_diagnostico'])->assertSessionHasNoErrors();
    $r = rcpRetiro($this->tecnico, '10000');
    rcpComprar($this->tecnico, $r, [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'importe' => '6500', 'orden_id' => $orden->id]])
        ->assertSessionHasNoErrors();
    $compra = RetiroRendicion::query()->where('tipo', 'mercaderia')->sole();

    rcpComo($this->socio)->post(route('panel.caja_dia.retiros.anular', $r), ['motivo' => 'Se canceló la compra'])->assertSessionHasErrors('motivo');
    rcpComo($this->tecnico)->post(route('panel.caja_dia.compras.revertir', $compra), ['motivo' => 'Cargado por error'])->assertForbidden();
    rcpComo($this->socio)->post(route('panel.caja_dia.compras.revertir', $compra), ['motivo' => 'Cargado por error'])->assertSessionHasNoErrors();

    $reversion = RetiroRendicion::query()->where('revierte_id', $compra->id)->sole();
    expect($orden->repuestos()->sole()->estado)->toBe('devuelto')
        ->and($this->modulo->fresh()->stock)->toBe(2)
        ->and(Dinero::normalizar((string) $reversion->getRawOriginal('importe')))->toBe('-6500.00');
    rcpComo($this->socio)->post(route('panel.caja_dia.compras.revertir', $compra), ['motivo' => 'Otra vez'])->assertSessionHasErrors('motivo');

    rcpConsistente();
    expect(rcpAsiento($reversion->id))->toBe(['fondos_a_rendir' => [6500.0, 0.0], 'mercaderias' => [0.0, 6500.0]]);

    // Sin compras netas, el retiro ya se puede anular.
    rcpComo($this->socio)->post(route('panel.caja_dia.retiros.anular', $r), ['motivo' => 'Se canceló la compra'])->assertSessionHasNoErrors();
});

test('el técnico con un retiro a su nombre entra a Caja del día y ve solo sus retiros; sin retiros, no entra', function () {
    rcpComo($this->tecnico)->get(route('panel.caja_dia.index'))->assertForbidden();

    rcpRetiro($this->tecnico);
    rcpComo($this->tecnico)->get(route('panel.caja_dia.index'))->assertOk()->assertInertia(fn ($p) => $p
        ->where('solo_mis_retiros', true)
        ->has('mis_retiros', 1)
        ->where('mis_retiros.0.puede_cargar_compra', true)
        ->where('pendientes', [])
        ->where('personal', []));

    rcpComo($this->tecnico)->get(route('panel'))->assertInertia(fn ($p) => $p->where('retiros_por_rendir', 1));
});

test('la compra guarda el proveedor (también en el repuesto de la orden); uno inexistente da error', function () {
    $proveedor = Proveedor::create(['nombre' => 'BYTE', 'activo' => true]);
    $orden = e17Orden($this->admin);
    rcpComo($this->admin)->post(route('panel.ordenes.estado', $orden), ['estado' => 'en_diagnostico'])->assertSessionHasNoErrors();
    $r = rcpRetiro($this->tecnico);

    rcpComprar($this->tecnico, $r, [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'importe' => '100', 'proveedor_id' => 999999]])
        ->assertSessionHasErrors('lineas.0.proveedor_id');
    rcpComprar($this->tecnico, $r, [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'importe' => '19500', 'orden_id' => $orden->id,
        'proveedor_id' => $proveedor->id]])->assertSessionHasNoErrors();

    $compra = RetiroRendicion::query()->where('tipo', 'mercaderia')->sole();
    expect($compra->proveedor_id)->toBe($proveedor->id)
        ->and($orden->repuestos()->sole()->proveedor_id)->toBe($proveedor->id);
    rcpComo($this->tecnico)->get(route('panel.caja_dia.index'))->assertInertia(fn ($p) => $p->where('mis_retiros.0.compras.0.proveedor', 'BYTE'));

    rcpComo($this->socio)->post(route('panel.caja_dia.compras.revertir', $compra), ['motivo' => 'Cargado por error'])->assertSessionHasNoErrors();
    expect(RetiroRendicion::query()->where('revierte_id', $compra->id)->sole()->proveedor_id)->toBe($proveedor->id);
});

test('desde Caja del día se buscan y dan de alta proveedores sin duplicar; el asistente no', function () {
    Proveedor::create(['nombre' => 'BYTE', 'activo' => true]);

    rcpComo($this->vendedor)->getJson(route('panel.caja_dia.proveedores.opciones', ['q' => 'by']))->assertOk()->assertJsonPath('0.nombre', 'BYTE');
    rcpComo($this->vendedor)->postJson(route('panel.caja_dia.proveedores.rapido'), ['nombre' => ' byte '])->assertOk()->assertJsonPath('creado', false);
    rcpComo($this->tecnico)->postJson(route('panel.caja_dia.proveedores.rapido'), ['nombre' => 'Casa del celular'])->assertCreated()
        ->assertJsonPath('nombre', 'CASA DEL CELULAR');
    expect(Proveedor::query()->where('nombre', 'BYTE')->count())->toBe(1);

    $asistente = e17Usuario('asistente');
    rcpComo($asistente)->getJson(route('panel.caja_dia.proveedores.opciones'))->assertForbidden();
    rcpComo($asistente)->postJson(route('panel.caja_dia.proveedores.rapido'), ['nombre' => 'Otro'])->assertForbidden();
});
