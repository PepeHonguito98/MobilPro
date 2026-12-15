<?php

/**
 * Pagos eligiendo la cuenta (en pesos o en divisa) desde Por pagar y Personal, moneda de una cuenta existente, conteo por
 * cuenta de efectivo en Caja del día y aperturas y cierres en Finanzas › Caja.
 */

use App\Models\CajaMovimiento;
use App\Models\CostoLaboral;
use App\Models\CuentaFinanciera;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\GastoRecurrente;
use App\Models\JornadaCajaEvento;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\CostoLaboralGestion;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Compras;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Jornadas;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    Contabilidad::olvidarInicio();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vendedora']);
    Divisas::crear(['codigo' => 'USDT', 'nombre' => 'Dólar Binance', 'valor' => '1750'], $this->admin);
    $this->binance = Cuentas::crearCuenta(['nombre' => 'Binance', 'tipo' => 'billetera', 'moneda' => 'USDT'], $this->admin);
    $this->categoria = GastoCategoria::query()->where('activo', true)->firstOrFail();
});

function pdcComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Deja 100 USDT en Binance, a $ 1.750. */
function pdcCargarBinance(): void
{
    Tesoreria::ingreso(['importe' => '0', 'importe_moneda' => '100', 'cotizacion' => '1750', 'medio' => test()->binance->medio,
        'cuenta_financiera_id' => test()->binance->id, 'concepto' => 'Fondo en USDT'], test()->admin);
}

function pdcEfectivo(string $nombre, string $saldo): CuentaFinanciera
{
    $c = Cuentas::crearCuenta(['nombre' => $nombre, 'tipo' => 'efectivo'], test()->admin);
    Tesoreria::ingreso(['importe' => $saldo, 'medio' => 'efectivo', 'cuenta_financiera_id' => $c->id, 'concepto' => 'Fondo'], test()->admin);

    return $c;
}

function pdcConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'caja', 'reversiones'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

// ---------------------------------------------------------------- moneda de la cuenta

test('la moneda de una cuenta se elige al crearla y se edita mientras no tenga movimientos', function () {
    pdcComo($this->admin)->post(route('panel.finanzas.cuentas.store'), ['nombre' => 'Cuenta nueva', 'tipo' => 'banco', 'moneda' => 'USDT'])->assertSessionHasNoErrors();
    expect(CuentaFinanciera::query()->where('nombre', 'Cuenta nueva')->sole()->moneda)->toBe('USDT');

    $pesos = Cuentas::crearCuenta(['nombre' => 'Galicia', 'tipo' => 'banco'], $this->admin);
    pdcComo($this->admin)->put(route('panel.finanzas.cuentas.update', $pesos), ['nombre' => 'Galicia', 'moneda' => 'USDT', 'activa' => true])->assertSessionHasNoErrors();
    expect($pesos->fresh()->moneda)->toBe('USDT');

    pdcCargarBinance();
    pdcComo($this->admin)->put(route('panel.finanzas.cuentas.update', $this->binance), ['nombre' => 'Binance', 'moneda' => 'ARS', 'activa' => true])
        ->assertSessionHasErrors('moneda');
    pdcComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertInertia(function (Assert $p) use ($pesos) {
        $cuentas = collect($p->toArray()['props']['cuentas'])->keyBy('id');
        expect($cuentas[$this->binance->id]['con_movimientos'])->toBeTrue()->and($cuentas[$pesos->id]['con_movimientos'])->toBeFalse();
    });
});

// ---------------------------------------------------------------- pagos

