<?php

/**
 * D2: repuestos devueltos al proveedor por garantía. Desde el inventario salen del stock; desde la baja de un repuesto
 * de una orden no mueven stock. La respuesta del proveedor: repone (vuelve al stock), nota de crédito (baja la deuda)
 * o rechaza (con motivo). Se ven en Faltantes.
 */

use App\Models\ArticuloInventario;
use App\Models\GarantiaProveedor;
use App\Models\InventarioMovimiento;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Finanzas\Tesoreria;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->socio = e17Usuario('socio');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico');
    $this->prov = Proveedor::create(['nombre' => 'PROV G', 'activo' => true]);
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 15000, 'stock' => 5, 'activo' => true, 'calidad' => 'INCELL']);
    $this->modulo->proveedores()->attach($this->prov->id, ['preferido' => true, 'precio_venta' => 15000]);
});

function gpComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function gpApartar(User $u, array $datos = []): mixed
{
    return gpComo($u)->post(route('panel.garantias_proveedor.store'), $datos + ['articulo_inventario_id' => test()->modulo->id, 'cantidad' => 2, 'motivo' => 'Sin imagen']);
}

test('apartar desde el inventario saca del stock, toma el proveedor elegido y se ve en Faltantes', function () {
    gpApartar($this->socio, ['motivo' => ''])->assertSessionHasErrors('motivo');
    gpApartar($this->socio)->assertSessionHasNoErrors();

    $g = GarantiaProveedor::sole();
    expect($this->modulo->fresh()->stock)->toBe(3)
        ->and($g->proveedor_id)->toBe($this->prov->id)
        ->and($g->estado)->toBe('apartado')
        ->and(InventarioMovimiento::query()->where('tipo', 'garantia_proveedor')->sole()->cantidad)->toBe(-2);

    gpComo($this->socio)->get(route('panel.faltantes'))->assertInertia(fn ($p) => $p
        ->where('garantias.abiertas.0.articulo', fn ($v) => str_contains($v, 'A10'))
        ->where('garantias.abiertas.0.cantidad', 2));

    // No se aparta más de lo que hay.
    gpApartar($this->socio, ['cantidad' => 9])->assertSessionHasErrors();
    expect($this->modulo->fresh()->stock)->toBe(3);
});

test('repone vuelve al stock; no se responde dos veces', function () {
    gpApartar($this->socio)->assertSessionHasNoErrors();
    $g = GarantiaProveedor::sole();

    gpComo($this->socio)->post(route('panel.garantias_proveedor.resolver', $g), ['resultado' => 'repuesto'])->assertSessionHasNoErrors();
    expect($this->modulo->fresh()->stock)->toBe(5)->and($g->fresh()->estado)->toBe('repuesto');

    gpComo($this->socio)->post(route('panel.garantias_proveedor.resolver', $g), ['resultado' => 'repuesto'])->assertSessionHasErrors('resultado');
    expect($this->modulo->fresh()->stock)->toBe(5);
});

test('la nota de crédito baja la deuda con el proveedor; rechazar pide motivo y no toca el stock', function () {
    Tesoreria::movimientoProveedor($this->prov, ['tipo' => 'compra', 'importe' => '50000'], $this->admin);
    gpApartar($this->socio, ['cantidad' => 1])->assertSessionHasNoErrors();
    gpApartar($this->socio, ['cantidad' => 1])->assertSessionHasNoErrors();
    [$a, $b] = GarantiaProveedor::query()->orderBy('id')->get()->all();

    gpComo($this->socio)->post(route('panel.garantias_proveedor.resolver', $a), ['resultado' => 'nota_credito', 'importe' => ''])->assertSessionHasErrors('importe');
    gpComo($this->socio)->post(route('panel.garantias_proveedor.resolver', $a), ['resultado' => 'nota_credito', 'importe' => '9000'])->assertSessionHasNoErrors();
    expect(Tesoreria::saldoProveedor($this->prov->id)['deuda'])->toBe('41000.00')
        ->and($a->fresh()->proveedor_movimiento_id)->not->toBeNull();

    gpComo($this->socio)->post(route('panel.garantias_proveedor.resolver', $b), ['resultado' => 'rechazado'])->assertSessionHasErrors('resolucion');
    gpComo($this->socio)->post(route('panel.garantias_proveedor.resolver', $b), ['resultado' => 'rechazado', 'resolucion' => 'Golpe de uso'])->assertSessionHasNoErrors();
    expect($b->fresh()->estado)->toBe('rechazado')->and($this->modulo->fresh()->stock)->toBe(3);
});

test('el repuesto fallado de una orden se da de baja y va al proveedor sin mover stock', function () {
    $orden = e17Orden($this->admin);
    gpComo($this->admin)->post(route('panel.ordenes.estado', $orden), ['estado' => 'en_diagnostico'])->assertSessionHasNoErrors();
    gpComo($this->admin)->post(route('panel.ordenes.repuestos.store', $orden), ['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1])->assertSessionHasNoErrors();
    $r = $orden->repuestos()->sole();
    expect($this->modulo->fresh()->stock)->toBe(4);

    gpComo($this->admin)->post(route('panel.ordenes.repuestos.baja', [$orden, $r]), ['motivo' => 'Sin táctil al instalarlo', 'al_proveedor' => true])->assertSessionHasNoErrors();
    $g = GarantiaProveedor::sole();
    expect($r->fresh()->estado)->toBe('baja')
        ->and($g->origen)->toBe('orden')
        ->and($g->orden_id)->toBe($orden->id)
        ->and($this->modulo->fresh()->stock)->toBe(4);
});

test('permisos: quien gestiona faltantes aparta y responde; el técnico no; la nota de crédito exige registrar compras', function () {
    gpApartar($this->tecnico)->assertForbidden();
    gpApartar($this->vendedor, ['cantidad' => 1])->assertSessionHasNoErrors();
    $g = GarantiaProveedor::sole();
    gpComo($this->tecnico)->post(route('panel.garantias_proveedor.resolver', $g), ['resultado' => 'repuesto'])->assertForbidden();
    gpComo($this->vendedor)->post(route('panel.garantias_proveedor.resolver', $g), ['resultado' => 'nota_credito', 'importe' => '100'])->assertSessionHasErrors('resultado');
    gpComo($this->vendedor)->post(route('panel.garantias_proveedor.resolver', $g), ['resultado' => 'repuesto'])->assertSessionHasNoErrors();
});
