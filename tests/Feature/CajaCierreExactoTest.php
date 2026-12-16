<?php

/**
 * Lo que hacía dar mal un cierre: la diferencia de apertura que no entraba en la caja, sacar más efectivo del que hay,
 * diferencias en transferencias sin motivo, dinero de otros durante el conteo, fechas futuras y el cierre que pasa la
 * medianoche.
 */

use App\Models\CajaMovimiento;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\JornadaCajaMedio;
use App\Models\RetiroCaja;
use App\Models\User;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Jornadas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    Contabilidad::olvidarCuentas();
    cceReloj('2026-12-28 12:00');
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->socio = e17Usuario('socio', ['name' => 'Socia']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vendedora']);
    $this->otro = e17Usuario('vendedor', ['name' => 'Otro vendedor']);
    $this->categoria = GastoCategoria::query()->where('activo', true)->firstOrFail();
});

function cceReloj(string $hora): void
{
    Carbon::setTestNow(Carbon::parse($hora, CuentaCorriente::ZONA)->utc());
}

function cceComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function cceIngreso(string $importe, string $medio = 'efectivo', array $extra = [], ?User $u = null): CajaMovimiento
{
    return Tesoreria::ingreso($extra + ['importe' => $importe, 'medio' => $medio, 'concepto' => 'Ingreso de prueba'], $u ?? test()->admin);
}

function cceRetirar(string $importe): mixed
{
    return cceComo(test()->vendedor)->post(route('panel.caja_dia.retiros.store'), ['importe' => $importe, 'motivo' => 'Compras']);
}

function cceGastar(string $importe, string $medio = 'efectivo'): mixed
{
    return cceComo(test()->admin)->post(route('panel.finanzas.gastos.store'), ['categoria_id' => test()->categoria->id, 'descripcion' => 'Limpieza', 'importe' => $importe, 'medio' => $medio]);
}

function cceIniciarCierre(User $u): mixed
{
    return cceComo($u)->post(route('panel.caja_dia.cierre.iniciar'));
}

function cceCerrar(User $u, string $contado, array $extra = []): mixed
{
    return cceComo($u)->post(route('panel.caja_dia.cierre'), $extra + ['efectivo_contado' => $contado]);
}

// ---------------------------------------------------------------- apertura

test('la diferencia de la apertura entra siempre en la caja, con motivo, y el cierre parte de lo contado', function () {
    $abrir = fn (array $d) => cceComo($this->vendedor)->post(route('panel.caja_dia.apertura'), $d);

    $abrir(['contado' => '100000'])->assertSessionHasErrors('observaciones');
    expect(CajaMovimiento::query()->count())->toBe(0);
    // Aunque el pedido diga que no se ajuste (pantalla vieja abierta), se registra.
    $abrir(['contado' => '100000', 'observaciones' => 'Entró plata sin registrar', 'ajustar' => false])->assertSessionHasNoErrors();
    expect(Jornadas::saldo('efectivo'))->toBe('100000.00');

    // El caso del 14/12: retiro de 20.000 con 5.000 de vuelto.
    cceRetirar('20000')->assertSessionHasNoErrors();
    cceComo($this->socio)->post(route('panel.caja_dia.retiros.rendir', RetiroCaja::query()->sole()), ['lineas' => [
        ['tipo' => 'devolucion', 'importe' => '5000'], ['tipo' => 'gasto', 'importe' => '15000', 'categoria_id' => $this->categoria->id]]])->assertSessionHasNoErrors();
    cceIniciarCierre($this->vendedor)->assertSessionHasNoErrors();
    cceCerrar($this->vendedor, '85000')->assertSessionHasNoErrors();
    expect(Dinero::normalizar(Jornadas::de(Jornadas::hoy())->getRawOriginal('efectivo_esperado')))->toBe('85000.00');
});

// ---------------------------------------------------------------- sin saldo

test('no sale más efectivo del que hay: se avisa cuánto hay y no queda nada registrado', function () {
    cceIngreso('10000');

    cceRetirar('10000,01')->assertSessionHasErrors('importe');
    cceGastar('10001')->assertSessionHasErrors('importe');
    cceComo($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'transferencia', 'importe' => '10001', 'medio' => 'efectivo', 'medio_destino' => 'transferencia'])
        ->assertSessionHasErrors('importe');
    expect(RetiroCaja::query()->count())->toBe(0)->and(Gasto::query()->count())->toBe(0)->and(CajaMovimiento::query()->count())->toBe(1)
        ->and(session('errors')->first('importe'))->toContain('$ 10.000,00');

    // Justo lo que hay, sí; otros medios no tienen este control.
    cceRetirar('10000')->assertSessionHasNoErrors();
    cceGastar('500', 'transferencia')->assertSessionHasNoErrors();
    expect(Jornadas::saldo('efectivo'))->toBe('0.00');
});

