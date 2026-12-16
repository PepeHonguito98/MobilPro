<?php

/**
 * Plan maestro económico — Etapa 3A: desglose neto / impuesto / total (estructura neutral).
 * Es información adicional: no cambia totales, asientos ni saldos.
 */

use App\Models\Alicuota;
use App\Models\ArticuloInventario;
use App\Models\Asiento;
use App\Models\CajaMovimiento;
use App\Models\ComprobanteDesglose;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\Venta;
use App\Support\Avatar\Importes;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\Etapa3A;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Tesoreria;
use App\Support\Impuestos\Desglose;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    Contabilidad::olvidarCuentas();
    $this->gasto = fn (string $importe) => Tesoreria::gasto(
        ['categoria_id' => GastoCategoria::firstOrFail()->id, 'descripcion' => 'Compra con IVA', 'importe' => $importe, 'medio' => 'transferencia',
            'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i')], null, $this->admin);
});

test('partir: el importe incluye el impuesto o es el neto, con redondeo a centavos', function () {
    expect(Desglose::partir('12100', '21', true))->toBe(['neto' => '10000.00', 'impuesto' => '2100.00', 'total' => '12100.00'])
        ->and(Desglose::partir('10000', '21', false))->toBe(['neto' => '10000.00', 'impuesto' => '2100.00', 'total' => '12100.00'])
        ->and(Desglose::partir('1000', '10.5', true))->toBe(['neto' => '904.98', 'impuesto' => '95.02', 'total' => '1000.00'])
        ->and(Desglose::partir('500', '0', true))->toBe(['neto' => '500.00', 'impuesto' => '0.00', 'total' => '500.00']);
    expect(fn () => Desglose::partir('100', '120', true))->toThrow(InvalidArgumentException::class);
});

test('registrar: guarda las líneas con la tasa copiada, no cambia el total ni los asientos y no se repite', function () {
    $general = Alicuota::create(['nombre' => 'General', 'tasa' => '21']);
    $reducida = Alicuota::create(['nombre' => 'Reducida', 'tasa' => '10.5']);
    $gasto = ($this->gasto)('13100');
    Contabilidad::sincronizar($this->admin);
    $asientos = Asiento::count();

    $lineas = Desglose::registrar($gasto, [
        ['alicuota_id' => $general->id, 'importe' => '12100', 'incluido' => true],
        ['alicuota_id' => $reducida->id, 'importe' => '1000', 'incluido' => true],
    ], '13100', $this->admin);

    expect($lineas)->toHaveCount(2)
        ->and($lineas->sum(fn ($l) => (float) $l->impuesto))->toBe(2195.02)
        ->and((float) $gasto->fresh()->getRawOriginal('importe'))->toBe(13100.0)
        ->and(Asiento::count())->toBe($asientos);

    // Un cambio posterior de la alícuota no altera lo ya registrado.
    $general->update(['tasa' => '27']);
    expect((float) $lineas->first()->fresh()->getRawOriginal('tasa'))->toBe(21.0);

    // Una sola vez; las líneas no se editan ni se borran.
    expect(fn () => Desglose::registrar($gasto, [['alicuota_id' => $general->id, 'importe' => '13100', 'incluido' => true]], '13100'))->toThrow(ValidationException::class);
    expect(fn () => $lineas->first()->update(['neto' => '1']))->toThrow(LogicException::class)
        ->and(fn () => $lineas->first()->delete())->toThrow(LogicException::class);
});

test('registrar: las líneas tienen que sumar el total y las alícuotas deben estar activas', function () {
    $general = Alicuota::create(['nombre' => 'General', 'tasa' => '21']);
    $vieja = Alicuota::create(['nombre' => 'Vieja', 'tasa' => '5', 'activa' => false]);
    $gasto = ($this->gasto)('1000');

    expect(fn () => Desglose::registrar($gasto, [['alicuota_id' => $general->id, 'importe' => '900', 'incluido' => true]], '1000'))->toThrow(ValidationException::class)
        ->and(fn () => Desglose::registrar($gasto, [['alicuota_id' => $vieja->id, 'importe' => '1000', 'incluido' => true]], '1000'))->toThrow(ValidationException::class)
        ->and(fn () => Desglose::registrar($gasto, [], '1000'))->toThrow(ValidationException::class)
        ->and(ComprobanteDesglose::count())->toBe(0);

    // Con la alícuota sobre el neto, el total del comprobante es el neto más el impuesto.
    Desglose::registrar($gasto, [['alicuota_id' => $general->id, 'importe' => '826.45', 'incluido' => false]], '1000.00');
    expect((float) ComprobanteDesglose::sole()->getRawOriginal('impuesto'))->toBe(173.55);
});

