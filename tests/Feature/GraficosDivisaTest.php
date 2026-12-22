<?php

/** Cuentas en divisa en los gráficos: saldos al valor actual de Divisas; ingresos y egresos, a la cotización de cada movimiento. */

use App\Models\Divisa;
use App\Models\GastoCategoria;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Jornadas;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    Divisas::crear(['codigo' => 'USDT', 'nombre' => 'Dólar Binance', 'valor' => '1750'], $this->admin);
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    $this->binance = Cuentas::crearCuenta(['nombre' => 'Binance', 'tipo' => 'billetera', 'moneda' => 'USDT'], $this->admin);
    Tesoreria::ingreso(['importe' => '500000', 'medio' => $this->banco->medio, 'cuenta_financiera_id' => $this->banco->id, 'concepto' => 'Fondo'], $this->admin);
    // 100 USDT por $ 170.000 y un gasto de 10 USDT a $ 1.800: quedan $ 330.000 y 90 USDT.
    gdiComo($this->admin)->post(route('panel.finanzas.transferencias.store'), ['cuenta_origen_id' => $this->banco->id, 'cuenta_destino_id' => $this->binance->id,
        'importe' => '170000', 'cantidad_destino' => '100'])->assertSessionHasNoErrors();
    Tesoreria::gasto(['categoria_id' => GastoCategoria::query()->where('activo', true)->value('id'), 'descripcion' => 'Hosting', 'medio' => 'transferencia',
        'cuenta_financiera_id' => $this->binance->id, 'importe_moneda' => '10', 'cotizacion' => '1800'], null, $this->admin);
});

function gdiComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** @return array<string, mixed> */
function gdiProps(string $ruta): array
{
    $props = [];
    gdiComo(test()->admin)->get(route($ruta))->assertOk()->assertInertia(function (Assert $p) use (&$props) {
        $props = $p->toArray()['props'];
    });

    return $props;
}

function gdiCuenta(array $filas, int $id): ?array
{
    return collect($filas)->firstWhere('id', $id);
}

test('los saldos en divisa se convierten al valor actual de Divisas y se recalculan al cambiarlo', function () {
    $p = gdiProps('panel.finanzas.balances');
    expect(gdiCuenta($p['seleccion'], $this->binance->id))->toMatchArray(['moneda' => 'USDT', 'saldo_moneda' => '90.00', 'saldo' => '157500.00', 'valor' => '1750.00'])
        ->and(gdiCuenta($p['seleccion'], $this->banco->id))->toMatchArray(['moneda' => 'ARS', 'saldo' => '330000.00', 'valor' => null])
        ->and(gdiCuenta($p['tendencia']['por_cuenta'], $this->binance->id))->toMatchArray(['saldo' => '157500.00', 'saldo_moneda' => '90.00'])
        ->and($p['tendencia']['saldo'])->toBe('487500.00')
        ->and(collect($p['tendencia']['dias'])->last()['saldo'])->toBe('487500.00');

    Divisas::cotizar(Divisa::query()->sole(), '2000', now(CuentaCorriente::ZONA)->toDateString(), null, $this->admin);
    expect(gdiProps('panel.finanzas.balances')['tendencia']['saldo'])->toBe('510000.00');
});

test('al quitar la cuenta en divisa de los gráficos deja de sumar en saldos y flujo', function () {
    gdiComo($this->admin)->put(route('panel.finanzas.cuentas.seleccion'), ['ocultas' => [$this->binance->id]])->assertSessionHasNoErrors();

    $balances = gdiProps('panel.finanzas.balances');
    expect($balances['tendencia']['saldo'])->toBe('330000.00')
        ->and(gdiCuenta($balances['tendencia']['por_cuenta'], $this->binance->id))->toBeNull()
        ->and(gdiProps('panel.finanzas.informes')['informe']['flujo']['salidas'])->toBe('0.00');
});

test('el flujo toma lo pagado en divisa a su cotización, igual que el libro, y la compra de divisa no cuenta', function () {
    $p = gdiProps('panel.finanzas.informes');

    expect($p['informe']['flujo'])->toMatchArray(['entradas' => '500000.00', 'salidas' => '18000.00', 'neto' => '482000.00'])
        ->and($p['libro']['neto'])->toBe('482000.00')
        ->and($p['tabla_flujo']['neto'])->toBe('482000.00')
        ->and(collect($p['evolucion'])->last()['flujo'])->toBe('482000.00')
        ->and(gdiProps('panel.finanzas.cuentas')['flujo']['actual']['neto'])->toBe('482000.00');
});

test('una divisa sin valor cargado se ve en su moneda y no suma', function () {
    Divisas::crear(['codigo' => 'EUR', 'nombre' => 'Euro'], $this->admin);
    $euros = Cuentas::crearCuenta(['nombre' => 'Caja euros', 'tipo' => 'efectivo', 'moneda' => 'EUR'], $this->admin);
    Tesoreria::ingreso(['importe' => '0', 'importe_moneda' => '20', 'cotizacion' => '1900', 'medio' => 'efectivo', 'cuenta_financiera_id' => $euros->id, 'concepto' => 'Fondo'], $this->admin);

    $p = gdiProps('panel.finanzas.balances');
    expect(gdiCuenta($p['seleccion'], $euros->id))->toMatchArray(['saldo_moneda' => '20.00', 'saldo' => '0.00', 'valor' => null])
        ->and($p['tendencia']['saldo'])->toBe('487500.00')
        // El efectivo a contar en Caja del día sigue siendo solo el de pesos.
        ->and(Jornadas::saldo('efectivo'))->toBe('0.00');
});
