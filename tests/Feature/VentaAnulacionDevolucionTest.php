<?php

/** Anular una venta que ya tuvo una devolución: solo vuelve lo que falta, en la caja, la cuenta corriente y la contabilidad. */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Costos;
use App\Support\Ventas\Devoluciones;
use App\Support\Ventas\RegistroVentas;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador');
    $this->art = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 100, 'stock' => 5, 'activo' => true, 'calidad' => 'OLED']);
});

dataset('compradores', ['sin cliente' => [false, 'reintegro'], 'con cliente, reintegro' => [true, 'reintegro'], 'con cliente, saldo' => [true, 'saldo']]);

test('anular una venta con una devolución previa deja todo en cero', function (bool $conCliente, string $modalidad) {
    Costos::registrar('articulo', $this->art->id, '40.00', $this->admin);
    $cliente = $conCliente ? Cliente::create(['nombre' => 'Ana', 'apellido' => 'Paz']) : null;
    $venta = RegistroVentas::confirmar(['cliente_id' => $cliente?->id, 'lineas' => [['tipo' => 'articulo', 'id' => $this->art->id, 'cantidad' => 2]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '200']]], $this->admin);
    Devoluciones::registrar($venta, ['motivo' => 'Falla', 'modalidad' => $modalidad, 'medio' => 'efectivo',
        'items' => [['detalle_id' => $venta->detalles()->first()->id, 'cantidad' => 1, 'destino' => 'stock']]], $this->admin);
    RegistroVentas::anular($venta->fresh(), 'Error de carga', true, $this->admin);

    $caja = CajaMovimiento::query()->get()->reduce(fn ($t, $m) => Dinero::sumar($t, $m->sentido > 0 ? Dinero::normalizar($m->getRawOriginal('importe')) : Dinero::negar(Dinero::normalizar($m->getRawOriginal('importe')))), '0.00');
    expect($caja)->toBe('0.00')->and($this->art->fresh()->stock)->toBe(5);
    if ($cliente) {
        expect(CuentaCorriente::saldo($cliente->id))->toBe('0.00');
    }
    Contabilidad::sincronizar();
    $this->artisan('contabilidad:verificar')->assertSuccessful();
    $saldo = fn (string $clave) => Dinero::normalizar((string) DB::table('asiento_lineas')->where('cuenta_id', Contabilidad::cuenta($clave))->selectRaw('COALESCE(SUM(debe - haber), 0) AS s')->value('s'));
    expect(['clientes' => $saldo('clientes'), 'ventas' => $saldo('ventas'), 'cmv' => $saldo('cmv'), 'mercaderias' => $saldo('mercaderias')])
        ->toBe(['clientes' => '0.00', 'ventas' => '0.00', 'cmv' => '0.00', 'mercaderias' => '0.00']);
})->with('compradores');