test('el efectivo en otra cuenta también cuenta para el total', function () {
    $fuerte = Cuentas::crearCuenta(['nombre' => 'Caja fuerte', 'tipo' => 'efectivo'], $this->admin);
    cceIngreso('8000', 'efectivo', ['cuenta_financiera_id' => $fuerte->id]);
    cceGastar('3000')->assertSessionHasNoErrors();
    cceGastar('6000')->assertSessionHasErrors('importe');
    expect(Jornadas::saldo('efectivo'))->toBe('5000.00');
});

test('los ajustes, las reversiones y el modo avatar no se frenan por falta de efectivo', function () {
    $m = cceIngreso('10000');
    cceGastar('9000')->assertSessionHasNoErrors();

    // Anular un ingreso mal cargado deja el saldo en negativo: es la corrección de un error y la pantalla lo avisa.
    cceComo($this->admin)->post(route('panel.finanzas.caja.anular', $m), ['motivo' => 'No existió'])->assertSessionHasNoErrors();
    expect(Jornadas::saldo('efectivo'))->toBe('-9000.00');
    cceComo($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ajuste', 'sentido' => -1, 'importe' => '1', 'medio' => 'efectivo', 'concepto' => 'Faltante', 'observaciones' => 'Redondeo'])
        ->assertSessionHasNoErrors();

    cceGastar('100')->assertSessionHasErrors('importe');
    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    cceGastar('100')->assertSessionHasNoErrors();
});

test('pasar el efectivo sin cuenta a la cuenta del sistema no se frena', function () {
    $m = cceIngreso('5000');
    DB::table('caja_movimientos')->where('id', $m->id)->update(['cuenta_financiera_id' => null]);
    Tesoreria::ajuste(['sentido' => -1, 'importe' => '4000', 'medio' => 'efectivo', 'concepto' => 'Faltante', 'observaciones' => 'Ajuste previo'], $this->admin);

    CuentaDesconocida::traspasarSinAsignar($this->admin, 'efectivo');
    expect(CuentaDesconocida::saldoSinAsignar('efectivo'))->toBe('0.00')->and(Jornadas::saldo('efectivo'))->toBe('1000.00');
});

// ---------------------------------------------------------------- transferencias y tarjetas al cerrar

test('una diferencia en transferencias al cerrar pide motivo y queda quién la concilió', function () {
    cceIngreso('1000');
    cceIngreso('100000', 'transferencia');
    cceIniciarCierre($this->socio)->assertSessionHasNoErrors();

    cceCerrar($this->socio, '1000', ['medios' => ['transferencia' => '0']])->assertSessionHasErrors('observaciones');
    expect(Jornadas::de(Jornadas::hoy())->estado)->toBe('cerrando')->and(JornadaCajaMedio::query()->count())->toBe(0);

    cceCerrar($this->socio, '1000', ['medios' => ['transferencia' => '0'], 'observaciones' => 'Todavía no se acreditó'])->assertSessionHasNoErrors();
    $m = JornadaCajaMedio::query()->where('medio', 'transferencia')->sole();
    expect($m->estado)->toBe('conciliado')->and($m->observaciones)->toBe('Todavía no se acreditó')
        ->and($m->conciliado_por)->toBe($this->socio->id)->and($m->conciliado_at)->not->toBeNull();
});

test('sin diferencias en los otros medios no se pide motivo', function () {
    cceIngreso('100000', 'transferencia');
    cceIniciarCierre($this->socio);
    cceCerrar($this->socio, '0', ['medios' => ['transferencia' => '100000']])->assertSessionHasNoErrors();
});

// ---------------------------------------------------------------- bloqueo durante el conteo y fechas

test('mientras alguien cuenta, nadie más mueve dinero aunque ponga otra fecha', function () {
    cceIngreso('1000');
    cceIniciarCierre($this->vendedor)->assertSessionHasNoErrors();
    $ayer = ['fecha' => now(CuentaCorriente::ZONA)->subDay()->format('Y-m-d H:i:s')];

    expect(fn () => cceIngreso('500', 'efectivo', $ayer, $this->otro))->toThrow(ValidationException::class);
    expect(Jornadas::saldo('efectivo'))->toBe('1000.00');
    expect(cceIngreso('500', 'efectivo', $ayer, $this->vendedor)->exists)->toBeTrue();
});

test('no se registra dinero con fecha futura: quedaría fuera del cierre', function () {
    cceIngreso('1000');
    $manana = now(CuentaCorriente::ZONA)->addDay()->format('Y-m-d\TH:i');

    cceComo($this->admin)->post(route('panel.finanzas.gastos.store'), ['categoria_id' => $this->categoria->id, 'descripcion' => 'Limpieza', 'importe' => '100', 'medio' => 'efectivo', 'fecha' => $manana])
        ->assertSessionHasErrors('fecha');
    cceComo($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'importe' => '100', 'medio' => 'efectivo', 'concepto' => 'Venta', 'fecha' => $manana])
        ->assertSessionHasErrors('fecha');
    expect(CajaMovimiento::query()->count())->toBe(1);
});

