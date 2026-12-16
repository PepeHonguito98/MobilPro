<?php

/**
 * Plan maestro económico — etapa 2: cuentas por pagar (antigüedad) y gastos recurrentes.
 */

use App\Models\GastoCategoria;
use App\Models\Proveedor;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\CuentasPorPagar;
use App\Support\Finanzas\GastosRecurrentes;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->hoy = now(CuentaCorriente::ZONA);
    $this->proveedor = Proveedor::create(['nombre' => 'Proveedor Por Pagar', 'activo' => true]);
    $this->compra = fn (string $importe, ?string $vence) => Tesoreria::movimientoProveedor($this->proveedor,
        ['tipo' => 'compra', 'importe' => $importe, 'vencimiento' => $vence, 'descripcion' => 'Compra'], $this->admin);
});

test('antigüedad: los pagos cubren primero lo más antiguo y el resto se reparte por tramos', function () {
    ($this->compra)('1000', $this->hoy->copy()->subDays(10)->format('Y-m-d'));
    ($this->compra)('500', $this->hoy->copy()->addDays(3)->format('Y-m-d'));
    ($this->compra)('300', $this->hoy->copy()->addDays(20)->format('Y-m-d'));
    ($this->compra)('200', null);
    Tesoreria::movimientoProveedor($this->proveedor, ['tipo' => 'pago', 'importe' => '400', 'medio' => 'transferencia'], $this->admin);

    $r = CuentasPorPagar::resumen();
    expect($r['tramos'])->toMatchArray(['vencido' => '600.00', 'semana' => '500.00', 'mes' => '300.00', 'despues' => '0.00', 'sin' => '200.00'])
        ->and($r['total'])->toBe('1600.00')
        ->and($r['documentos'])->toHaveCount(4);
});

test('un gasto recurrente solo se registra al confirmarlo y adelanta su fecha', function () {
    $cat = GastoCategoria::firstOrFail();
    $g = GastosRecurrentes::crear(['descripcion' => 'Alquiler del local', 'categoria_id' => $cat->id, 'importe' => '50000', 'medio' => 'transferencia',
        'periodicidad' => 'mensual', 'proxima_fecha' => '2026-01-31'], $this->admin);

    expect(DB::table('gastos')->count())->toBe(0)
        ->and(GastosRecurrentes::pendientes()->pluck('id')->all())->toBe([$g->id]);

    $gasto = GastosRecurrentes::registrar($g, ['importe' => '52000'], $this->admin);
    expect((float) $gasto->getRawOriginal('importe'))->toBe(52000.0)
        ->and($g->fresh()->proxima_fecha->format('Y-m-d'))->toBe('2026-02-28');

    GastosRecurrentes::registrar($g->fresh(), ['omitir' => true], $this->admin);
    expect(DB::table('gastos')->count())->toBe(1)->and($g->fresh()->proxima_fecha->format('Y-m-d'))->toBe('2026-03-28');

    GastosRecurrentes::activar($g, false);
    expect(fn () => GastosRecurrentes::registrar($g->fresh(), [], $this->admin))->toThrow(ValidationException::class);
    expect(fn () => GastosRecurrentes::crear(['descripcion' => 'x', 'categoria_id' => $cat->id, 'periodicidad' => 'diaria', 'proxima_fecha' => '2026-01-01'], $this->admin))->toThrow(ValidationException::class);
});

test('permisos de la pantalla de por pagar', function () {
    $this->actingAs(e17Usuario('tecnico'))->get(route('panel.finanzas.por_pagar'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('panel.finanzas.por_pagar'))->assertOk();
    $this->actingAs(e17Usuario('tecnico'))->post(route('panel.finanzas.recurrentes.store'), [])->assertForbidden();
});