test('un pago mensual guarda su cuenta y su importe habitual en USDT y se paga con la cotización del día', function () {
    pdcCargarBinance();
    pdcComo($this->admin)->post(route('panel.finanzas.recurrentes.store'), ['descripcion' => 'Hosting', 'categoria_id' => $this->categoria->id, 'periodicidad' => 'mensual',
        'proxima_fecha' => '2026-01-31', 'cuenta_financiera_id' => $this->binance->id, 'importe_moneda' => '10,50', 'importe' => ''])->assertSessionHasNoErrors();
    $g = GastoRecurrente::query()->sole();
    expect($g)->moneda->toBe('USDT')->importe->toBeNull()->cuenta_financiera_id->toBe($this->binance->id)->medio->toBe($this->binance->medio);
    pdcComo($this->admin)->get(route('panel.finanzas.por_pagar'))->assertInertia(fn (Assert $p) => $p->where('cuenta_habitual', true)
        ->where('recurrentes.0.importe_moneda', '10.50')->where('recurrentes.0.cuenta_id', (string) $this->binance->id));

    $ruta = route('panel.finanzas.recurrentes.registrar', $g);
    pdcComo($this->admin)->post($ruta, ['cuenta_financiera_id' => $this->binance->id, 'importe_moneda' => '10,50', 'cotizacion' => ''])->assertSessionHasErrors('cotizacion');
    expect($g->fresh()->proxima_fecha->format('Y-m-d'))->toBe('2026-01-31');

    pdcComo($this->admin)->post($ruta, ['cuenta_financiera_id' => $this->binance->id, 'importe_moneda' => '10,50', 'cotizacion' => '1800'])->assertSessionHasNoErrors();
    expect(Gasto::query()->sole())->importe->toEqual('18900.00')->moneda->toBe('USDT')
        ->and(Cuentas::saldo($this->binance->id))->toBe('89.50')
        ->and($g->fresh()->proxima_fecha->format('Y-m-d'))->toBe('2026-02-28');
    pdcConsistente();
});

test('un costo del personal se paga en USDT y queda por su equivalente en pesos', function () {
    pdcCargarBinance();
    $persona = CostoLaboralGestion::crearPersona('Persona Uno', null, null, $this->admin);
    pdcComo($this->admin)->post(route('panel.finanzas.nomina.costo'), ['personal_id' => $persona->id, 'periodo' => '2026-12', 'concepto' => 'Sueldo', 'importe' => '',
        'categoria_id' => $this->categoria->id, 'medio' => 'efectivo', 'cuenta_financiera_id' => $this->binance->id, 'importe_moneda' => '40', 'cotizacion' => '1750'])
        ->assertSessionHasNoErrors();

    expect(CostoLaboral::query()->sole()->importe)->toEqual('70000.00')->and(Cuentas::saldo($this->binance->id))->toBe('60.00');
    CostoLaboralGestion::anular(CostoLaboral::query()->sole(), 'Cargado por error', $this->admin);
    expect(Cuentas::saldo($this->binance->id))->toBe('100.00');
    pdcConsistente();
});

test('una compra pendiente se paga en USDT: baja esa deuda, el resto queda a cuenta y se revierte completo', function () {
    pdcCargarBinance();
    $proveedor = Proveedor::create(['nombre' => 'Mayorista', 'activo' => true]);
    $comprar = fn (string $importe) => Tesoreria::movimientoProveedor($proveedor, ['tipo' => 'compra', 'importe' => $importe, 'descripcion' => 'Módulos'], $this->admin);
    $vieja = $comprar('50000');
    $compra = $comprar('35000');
    $pagar = fn (array $d) => pdcComo($this->admin)->post(route('panel.finanzas.proveedores.store', $proveedor), $d + ['tipo' => 'pago', 'compra_id' => $compra->id,
        'descripcion' => 'Pago de Módulos', 'cuenta_financiera_id' => $this->binance->id, 'cotizacion' => '1750']);

    $pagar(['importe_moneda' => '101'])->assertSessionHasErrors('importe_moneda');
    expect(ProveedorMovimiento::query()->where('tipo', 'pago')->count())->toBe(0);

    // 20,01 USDT = $ 35.017,50: cubre la compra elegida (no la más antigua) y sobran $ 17,50.
    $pagar(['importe_moneda' => '20,01'])->assertSessionHasNoErrors();
    $pago = ProveedorMovimiento::query()->where('tipo', 'pago')->sole();
    $pendientes = Compras::pendientes($proveedor->id)->keyBy('id');
    expect($pago->importe)->toEqual('35017.50')->and($pago->descripcion)->toContain('USDT 20.01')
        ->and($pendientes[$compra->id]['pendiente'])->toBe('0.00')->and($pendientes[$vieja->id]['pendiente'])->toBe('50000.00')
        ->and(Tesoreria::saldoProveedor($proveedor->id)['deuda'])->toBe('49982.50')
        ->and(Cuentas::saldo($this->binance->id))->toBe('79.99');
    $pagar(['importe_moneda' => '1'])->assertSessionHasErrors('importe');
    pdcConsistente();

    Tesoreria::revertirProveedor($pago, 'Cargado por error', $this->admin);
    expect(Cuentas::saldo($this->binance->id))->toBe('100.00')->and(Tesoreria::saldoProveedor($proveedor->id)['deuda'])->toBe('85000.00');
    pdcConsistente();
});

