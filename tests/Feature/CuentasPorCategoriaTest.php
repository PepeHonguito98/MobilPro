<?php

/**
 * Cuenta preferida para cobrar cada categoría del inventario con cada medio (ventas): sin cuenta elegida, los módulos en
 * efectivo entran en «Efectivo módulos»; una venta mixta reparte el pago; la cuenta elegida a mano se respeta.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\Venta;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\CuentasPorCategoria;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->caja = Cuentas::crearCuenta(['nombre' => 'Caja', 'tipo' => 'efectivo'], $this->admin);
    Cuentas::asignarMedio('efectivo', $this->caja->id, $this->admin);
    $this->cajaModulos = Cuentas::crearCuenta(['nombre' => 'Efectivo módulos', 'tipo' => 'efectivo'], $this->admin);
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'categoria' => 'modulo', 'precio_venta' => 9000, 'stock' => 5, 'activo' => true]);
    $this->funda = ArticuloInventario::create(['marca' => 'GENERICA', 'modelo' => 'Funda', 'categoria' => 'accesorio', 'precio_venta' => 1000, 'stock' => 5, 'activo' => true]);
});

/** Entradas de caja de las ventas por cuenta: [cuenta_id => importe]. */
function cpcEntradas(): array
{
    return CajaMovimiento::query()->where('tipo', 'cobro_venta')->get()
        ->groupBy('cuenta_financiera_id')->map(fn ($g) => number_format($g->sum(fn ($m) => (float) $m->getRawOriginal('importe')), 2, '.', ''))->all();
}

function cpcVender(array $lineas, array $pagos, ?int $clienteId = null): mixed
{
    auth()->forgetGuards();

    return test()->actingAs(test()->vendedor->fresh())->post(route('panel.ventas.store'), [
        'cliente_id' => $clienteId, 'lineas' => $lineas, 'pagos' => $pagos, 'descuento' => '0',
    ]);
}

function cpcConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

test('sin configurar, el cobro va a la cuenta por defecto del medio, como antes', function () {
    cpcVender([['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1]], [['medio' => 'efectivo', 'importe' => '9000']])->assertSessionHasNoErrors();

    expect(cpcEntradas())->toBe([$this->caja->id => '9000.00'])
        ->and(Venta::sole()->pagos()->count())->toBe(1);
});

test('los módulos en efectivo entran en su cuenta; una venta mixta reparte el pago y lo demás va a la por defecto', function () {
    CuentasPorCategoria::asignar('modulo', 'efectivo', $this->cajaModulos->id, $this->admin);

    cpcVender([['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1]], [['medio' => 'efectivo', 'importe' => '9000']])->assertSessionHasNoErrors();
    expect(cpcEntradas())->toBe([$this->cajaModulos->id => '9000.00']);

    // Mixta: 9.000 de módulo y 1.000 de funda, pagados con 10.000 en efectivo.
    cpcVender([['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1], ['tipo' => 'articulo', 'id' => $this->funda->id, 'cantidad' => 1]],
        [['medio' => 'efectivo', 'importe' => '10000']])->assertSessionHasNoErrors();
    $venta = Venta::query()->latest('id')->first();
    $pagos = $venta->pagos()->orderBy('id')->get();
    expect($pagos)->toHaveCount(2)
        ->and($pagos->sum(fn ($p) => (float) $p->getRawOriginal('importe')))->toBe(10000.0)
        ->and($venta->estado)->toBe('pagada')
        ->and(cpcEntradas())->toBe([$this->cajaModulos->id => '18000.00', $this->caja->id => '1000.00'])
        // Las dos partes son un solo cobro (misma operación de caja).
        ->and(CajaMovimiento::query()->where('origen_id', $venta->id)->where('tipo', 'cobro_venta')->distinct()->pluck('operacion')->filter()->count())->toBe(1);
    cpcConsistente();
});

test('un pago parcial se reparte en proporción y el redondeo no pierde centavos', function () {
    CuentasPorCategoria::asignar('modulo', 'efectivo', $this->cajaModulos->id, $this->admin);
    $cliente = Cliente::create(['nombre' => 'Ana', 'apellido' => 'Paz']);
    // 9.000 + 1.000 = 10.000; paga 3.333,33 ahora: 90 % y 10 %.
    cpcVender([['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1], ['tipo' => 'articulo', 'id' => $this->funda->id, 'cantidad' => 1]],
        [['medio' => 'efectivo', 'importe' => '3333.33']], $cliente->id)->assertSessionHasNoErrors();

    expect(cpcEntradas())->toBe([$this->cajaModulos->id => '3000.00', $this->caja->id => '333.33']);

    // El pago posterior también se reparte.
    $venta = Venta::sole();
    $this->actingAs($this->vendedor->fresh())->post(route('panel.ventas.pagos', $venta), ['importe' => '6666,67', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    expect(cpcEntradas())->toBe([$this->cajaModulos->id => '9000.00', $this->caja->id => '1000.00'])
        ->and($venta->fresh()->estado)->toBe('pagada');
    cpcConsistente();
});

test('la cuenta elegida a mano se respeta aunque la categoría tenga otra', function () {
    CuentasPorCategoria::asignar('modulo', 'efectivo', $this->cajaModulos->id, $this->admin);
    cpcVender([['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1]],
        [['medio' => 'efectivo', 'importe' => '9000', 'cuenta_financiera_id' => $this->caja->id]])->assertSessionHasNoErrors();

    expect(cpcEntradas())->toBe([$this->caja->id => '9000.00']);
});

test('configurarla: cuenta activa del mismo medio, solo con tesorería, y vacía vuelve a la por defecto', function () {
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    $guardar = fn ($u, array $d) => $this->actingAs($u->fresh())->put(route('panel.finanzas.cuentas.categoria'), $d);

    $guardar($this->vendedor, ['categoria' => 'modulo', 'medio' => 'efectivo', 'cuenta_id' => $this->cajaModulos->id])->assertForbidden();
    $guardar($this->admin, ['categoria' => 'modulo', 'medio' => 'efectivo', 'cuenta_id' => $banco->id])->assertSessionHasErrors('cuenta_id');
    $guardar($this->admin, ['categoria' => 'nada', 'medio' => 'efectivo', 'cuenta_id' => $this->cajaModulos->id])->assertSessionHasErrors('categoria');
    $guardar($this->admin, ['categoria' => 'modulo', 'medio' => 'efectivo', 'cuenta_id' => $this->cajaModulos->id])->assertSessionHasNoErrors();

    expect(DB::table('categoria_cuenta')->count())->toBe(1)
        ->and(CuentasPorCategoria::medios())->toBe(['efectivo'])
        ->and(collect(CuentasPorCategoria::configuracion())->firstWhere('categoria', 'modulo')['medios'])->toBe(['efectivo' => $this->cajaModulos->id]);

    $guardar($this->admin, ['categoria' => 'modulo', 'medio' => 'efectivo', 'cuenta_id' => null])->assertSessionHasNoErrors();
    expect(DB::table('categoria_cuenta')->count())->toBe(0);
});
