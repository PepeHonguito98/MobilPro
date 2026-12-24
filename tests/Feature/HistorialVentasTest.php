<?php

/**
 * Caja, etapa D: búsqueda de ventas por cliente y artículo; el historial completo es de socios y Programador.
 * El vendedor ve las ventas del día y las de pago pendiente (listado, detalle, comprobante y enlaces).
 */

use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Permisos\Permisos;
use App\Support\Ventas\RegistroVentas;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->socio = e17Usuario('socio');
    $this->cliente = Cliente::create(['nombre' => 'Lucía', 'apellido' => 'Gómez', 'categoria' => 'minorista']);
    $hoy = now(CuentaCorriente::ZONA);
    $this->hoy = hvVenta('VT-900001', $hoy->format('Y-m-d H:i:s'), 'pagada', 'Funda silicona', $this->cliente->id);
    $this->vieja = hvVenta('VT-900002', $hoy->copy()->subDays(20)->format('Y-m-d H:i:s'), 'pagada', 'Módulo A13 OLED', $this->cliente->id);
    $this->debe = hvVenta('VT-900003', $hoy->copy()->subDays(10)->format('Y-m-d H:i:s'), 'pendiente', 'Cargador rápido', null);
});

function hvVenta(string $numero, string $fecha, string $estado, string $producto, ?int $clienteId): Venta
{
    $v = Venta::query()->forceCreate(['numero' => $numero, 'fecha' => $fecha, 'estado' => $estado, 'cliente_id' => $clienteId, 'user_id' => test()->admin->id,
        'subtotal' => '1000.00', 'descuento' => '0.00', 'total' => '1000.00']);
    $v->detalles()->forceCreate(['descripcion' => $producto, 'cantidad' => 1, 'precio_unitario' => '1000.00', 'subtotal' => '1000.00', 'producto_tipo' => RegistroVentas::LINEA_OTRO, 'producto_id' => null]);

    return $v;
}

function hvComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function hvNumeros($respuesta): array
{
    return collect($respuesta->viewData('page')['props']['ventas']['data'])->pluck('numero')->sort()->values()->all();
}

test('el socio y el Programador buscan en todo el historial por cliente y por artículo', function () {
    foreach ([$this->socio, $this->admin] as $u) {
        expect(hvNumeros(hvComo($u)->get(route('panel.ventas.index'))))->toBe(['VT-900001', 'VT-900002', 'VT-900003'])
            ->and(hvNumeros(hvComo($u)->get(route('panel.ventas.index', ['buscar' => 'gómez']))))->toBe(['VT-900001', 'VT-900002'])
            ->and(hvNumeros(hvComo($u)->get(route('panel.ventas.index', ['buscar' => 'a13']))))->toBe(['VT-900002']);
        hvComo($u)->get(route('panel.ventas.show', $this->vieja))->assertOk();
        hvComo($u)->get(route('panel.ventas.index'))->assertInertia(fn ($p) => $p->where('historial_completo', true));
    }
});

test('el vendedor ve las ventas de hoy y las pendientes; las viejas no se listan ni se abren', function () {
    expect(hvNumeros(hvComo($this->vendedor)->get(route('panel.ventas.index'))))->toBe(['VT-900001', 'VT-900003'])
        ->and(hvNumeros(hvComo($this->vendedor)->get(route('panel.ventas.index', ['buscar' => 'a13']))))->toBe([])
        ->and(hvNumeros(hvComo($this->vendedor)->get(route('panel.ventas.index', ['buscar' => 'gómez']))))->toBe(['VT-900001']);
    hvComo($this->vendedor)->get(route('panel.ventas.index'))
        ->assertInertia(fn ($p) => $p->where('historial_completo', false)->where('mas_vendidos', [])->where('indicadores.anuladas_30', null));

    hvComo($this->vendedor)->get(route('panel.ventas.show', $this->hoy))->assertOk();
    hvComo($this->vendedor)->get(route('panel.ventas.show', $this->debe))->assertOk();
    hvComo($this->vendedor)->get(route('panel.ventas.show', $this->vieja))->assertForbidden();
    hvComo($this->vendedor)->get(route('panel.ventas.comprobante', $this->vieja))->assertForbidden();
});

test('desde la ficha del cliente el vendedor abre también sus ventas viejas, con un enlace firmado que vale solo para esa venta', function () {
    $enlaces = fn (User $u) => collect(hvComo($u)->get(route('panel.clientes.show', $this->cliente))->viewData('page')['props']['historial']['compras'])
        ->mapWithKeys(fn ($c) => [$c['numero'] => $c['enlace']])->all();

    $vendedor = $enlaces($this->vendedor);
    expect($vendedor['VT-900001'])->toBe(route('panel.ventas.show', $this->hoy, false))
        ->and($vendedor['VT-900002'])->toContain('signature=')
        ->and($enlaces($this->socio)['VT-900002'])->toBe(route('panel.ventas.show', $this->vieja, false));

    hvComo($this->vendedor)->get($vendedor['VT-900002'])->assertOk();
    // Sin la firma, o con la firma tocada para abrir otra venta, sigue cerrada; el comprobante y el listado no cambian.
    hvComo($this->vendedor)->get(route('panel.ventas.show', $this->vieja))->assertForbidden();
    $ajena = hvVenta('VT-900004', now(CuentaCorriente::ZONA)->subDays(30)->format('Y-m-d H:i:s'), 'pagada', 'Vidrio', null);
    hvComo($this->vendedor)->get(str_replace('/ventas/'.$this->vieja->id, '/ventas/'.$ajena->id, $vendedor['VT-900002']))->assertForbidden();
    hvComo($this->vendedor)->get(route('panel.ventas.comprobante', $this->vieja))->assertForbidden();
    expect(hvNumeros(hvComo($this->vendedor)->get(route('panel.ventas.index'))))->toBe(['VT-900001', 'VT-900003']);

    // Vencido, ya no abre.
    $this->travel(13)->hours();
    hvComo($this->vendedor)->get($vendedor['VT-900002'])->assertForbidden();
});

test('el origen de cada movimiento de cuenta corriente lleva a su venta', function () {
    ClienteMovimiento::query()->forceCreate(['cliente_id' => $this->cliente->id, 'tipo' => 'cargo', 'signo' => -1, 'importe' => '1000.00',
        'fecha' => now(), 'concepto' => 'Venta VT-900002', 'user_id' => $this->admin->id, 'origen_type' => 'venta', 'origen_id' => $this->vieja->id]);

    $mov = hvComo($this->vendedor)->get(route('panel.clientes.show', $this->cliente))->viewData('page')['props']['movimientos']['data'][0];
    expect($mov['origen_texto'])->toBe('Venta VT-900002')
        ->and($mov['origen_enlace'])->toContain('signature=');
    hvComo($this->vendedor)->get($mov['origen_enlace'])->assertOk();
});

test('solo socio y Programador tienen el historial completo', function () {
    expect(Permisos::ROLES['socio'][2])->toContain('ventas.historial')
        ->and(Permisos::ROLES['vendedor'][2])->not->toContain('ventas.historial')
        ->and($this->admin->can('ventas.historial'))->toBeTrue()
        ->and($this->vendedor->can('ventas.historial'))->toBeFalse();
    hvComo(e17Usuario('tecnico'))->get(route('panel.ventas.index'))->assertForbidden();
});