test('con la caja del día cerrada el pago se rechaza con el motivo y no queda nada registrado', function () {
    pdcCargarBinance();
    Jornadas::iniciarCierre($this->admin);
    Jornadas::cerrar(['efectivo_contado' => '0'], $this->admin);

    pdcComo($this->admin)->post(route('panel.finanzas.gastos.store'), ['categoria_id' => $this->categoria->id, 'descripcion' => 'Hosting', 'medio' => 'transferencia',
        'cuenta_financiera_id' => $this->binance->id, 'importe_moneda' => '5', 'cotizacion' => '1750'])->assertSessionHasErrors('importe');
    expect(Gasto::query()->count())->toBe(0)->and(Cuentas::saldo($this->binance->id))->toBe('100.00');
});

// ---------------------------------------------------------------- caja del día por cuenta

test('la apertura cuenta cada cuenta de efectivo, ajusta la que difiere y cancelarla revierte los ajustes', function () {
    $mostrador = pdcEfectivo('Mostrador', '5000');
    $fuerte = pdcEfectivo('Caja fuerte', '20000');
    $ruta = route('panel.caja_dia.apertura');

    pdcComo($this->vendedor)->get(route('panel.caja_dia.index'))->assertInertia(fn (Assert $p) => $p->where('efectivo_esperado', '25000.00')->where('cuentas_efectivo', [
        ['id' => (string) $fuerte->id, 'nombre' => 'Caja fuerte', 'saldo' => '20000.00'], ['id' => (string) $mostrador->id, 'nombre' => 'Mostrador', 'saldo' => '5000.00'],
    ]));
    pdcComo($this->vendedor)->post($ruta, ['contado' => '25000'])->assertSessionHasErrors('contado');
    pdcComo($this->vendedor)->post($ruta, ['cuentas' => [$mostrador->id => '5000']])->assertSessionHasErrors("cuentas.{$fuerte->id}");
    // El total coincide, pero las cuentas no: igual pide el motivo.
    pdcComo($this->vendedor)->post($ruta, ['cuentas' => [$mostrador->id => '6000', $fuerte->id => '19000']])->assertSessionHasErrors('observaciones');

    pdcComo($this->vendedor)->post($ruta, ['cuentas' => [$mostrador->id => '6000', $fuerte->id => '19000'], 'observaciones' => 'Pasaron 1000 sin cargar', 'ajustar' => true])
        ->assertSessionHasNoErrors();
    expect(Cuentas::saldo($mostrador->id))->toBe('6000.00')->and(Cuentas::saldo($fuerte->id))->toBe('19000.00')
        ->and(CajaMovimiento::query()->where('tipo', 'ajuste')->count())->toBe(2);
    pdcConsistente();

    $jornada = Jornadas::de(Jornadas::hoy());
    pdcComo($this->vendedor)->post(route('panel.caja_dia.apertura.anular', $jornada), ['motivo' => 'Conté mal'])->assertSessionHasNoErrors();
    expect(Cuentas::saldo($mostrador->id))->toBe('5000.00')->and(Cuentas::saldo($fuerte->id))->toBe('20000.00')
        ->and($jornada->fresh()->apertura_at)->toBeNull();
    pdcConsistente();
});