test('las alícuotas no se borran: se desactivan', function () {
    $a = Alicuota::create(['nombre' => 'General', 'tasa' => '21']);
    expect(fn () => $a->delete())->toThrow(LogicException::class);
    $a->update(['activa' => false]);
    expect($a->fresh()->activa)->toBeFalse()->and(Etapa3A::migrada())->toBeTrue();
});

test('gasto: sin alícuota no cambia nada; con alícuota incluida se parte el importe y con neto el total suma el impuesto', function () {
    $general = Alicuota::create(['nombre' => 'General', 'tasa' => '21']);
    $base = ['categoria_id' => GastoCategoria::firstOrFail()->id, 'descripcion' => 'Gasto de prueba', 'medio' => 'transferencia'];

    $this->actingAs($this->admin)->post(route('panel.finanzas.gastos.store'), $base + ['importe' => '1000'])->assertSessionHasNoErrors();
    expect(ComprobanteDesglose::count())->toBe(0);

    $this->actingAs($this->admin)->post(route('panel.finanzas.gastos.store'), $base + ['importe' => '12100', 'alicuota_id' => $general->id, 'importe_modo' => 'incluido'])->assertSessionHasNoErrors();
    $incluido = Gasto::latest('id')->firstOrFail();
    expect((float) $incluido->getRawOriginal('importe'))->toBe(12100.0)
        ->and((float) ComprobanteDesglose::sole()->getRawOriginal('neto'))->toBe(10000.0);

    $this->actingAs($this->admin)->post(route('panel.finanzas.gastos.store'), $base + ['importe' => '10000', 'alicuota_id' => $general->id, 'importe_modo' => 'neto'])->assertSessionHasNoErrors();
    $neto = Gasto::latest('id')->firstOrFail();
    expect((float) $neto->getRawOriginal('importe'))->toBe(12100.0)
        ->and((float) CajaMovimiento::where('referencia_id', $neto->id)->where('referencia_type', 'gasto')->sole()->getRawOriginal('importe'))->toBe(12100.0)
        ->and(ComprobanteDesglose::count())->toBe(2);

    // Sin indicar si el importe es neto o incluye el impuesto, o con una alícuota inactiva, no se registra nada.
    $gastos = Gasto::count();
    $this->actingAs($this->admin)->post(route('panel.finanzas.gastos.store'), $base + ['importe' => '500', 'alicuota_id' => $general->id])->assertSessionHasErrors('importe_modo');
    $general->update(['activa' => false]);
    $this->actingAs($this->admin)->post(route('panel.finanzas.gastos.store'), $base + ['importe' => '500', 'alicuota_id' => $general->id, 'importe_modo' => 'neto'])->assertSessionHasErrors('alicuota_id');
    expect(Gasto::count())->toBe($gastos);
});

test('compra a proveedor: se desglosa; en un pago no se admite', function () {
    $general = Alicuota::create(['nombre' => 'General', 'tasa' => '21']);
    $proveedor = Proveedor::create(['nombre' => 'Repuestos Sur', 'activo' => true]);

    $this->actingAs($this->admin)->post(route('panel.finanzas.proveedores.store', $proveedor), ['tipo' => 'compra', 'importe' => '10000', 'alicuota_id' => $general->id, 'importe_modo' => 'neto'])->assertSessionHasNoErrors();
    $compra = ProveedorMovimiento::where('tipo', 'compra')->sole();
    expect((float) $compra->getRawOriginal('importe'))->toBe(12100.0)
        ->and((float) ComprobanteDesglose::sole()->getRawOriginal('impuesto'))->toBe(2100.0);

    $this->actingAs($this->admin)->post(route('panel.finanzas.proveedores.store', $proveedor), ['tipo' => 'pago', 'importe' => '500', 'medio' => 'efectivo', 'alicuota_id' => $general->id, 'importe_modo' => 'neto'])->assertSessionHasErrors('alicuota_id');
    expect(ProveedorMovimiento::where('tipo', 'pago')->count())->toBe(0);
});

