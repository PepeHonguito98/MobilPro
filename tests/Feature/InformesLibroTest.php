<?php

/**
 * Informes: libro de ingresos y egresos por categoría y tabla de flujo de efectivo; Balances: tendencia del saldo;
 * Cuentas: color y selección de cuentas para los gráficos.
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\GastoCategoria;
use App\Models\User;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->travelTo(now('America/Argentina/Buenos_Aires')->setDate(2026, 12, 14)->setTime(12, 0));
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco Prueba', 'tipo' => 'efectivo', 'color' => '#FF0000'], $this->admin);
    $this->alquiler = GastoCategoria::where('nombre', 'like', 'Alquiler%')->firstOrFail();
    $this->servicios = GastoCategoria::where('nombre', 'like', 'Servicios%')->firstOrFail();
});

function ilComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function ilMov(string $tipo, string $importe, string $fecha, ?int $cuenta = null, ?int $sentido = null): CajaMovimiento
{
    return Caja::registrar(['tipo' => $tipo, 'importe' => $importe, 'medio' => 'efectivo', 'concepto' => $tipo, 'fecha' => $fecha, 'sin_cuenta' => $cuenta === null,
        'cuenta_financiera_id' => $cuenta] + ($sentido ? ['sentido' => $sentido] : []), test()->admin);
}

test('libro: gastos por categoría, venta repartida por líneas, reparaciones, reversiones y variación', function () {
    // Venta de $10.000 (módulo $6.000 + accesorio $4.000) cobrada en dos pagos.
    $modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 6000, 'stock' => 5, 'activo' => true, 'categoria' => 'modulo']);
    $accesorio = ArticuloInventario::create(['marca' => 'GEN', 'modelo' => 'Funda', 'precio_venta' => 4000, 'stock' => 5, 'activo' => true, 'categoria' => 'accesorio']);
    ilComo($this->admin)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $modulo->id, 'cantidad' => 1, 'precio' => null], ['tipo' => 'articulo', 'id' => $accesorio->id, 'cantidad' => 1, 'precio' => null]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '7000'], ['medio' => 'efectivo', 'importe' => '3000']], 'descuento' => '0',
    ])->assertSessionHasNoErrors();
    DB::table('caja_movimientos')->where('tipo', 'cobro_venta')->update(['fecha' => '2026-12-03 10:00:00']);

    ilMov('cobro_orden', '20000', '2026-12-04 10:00');
    Tesoreria::gasto(['categoria_id' => $this->alquiler->id, 'descripcion' => 'Alquiler', 'importe' => '15000', 'medio' => 'efectivo', 'fecha' => '2026-12-05 10:00'], null, $this->admin);
    $luz = Tesoreria::gasto(['categoria_id' => $this->servicios->id, 'descripcion' => 'Luz', 'importe' => '3000', 'medio' => 'efectivo', 'fecha' => '2026-12-06 10:00'], null, $this->admin);
    Tesoreria::anularGasto($luz, 'Cargado por error', $this->admin);
    // Fondo anterior a los dos períodos: no entra en el informe.
    ilMov('ingreso', '50000', '2026-10-10 10:00');
    // Período anterior (14 al 30 de noviembre): alquiler 30.000.
    Tesoreria::gasto(['categoria_id' => $this->alquiler->id, 'descripcion' => 'Alquiler', 'importe' => '30000', 'medio' => 'efectivo', 'fecha' => '2026-11-20 10:00'], null, $this->admin);

    ilComo($this->admin)->get(route('panel.finanzas.informes', ['desde' => '2026-12-01', 'hasta' => '2026-12-14']))->assertOk()->assertInertia(function ($p) {
        $p->where('libro.ingresos.total', '30000.00')
            ->where('libro.egresos.total', '-15000.00')
            ->where('libro.neto', '15000.00')
            ->where('libro.ingresos.categorias', fn ($c) => collect($c)->pluck('importe', 'clave')->only(['reparaciones', 'venta_repuestos', 'venta_otros'])->all()
                === ['reparaciones' => '20000.00', 'venta_repuestos' => '6000.00', 'venta_otros' => '4000.00'])
            ->where('libro.egresos.categorias', fn ($c) => collect($c)->firstWhere('clave', 'gasto:'.test()->alquiler->id)['variacion'] === '-50'
                && collect($c)->firstWhere('clave', 'gasto:'.test()->servicios->id)['importe'] === '0.00')
            ->where('tabla_flujo.ingresos.cantidad', 3)
            ->where('tabla_flujo.egresos.cantidad', 1)
            ->where('tabla_flujo.dias', 14)
            ->where('tabla_flujo.ingresos.por_dia', '2142.86')
            ->where('tabla_flujo.ingresos.por_movimiento', '10000.00')
            ->where('tabla_flujo.neto', '15000.00');
    });
});

test('color y selección de cuentas: se guardan por usuario y filtran el flujo y la tendencia', function () {
    expect(DB::table('cuentas_financieras')->where('id', $this->banco->id)->value('color'))->toBe('#ff0000');
    ilComo($this->admin)->put(route('panel.finanzas.cuentas.update', $this->banco), ['nombre' => 'Banco Prueba', 'color' => 'rojo'])->assertSessionHasErrors('color');

    ilMov('cobro_orden', '1000', '2026-12-02 10:00', $this->banco->id);
    ilMov('cobro_orden', '500', '2026-12-03 10:00');
    ilMov('gasto', '200', '2026-12-10 10:00', $this->banco->id);

    ilComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertInertia(fn ($p) => $p
        ->where('flujo.actual.neto', '1300.00')
        ->where('seleccion', fn ($s) => collect($s)->firstWhere('id', $this->banco->id)['color'] === '#ff0000'
            && collect($s)->firstWhere('id', 0)['nombre'] === 'Sin cuenta asignada'));

    ilComo($this->admin)->put(route('panel.finanzas.cuentas.seleccion'), ['ocultas' => [0]])->assertSessionHasNoErrors();
    ilComo($this->admin)->put(route('panel.finanzas.cuentas.seleccion'), ['ocultas' => [99999]])->assertSessionHasErrors('ocultas.0');
    expect($this->admin->fresh()->preferencias['cuentas_ocultas']['produccion'])->toBe([0]);

    ilComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertInertia(fn ($p) => $p->where('flujo.actual.neto', '800.00'));
    ilComo($this->admin)->get(route('panel.finanzas.balances', ['t_desde' => '2026-12-01', 't_hasta' => '2026-12-14']))->assertOk()->assertInertia(fn ($p) => $p
        ->where('tendencia.saldo', '800.00')
        ->where('tendencia.saldo_anterior', '0.00')
        ->where('tendencia.dias.1.saldo', '1000.00')
        ->where('tendencia.dias.13.saldo', '800.00')
        ->where('tendencia.por_cuenta', fn ($c) => collect($c)->pluck('saldo', 'nombre')->all() === ['Banco Prueba' => '800.00']));

    // Otro usuario ve todas las cuentas.
    ilComo(e17Usuario('socio'))->get(route('panel.finanzas.cuentas'))->assertInertia(fn ($p) => $p->where('flujo.actual.neto', '1300.00'));
    ilComo(e17Usuario('tecnico'))->put(route('panel.finanzas.cuentas.seleccion'), ['ocultas' => []])->assertForbidden();
});