// ---------------------------------------------------------------- medianoche

test('un cierre iniciado antes de medianoche se termina después y cierra ese día, no el siguiente', function () {
    cceIngreso('1000');
    cceReloj('2026-12-28 23:55');
    cceIniciarCierre($this->vendedor)->assertSessionHasNoErrors();

    cceReloj('2026-12-29 00:10');
    cceComo($this->vendedor)->get(route('panel.caja_dia.index'))->assertInertia(fn ($p) => $p
        ->where('jornada.estado', 'cerrando')->where('jornada.fecha', '28/12/2026')->where('jornada.cierre_iniciado.soy_yo', true)->where('jornada.puede_cancelar_cierre', true));
    // Sigue bloqueada para los demás y no se empieza otro cierre encima.
    expect(fn () => cceIngreso('500', 'efectivo', [], $this->otro))->toThrow(ValidationException::class);
    cceIniciarCierre($this->otro)->assertSessionHasErrors('cierre');

    cceCerrar($this->vendedor, '900', ['observaciones' => 'Faltan cien', 'ajustar' => true])->assertSessionHasNoErrors();
    expect(Jornadas::de('2026-12-28')->estado)->toBe('cerrada')
        ->and(Jornadas::de('2026-12-29')?->estado)->not->toBe('cerrada')
        ->and(Jornadas::saldo('efectivo'))->toBe('900.00');

    // El día nuevo opera y se cierra por su cuenta.
    cceReloj('2026-12-29 20:00');
    expect(cceIngreso('500', 'efectivo', [], $this->otro)->exists)->toBeTrue();
    cceIniciarCierre($this->vendedor)->assertSessionHasNoErrors();
    cceCerrar($this->vendedor, '1400')->assertSessionHasNoErrors();
    expect(Jornadas::de('2026-12-29')->estado)->toBe('cerrada');
});

test('un cierre que quedó olvidado no frena el día siguiente', function () {
    cceIngreso('1000');
    cceReloj('2026-12-28 21:00');
    cceIniciarCierre($this->vendedor);

    cceReloj('2026-12-29 09:00');
    expect(cceIngreso('500', 'efectivo', [], $this->otro)->exists)->toBeTrue();
    cceIniciarCierre($this->otro)->assertSessionHasNoErrors();
    expect(Jornadas::de('2026-12-29')->estado)->toBe('cerrando');
});

test('cancelar un cierre ajustado y cerrar de nuevo no duplica el ajuste', function () {
    cceIngreso('1000');
    cceIniciarCierre($this->vendedor);
    cceCerrar($this->vendedor, '900', ['observaciones' => 'Faltan cien', 'ajustar' => true])->assertSessionHasNoErrors();
    cceComo($this->vendedor)->post(route('panel.caja_dia.reabrir', Jornadas::de(Jornadas::hoy())), ['motivo' => 'Aparecieron los cien'])->assertSessionHasNoErrors();
    expect(Jornadas::saldo('efectivo'))->toBe('1000.00');
    cceIniciarCierre($this->vendedor);
    cceCerrar($this->vendedor, '1000')->assertSessionHasNoErrors();

    Contabilidad::sincronizar();
    expect(Jornadas::saldo('efectivo'))->toBe('1000.00')->and(Invariantes::caja()['estado'])->toBe('ok');
});
