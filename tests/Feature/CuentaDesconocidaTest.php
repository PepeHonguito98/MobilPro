<?php

/**
 * Cuentas del sistema: «Cuenta desconocida» (transferencia) y «Efectivo desconocido» (efectivo) reciben los movimientos
 * sin cuenta indicada (ni elegida ni por defecto); el saldo viejo sin asignar se les pasa con una transferencia;
 * Programador y Socio registran sus retiros.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\CuentaFinanciera;
use App\Models\MovimientoSocio;
use App\Models\Socio;
use App\Models\User;
use App\Support\Avatar\CuentasFinancieras;
use App\Support\Avatar\Intervencion;
use App\Support\Avatar\ModoAvatar;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Contabilidad;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco Prueba', 'tipo' => 'banco'], $this->admin);
    $this->articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 10000, 'stock' => 5, 'activo' => true, 'calidad' => 'INCELL']);
});

function cdComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function cdVender(array $pago): void
{
    cdComo(test()->admin)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => test()->articulo->id, 'cantidad' => 1, 'precio' => null]],
        'pagos' => [$pago + ['medio' => 'transferencia', 'importe' => '10000', 'llegada' => 'llego']], 'descuento' => '0', 'cliente_id' => null,
    ])->assertSessionHasNoErrors();
}

test('sin cuenta elegida ni por defecto, la venta y el pago de una orden por transferencia van a «Cuenta desconocida»', function () {
    $cuenta = CuentaDesconocida::crear($this->admin);

    cdVender([]);
    cdVender(['cuenta_financiera_id' => $this->banco->id]);
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    cdComo($this->admin)->post(route('panel.ordenes.pagos', $o), ['pagos' => [['medio' => 'transferencia', 'importe' => '5000', 'llegada' => 'llego']]])
        ->assertSessionHasNoErrors();

    expect(Cuentas::saldo($cuenta->id))->toBe('15000.00')
        ->and(Cuentas::saldo($this->banco->id))->toBe('10000.00');

    // Con cuenta por defecto para el medio, manda la por defecto.
    Cuentas::asignarMedio('transferencia', $this->banco->id, $this->admin);
    cdVender([]);
    expect(Cuentas::saldo($this->banco->id))->toBe('20000.00');

    // Los otros movimientos sin cuenta (un gasto, un ingreso) también van a la cuenta del sistema del medio.
    Cuentas::asignarMedio('transferencia', null, $this->admin);
    Caja::registrar(['tipo' => 'ingreso', 'importe' => '700', 'medio' => 'transferencia', 'concepto' => 'Otro ingreso'], $this->admin);
    expect(Cuentas::saldo($cuenta->id))->toBe('15700.00');
});

test('sin la cuenta creada, el primer movimiento sin cuenta la crea; con efectivo, «Efectivo desconocido»', function () {
    cdVender([]);
    Caja::registrar(['tipo' => 'ingreso', 'importe' => '1000', 'medio' => 'efectivo', 'concepto' => 'Fondo de caja'], $this->admin);
    Caja::registrar(['tipo' => 'gasto', 'importe' => '400', 'medio' => 'efectivo', 'concepto' => 'Gasto en efectivo'], $this->admin);

    $transferencia = CuentaDesconocida::id('transferencia');
    $efectivo = CuentaFinanciera::query()->findOrFail(CuentaDesconocida::id('efectivo'));
    expect(CajaMovimiento::query()->where('tipo', 'cobro_venta')->value('cuenta_financiera_id'))->toBe($transferencia)
        ->and($efectivo->nombre)->toBe('Efectivo desconocido')
        ->and($efectivo->medio)->toBe('efectivo')
        ->and(Cuentas::saldo($efectivo->id))->toBe('600.00')
        ->and(CajaMovimiento::query()->whereNull('cuenta_financiera_id')->count())->toBe(0);
});

test('el traspaso del saldo sin asignar es una transferencia por medio que deja «sin asignar» en cero y no se duplica', function () {
    // Movimientos viejos, anteriores a las cuentas del sistema.
    foreach ([['ingreso', '10000', 'transferencia'], ['gasto', '3000', 'transferencia'], ['ingreso', '2000', 'efectivo'], ['gasto', '500', 'efectivo']] as [$tipo, $importe, $medio]) {
        Caja::registrar(['tipo' => $tipo, 'importe' => $importe, 'medio' => $medio, 'concepto' => 'Movimiento viejo', 'sin_cuenta' => true], $this->admin);
    }
    $antes = CajaMovimiento::query()->whereNull('cuenta_financiera_id')->pluck('id')->all();

    $this->artisan('tesoreria:cuenta-desconocida', ['--usuario' => $this->admin->id])->assertSuccessful();
    expect(CuentaDesconocida::id())->toBeNull()->and(CuentaDesconocida::id('efectivo'))->toBeNull(); // simulación: no escribe

    $this->artisan('tesoreria:cuenta-desconocida', ['--usuario' => $this->admin->id, '--aplicar' => true])->assertSuccessful();

    expect(Cuentas::saldo(CuentaDesconocida::id()))->toBe('7000.00')
        ->and(Cuentas::saldo(CuentaDesconocida::id('efectivo')))->toBe('1500.00')
        ->and(CuentaDesconocida::saldoSinAsignar())->toBe('0.00')
        ->and(CuentaDesconocida::saldoSinAsignar('efectivo'))->toBe('0.00')
        ->and(CajaMovimiento::query()->where('tipo', 'transferencia')->count())->toBe(4)
        ->and(CajaMovimiento::query()->whereIn('id', $antes)->whereNull('cuenta_financiera_id')->count())->toBe(count($antes)); // lo viejo no se toca

    $this->artisan('tesoreria:cuenta-desconocida', ['--usuario' => $this->admin->id, '--aplicar' => true])->assertSuccessful();
    expect(CajaMovimiento::query()->where('tipo', 'transferencia')->count())->toBe(4)
        ->and(CuentaFinanciera::query()->where('nombre', CuentaDesconocida::NOMBRE)->count())->toBe(1);
});

test('el socio registra un retiro propio: retiro de socio a su nombre, sin pasar el saldo', function () {
    $cuenta = CuentaDesconocida::crear($this->admin);
    cdVender([]);
    $socio = e17Usuario('socio', ['name' => 'Sole']);

    cdComo($socio)->post(route('panel.finanzas.cuenta_desconocida.retiro'), ['importe' => '15000', 'observaciones' => 'Retiro de prueba'])
        ->assertSessionHasErrors('importe');
    cdComo($socio)->post(route('panel.finanzas.cuenta_desconocida.retiro'), ['importe' => '4000', 'observaciones' => ''])
        ->assertSessionHasErrors('observaciones');
    cdComo($socio)->post(route('panel.finanzas.cuenta_desconocida.retiro'), ['importe' => '4000', 'observaciones' => 'Retiro de la semana'])
        ->assertSessionHasNoErrors();
    cdComo($this->admin)->post(route('panel.finanzas.cuenta_desconocida.retiro'), ['importe' => '1000', 'observaciones' => 'Retiro del programador'])
        ->assertSessionHasNoErrors();

    $retiros = MovimientoSocio::query()->orderBy('id')->get();
    $nombres = Socio::query()->pluck('nombre', 'id');
    expect(Cuentas::saldo($cuenta->id))->toBe('5000.00')
        ->and($retiros->map(fn ($m) => [$nombres[$m->socio_id], $m->tipo])->all())->toBe([['Sole', 'retiro'], ['Programador', 'retiro']])
        ->and($retiros->pluck('cuenta_contrapartida_id')->unique()->all())->toBe([Contabilidad::cuenta(CuentaDesconocida::CLAVE_RETIROS)])
        ->and(Socio::query()->count())->toBe(2);
});

test('el vendedor no registra retiros desde la cuenta desconocida', function () {
    CuentaDesconocida::crear($this->admin);
    cdVender([]);

    cdComo(e17Usuario('vendedor'))->post(route('panel.finanzas.cuenta_desconocida.retiro'), ['importe' => '1000', 'observaciones' => 'Retiro indebido'])
        ->assertForbidden();
    expect(MovimientoSocio::query()->count())->toBe(0);
});

test('es una cuenta del sistema: no se renombra, no se desactiva ni se elimina', function () {
    $cuenta = CuentaDesconocida::crear($this->admin);

    Cuentas::actualizarCuenta($cuenta, ['nombre' => 'Otra', 'activa' => false, 'alias' => 'mi.alias.prueba'], $this->admin);
    $cuenta->refresh();
    expect($cuenta->nombre)->toBe(CuentaDesconocida::NOMBRE)->and($cuenta->activa)->toBeTrue()
        ->and($cuenta->getAttributes()['alias'])->toBe('mi.alias.prueba');

    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    expect(fn () => CuentasFinancieras::eliminar($cuenta, null, new Intervencion($this->admin, 'Prueba de borrado')))
        ->toThrow(ValidationException::class);
    expect(CuentaFinanciera::query()->whereKey($cuenta->id)->exists())->toBeTrue();
});