test('el cierre ajusta cada cuenta y reabrir el día revierte todos sus ajustes', function () {
    $mostrador = pdcEfectivo('Mostrador', '5000');
    $fuerte = pdcEfectivo('Caja fuerte', '20000');
    Jornadas::iniciarCierre($this->vendedor);
    pdcComo($this->vendedor)->post(route('panel.caja_dia.cierre'), ['cuentas' => [$mostrador->id => '4900', $fuerte->id => '20050'], 'observaciones' => 'Diferencias del día', 'ajustar' => true])
        ->assertSessionHasNoErrors();
    expect(Cuentas::saldo($mostrador->id))->toBe('4900.00')->and(Cuentas::saldo($fuerte->id))->toBe('20050.00');

    pdcComo($this->admin)->post(route('panel.caja_dia.reabrir', Jornadas::de(Jornadas::hoy())), ['motivo' => 'Faltó una venta'])->assertSessionHasNoErrors();
    expect(Cuentas::saldo($mostrador->id))->toBe('5000.00')->and(Cuentas::saldo($fuerte->id))->toBe('20000.00')
        ->and(JornadaCajaEvento::query()->where('accion', 'reapertura')->sole()->datos['ajustes_revertidos'])->toHaveCount(2);
    pdcConsistente();
});

test('sin ninguna cuenta de efectivo la caja se abre igual y la diferencia entra en la cuenta del sistema', function () {
    pdcComo($this->vendedor)->get(route('panel.caja_dia.index'))->assertInertia(fn (Assert $p) => $p->where('cuentas_efectivo', [['id' => 'sin', 'nombre' => 'Efectivo', 'saldo' => '0.00']]));
    pdcComo($this->vendedor)->post(route('panel.caja_dia.apertura'), ['cuentas' => ['sin' => '100000'], 'observaciones' => 'Entró plata sin registrar', 'ajustar' => true])
        ->assertSessionHasNoErrors();

    expect(Jornadas::saldo('efectivo'))->toBe('100000.00')
        ->and(Jornadas::cuentasEfectivo())->toHaveCount(1)
        ->and(Jornadas::cuentasEfectivo()[0]['nombre'])->toBe('Efectivo desconocido');
});

test('quien no supervisa la caja no recibe los saldos de transferencias ni tarjetas', function () {
    Tesoreria::ingreso(['importe' => '3000', 'medio' => 'transferencia', 'concepto' => 'Ingreso'], $this->admin);

    pdcComo($this->vendedor)->get(route('panel.caja_dia.index'))->assertInertia(fn (Assert $p) => $p->where('medios', []));
    pdcComo($this->admin)->get(route('panel.caja_dia.index'))->assertInertia(fn (Assert $p) => $p->where('medios.0.medio', fn ($m) => $m !== 'efectivo'));
});

test('Finanzas › Caja muestra las aperturas y los cierres del período', function () {
    pdcEfectivo('Mostrador', '5000');
    pdcComo($this->vendedor)->post(route('panel.caja_dia.apertura'), ['contado' => '5200', 'observaciones' => 'Sobrante de ayer', 'ajustar' => true])->assertSessionHasNoErrors();
    Jornadas::iniciarCierre($this->vendedor);
    Jornadas::cerrar(['efectivo_contado' => '5200'], $this->vendedor);

    pdcComo($this->admin)->get(route('panel.finanzas.caja', ['desde' => Jornadas::hoy(), 'hasta' => Jornadas::hoy()]))->assertInertia(fn (Assert $p) => $p
        ->has('jornadas', 2)
        ->where('jornadas.0.accion', 'cierre')->where('jornadas.0.contado', '5200.00')->where('jornadas.0.ajustes', 0)
        ->where('jornadas.1.accion', 'apertura')->where('jornadas.1.diferencia', '200.00')->where('jornadas.1.usuario', 'Vendedora')->where('jornadas.1.ajustes', 1));
    pdcComo($this->admin)->get(route('panel.finanzas.caja', ['desde' => '2026-01-01', 'hasta' => '2026-01-02']))->assertInertia(fn (Assert $p) => $p->where('jornadas', []));
});
