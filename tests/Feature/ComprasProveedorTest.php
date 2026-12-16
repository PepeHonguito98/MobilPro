<?php

/**
 * Caja, etapa C: compras de repuestos con artículos, costos y proveedor; ingreso opcional al stock; pagos que salen
 * de la caja una sola vez y se vinculan a las compras que cancelan (un pago a varias compras, una compra en varios
 * pagos); lo que ven los socios.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\InventarioMovimiento;
use App\Models\Proveedor;
use App\Models\ProveedorImputacion;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Inventario\Stock;
use App\Support\Tesoreria\Compras;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador');
    $this->socio = e17Usuario('socio');
    $this->prov = Proveedor::create(['nombre' => 'Repuestos Sur', 'activo' => true]);
    $this->art = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 20000, 'stock' => 3, 'activo' => true, 'calidad' => 'OLED']);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => 'efectivo', 'concepto' => 'Fondo'], $this->admin);
});

function cprComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function cprCompra(array $extra = []): ProveedorMovimiento
{
    cprComo(test()->admin)->post(route('panel.finanzas.proveedores.store', test()->prov), $extra + [
        'tipo' => 'compra', 'importe' => '10000', 'comprobante_tipo' => 'factura', 'comprobante_numero' => 'B-'.random_int(1, 9999),
    ])->assertRedirect()->assertSessionHasNoErrors();

    return ProveedorMovimiento::where('tipo', 'compra')->latest('id')->firstOrFail();
}

function cprPago(string $importe, array $extra = []): mixed
{
    return cprComo(test()->admin)->post(route('panel.finanzas.proveedores.store', test()->prov), $extra + ['tipo' => 'pago', 'importe' => $importe, 'medio' => 'efectivo']);
}

function cprEstado(ProveedorMovimiento $c): array
{
    return Compras::pendientes($c->proveedor_id)->firstWhere('id', $c->id);
}

function cprConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

test('la compra con ítems registra costos e ingresa al stock si se pide; revertirla descuenta ese ingreso', function () {
    $linea = ['tipo' => 'articulo', 'id' => $this->art->id, 'descripcion' => 'Módulo A13', 'cantidad' => 2, 'costo_unitario' => '5000'];
    $sinStock = cprCompra(['lineas' => [$linea]]);
    expect($this->art->fresh()->stock)->toBe(3);

    $c = cprCompra(['lineas' => [$linea], 'ingresar_stock' => true]);
    expect($this->art->fresh()->stock)->toBe(5)
        ->and(InventarioMovimiento::where('origen_id', $c->id)->where('tipo', 'ingreso_mercaderia')->sole()->cantidad)->toBe(2);

    // Sin ítems no se puede pedir el ingreso.
    cprComo($this->admin)->post(route('panel.finanzas.proveedores.store', $this->prov), ['tipo' => 'compra', 'importe' => '100', 'ingresar_stock' => true])
        ->assertSessionHasErrors('lineas');

    cprComo($this->admin)->post(route('panel.finanzas.proveedores.revertir', $c), ['motivo' => 'Factura duplicada'])->assertSessionHasNoErrors();
    expect($this->art->fresh()->stock)->toBe(3)
        ->and(InventarioMovimiento::where('origen_id', $c->id)->where('tipo', 'reversion_compra')->sole()->cantidad)->toBe(-2);
    cprComo($this->admin)->post(route('panel.finanzas.proveedores.revertir', $sinStock), ['motivo' => 'Factura duplicada'])->assertSessionHasNoErrors();
    expect($this->art->fresh()->stock)->toBe(3);
    cprConsistente();
});

test('si la mercadería ya se usó, la compra no se revierte', function () {
    $c = cprCompra(['lineas' => [['tipo' => 'articulo', 'id' => $this->art->id, 'cantidad' => 2, 'costo_unitario' => '5000']], 'ingresar_stock' => true]);
    Stock::mover($this->art->fresh(), -5, 'ajuste_manual', null, $this->admin);

    cprComo($this->admin)->post(route('panel.finanzas.proveedores.revertir', $c), ['motivo' => 'Factura duplicada'])->assertSessionHasErrors('motivo');
    expect($c->fresh()->reversion)->toBeNull();
});

test('un pago se aplica a las compras más antiguas y lo que sobra queda a cuenta; una compra se paga en varios pagos', function () {
    $c1 = cprCompra(['importe' => '10000']);
    $c2 = cprCompra(['importe' => '6000']);

    cprPago('4000')->assertSessionHasNoErrors();
    expect(cprEstado($c1))->toMatchArray(['pagado' => '4000.00', 'pendiente' => '6000.00', 'estado' => 'parcial'])
        ->and(cprEstado($c2)['estado'])->toBe('pendiente');

    cprPago('15000')->assertSessionHasNoErrors();
    expect(cprEstado($c1)['estado'])->toBe('pagada')->and(cprEstado($c2)['estado'])->toBe('pagada');
    $ultimo = ProveedorMovimiento::where('tipo', 'pago')->latest('id')->first();
    expect(Compras::aplicado($ultimo))->toBe('12000.00')
        ->and(Tesoreria::saldoProveedor($this->prov->id)['deuda'])->toBe('-3000.00');

    // Cada pago es un único movimiento de caja: no hay duplicados.
    expect(CajaMovimiento::where('tipo', 'pago_proveedor')->count())->toBe(2)
        ->and(ProveedorImputacion::count())->toBe(3);
    cprConsistente();
});

test('se eligen las compras que cancela un pago, sin pasar lo pendiente ni el importe', function () {
    $c1 = cprCompra(['importe' => '10000']);
    $c2 = cprCompra(['importe' => '6000']);

    cprPago('5000', ['imputaciones' => [['compra_id' => $c2->id, 'importe' => '7000']]])->assertSessionHasErrors('imputaciones.0.importe');
    cprPago('5000', ['imputaciones' => [['compra_id' => $c1->id, 'importe' => '3000'], ['compra_id' => $c2->id, 'importe' => '3000']]])->assertSessionHasErrors('imputaciones');
    $otro = Proveedor::create(['nombre' => 'Otro', 'activo' => true]);
    $ajena = Tesoreria::movimientoProveedor($otro, ['tipo' => 'compra', 'importe' => '1000'], $this->admin);
    cprPago('500', ['imputaciones' => [['compra_id' => $ajena->id, 'importe' => '500']]])->assertSessionHasErrors('imputaciones.0.compra_id');
    expect(CajaMovimiento::where('tipo', 'pago_proveedor')->count())->toBe(0);

    cprPago('5000', ['imputaciones' => [['compra_id' => $c2->id, 'importe' => '5000']]])->assertSessionHasNoErrors();
    expect(cprEstado($c2))->toMatchArray(['pagado' => '5000.00', 'estado' => 'parcial'])
        ->and(cprEstado($c1)['estado'])->toBe('pendiente');
});

test('la compra pagada en el momento genera un único pago imputado y un único movimiento de caja', function () {
    $c = cprCompra(['importe' => '8000', 'pagar_ahora' => 'efectivo']);

    expect(cprEstado($c)['estado'])->toBe('pagada')
        ->and(ProveedorMovimiento::where('tipo', 'pago')->count())->toBe(1)
        ->and(CajaMovimiento::where('tipo', 'pago_proveedor')->sole()->importe)->toEqual('8000.00')
        ->and(Tesoreria::saldoProveedor($this->prov->id)['deuda'])->toBe('0.00');

    cprComo($this->admin)->post(route('panel.finanzas.proveedores.store', $this->prov), ['tipo' => 'compra', 'importe' => '100', 'pagar_ahora' => 'trueque'])
        ->assertSessionHasErrors('pagar_ahora');
    cprConsistente();
});

test('revertir un pago reabre las compras que cancelaba y devuelve el dinero a la caja', function () {
    $c = cprCompra(['importe' => '10000']);
    cprPago('10000')->assertSessionHasNoErrors();
    $pago = ProveedorMovimiento::where('tipo', 'pago')->sole();

    cprComo($this->admin)->post(route('panel.finanzas.proveedores.revertir', $pago), ['motivo' => 'Pago mal cargado'])->assertSessionHasNoErrors();
    expect(cprEstado($c))->toMatchArray(['pagado' => '0.00', 'estado' => 'pendiente'])
        ->and(ProveedorImputacion::count())->toBe(1);
    expect(fn () => ProveedorImputacion::first()->delete())->toThrow(LogicException::class);
    cprConsistente();
});

test('el socio ve compras, pagos, vínculos y deuda por proveedor, pero no registra', function () {
    $c = cprCompra(['importe' => '10000']);
    cprPago('4000')->assertSessionHasNoErrors();

    cprComo($this->socio)->get(route('panel.finanzas.proveedores', ['solo' => 'deuda']))->assertOk()
        ->assertInertia(fn ($p) => $p->where('proveedores.0.deuda', '6000.00'));
    cprComo($this->socio)->get(route('panel.finanzas.proveedores.show', $this->prov))->assertOk()
        ->assertInertia(fn ($p) => $p->component('Finanzas/ProveedorCuenta')
            ->where('compras_pendientes.0.pendiente', '6000.00')
            ->where('movimientos.data.1.compra.estado', 'parcial')
            ->where('movimientos.data.0.vinculos.0.id', $c->id));
    cprComo($this->socio)->post(route('panel.finanzas.proveedores.store', $this->prov), ['tipo' => 'pago', 'importe' => '100', 'medio' => 'efectivo'])->assertForbidden();
    cprComo(e17Usuario('vendedor'))->get(route('panel.finanzas.proveedores'))->assertForbidden();
});

test('un pago que repite la misma compra no le aplica más de lo que falta', function () {
    $this->sinRolImplicito();
    $u = e17Usuario('admin_programador');
    $p = Proveedor::create(['nombre' => 'Repetido', 'activo' => true]);
    $compra = Tesoreria::movimientoProveedor($p, ['tipo' => 'compra', 'importe' => '100'], $u);
    $linea = ['compra_id' => $compra->id, 'importe' => '80'];

    expect(fn () => Tesoreria::movimientoProveedor($p, ['tipo' => 'pago', 'importe' => '160', 'medio' => 'efectivo', 'imputaciones' => [$linea, $linea]], $u))
        ->toThrow(ValidationException::class);
    expect(Compras::pagadoPorCompra([$compra->id]))->toBe([]);
});