test('venta: con importe neto el total suma el impuesto, con incluido no cambia; el modo avatar no corrige su importe', function () {
    $general = Alicuota::create(['nombre' => 'General', 'tasa' => '21']);
    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 10000, 'stock' => 50, 'activo' => true, 'calidad' => 'OLED']);
    $vender = fn (array $extra, string $pago) => $this->actingAs($this->admin)->post(route('panel.ventas.store'), $extra + [
        'lineas' => [['tipo' => 'articulo', 'id' => $articulo->id, 'cantidad' => 1]], 'pagos' => [['medio' => 'efectivo', 'importe' => $pago]], 'descuento' => '0'])->assertSessionHasNoErrors();

    $vender([], '10000');
    $vender(['alicuota_id' => $general->id, 'importe_modo' => 'incluido'], '10000');
    $incluido = Venta::latest('id')->firstOrFail();
    expect((float) $incluido->getRawOriginal('total'))->toBe(10000.0)
        ->and((float) ComprobanteDesglose::sole()->getRawOriginal('neto'))->toBe(8264.46);

    $vender(['alicuota_id' => $general->id, 'importe_modo' => 'neto'], '12100');
    $neto = Venta::latest('id')->firstOrFail();
    expect((float) $neto->getRawOriginal('subtotal'))->toBe(10000.0)
        ->and((float) $neto->getRawOriginal('total'))->toBe(12100.0)
        ->and($neto->estado)->toBe('pagada')
        ->and(Desglose::deComprobante($neto)[0]['impuesto'])->toBe('2100.00')
        ->and(Desglose::tiene($neto))->toBeTrue()
        ->and(Importes::bloqueoVenta($neto))->toContain('desglose impositivo');

    // El total de la venta es el que se cobra: con 10.000 queda pendiente (sin cliente no se admite).
    $this->actingAs($this->admin)->post(route('panel.ventas.store'), ['alicuota_id' => $general->id, 'importe_modo' => 'neto',
        'lineas' => [['tipo' => 'articulo', 'id' => $articulo->id, 'cantidad' => 1]], 'pagos' => [['medio' => 'efectivo', 'importe' => '10000']], 'descuento' => '0'])->assertSessionHasErrors('pagos');
});

test('alícuotas en Ajustes: exigen el permiso, no se repiten ni se borran y el cambio de tasa no altera lo registrado', function () {
    $sinPermiso = e17Usuario('vendedor');
    $this->actingAs($sinPermiso)->post(route('panel.ajustes.alicuotas.store'), ['nombre' => 'General', 'tasa' => '21'])->assertForbidden();

    $this->actingAs($this->admin)->post(route('panel.ajustes.alicuotas.store'), ['nombre' => 'General', 'tasa' => '21,00'])->assertSessionHasNoErrors();
    $alicuota = Alicuota::sole();
    expect($alicuota->activa)->toBeTrue()->and((float) $alicuota->getRawOriginal('tasa'))->toBe(21.0);

    $this->actingAs($this->admin)->post(route('panel.ajustes.alicuotas.store'), ['nombre' => 'General', 'tasa' => '10'])->assertSessionHasErrors('nombre');
    $this->actingAs($this->admin)->post(route('panel.ajustes.alicuotas.store'), ['nombre' => 'Rara', 'tasa' => '150'])->assertSessionHasErrors('tasa');
    $this->actingAs($sinPermiso)->put(route('panel.ajustes.alicuotas.update', $alicuota), ['nombre' => 'General', 'tasa' => '5', 'activa' => true])->assertForbidden();

    $gasto = ($this->gasto)('1000');
    Desglose::registrar($gasto, [['alicuota_id' => $alicuota->id, 'importe' => '1000', 'incluido' => true]], '1000');
    $this->actingAs($this->admin)->put(route('panel.ajustes.alicuotas.update', $alicuota), ['nombre' => 'General', 'tasa' => '27', 'activa' => false])->assertSessionHasNoErrors();
    expect((float) $alicuota->fresh()->getRawOriginal('tasa'))->toBe(27.0)->and($alicuota->fresh()->activa)->toBeFalse()
        ->and((float) ComprobanteDesglose::sole()->getRawOriginal('tasa'))->toBe(21.0);

    // La pantalla de Ajustes la recibe con los permisos del usuario.
    $this->actingAs($this->admin)->get(route('panel.ajustes'))->assertInertia(fn ($p) => $p->where('puede_impuestos', true)->has('alicuotas', 1));
});
