<?php

/**
 * Una orden cerrada no cambia por caminos laterales: sus repuestos no vuelven al stock (tampoco al revertir la compra
 * con un retiro de caja) y una cotización que quedó abierta no se aprueba, porque cargaría una deuda nueva.
 */

use App\Models\ArticuloInventario;
use App\Models\ClienteMovimiento;
use App\Models\OrdenReparacion;
use App\Models\RetiroCaja;
use App\Models\RetiroRendicion;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Tesoreria;
use App\Support\Ordenes\TallerOrden;
use App\Support\Reseteo\ReseteoDatos;
use App\Support\Tesoreria\Retiros;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador');
    $this->articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => 5, 'activo' => true]);
    Costos::registrar('articulo', $this->articulo->id, '6000', $this->admin);
    $this->orden = e17Orden($this->admin);
    $this->orden->forceFill(['estado' => 'en_diagnostico'])->save();
});

/** Deja la orden lista y la entrega por el servicio real. */
function ocEntregar(OrdenReparacion $o): void
{
    $o->forceFill(['estado' => 'listo_para_retirar'])->save();
    TallerOrden::entregar($o, ['retirado_por' => 'Cliente'], test()->admin);
}

test('un repuesto de una orden entregada no se devuelve al stock', function () {
    $repuesto = TallerOrden::usarRepuesto($this->orden, ['articulo_inventario_id' => $this->articulo->id, 'cantidad' => 1], $this->admin);
    ocEntregar($this->orden);

    $this->actingAs($this->admin)->post(route('panel.ordenes.repuestos.devolver', [$this->orden, $repuesto]), [])->assertSessionHasErrors('motivo');

    expect($repuesto->fresh()->estado)->toBe('usado')
        ->and($this->articulo->fresh()->stock)->toBe(4);
});

test('no se revierte la compra con un retiro si su repuesto ya se entregó en una orden', function () {
    Tesoreria::ingreso(['importe' => '50000', 'medio' => 'efectivo', 'concepto' => 'Fondo inicial'], $this->admin);
    $this->actingAs($this->admin)->post(route('panel.caja_dia.retiros.store'), ['importe' => '10000', 'motivo' => 'Comprar repuestos', 'responsable_id' => $this->admin->id])
        ->assertSessionHasNoErrors();
    $retiro = RetiroCaja::query()->sole();
    $this->post(route('panel.caja_dia.retiros.compra', $retiro), ['lineas' => [
        ['articulo_inventario_id' => $this->articulo->id, 'cantidad' => 1, 'importe' => '6500', 'orden_id' => $this->orden->id],
    ]])->assertSessionHasNoErrors();
    ocEntregar($this->orden);

    expect(fn () => Retiros::revertirCompra(RetiroRendicion::query()->where('tipo', 'mercaderia')->sole(), 'Cargada por error', $this->admin))
        ->toThrow(ValidationException::class, 'ya se entregó')
        ->and($this->orden->repuestos()->sole()->estado)->toBe('usado')
        ->and($this->articulo->fresh()->stock)->toBe(5);
});

test('una cotización abierta no se aprueba con la orden cerrada, pero se puede rechazar', function (string $estado) {
    $cotizacion = e17CotizarYAprobar($this->orden, $this->admin, '30000', aprobar: false);
    $this->orden->fresh()->forceFill(['estado' => $estado])->save();
    $decidir = fn (string $decision) => $this->actingAs($this->admin)->post(route('panel.ordenes.cotizaciones.decidir', [$this->orden, $cotizacion]), [
        'decision' => $decision, 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'whatsapp',
    ]);

    $decidir('aprobada')->assertSessionHasErrors('decision');
    expect(ClienteMovimiento::query()->count())->toBe(0)
        ->and($cotizacion->fresh()->estado)->toBe('enviada');

    $decidir('rechazada')->assertSessionHasNoErrors();
    expect($cotizacion->fresh()->estado)->toBe('rechazada');
})->with(['cancelado', 'entregado', 'abandonada']);

test('el reseteo de órdenes incluye las comprobaciones del técnico', function () {
    config(['reseteo.permitir_base_real' => true]);
    DB::table('orden_checklist_tecnico')->insert(['orden_id' => $this->orden->id, 'texto' => 'Probar cámara', 'hecho' => false, 'user_id' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);

    ReseteoDatos::ejecutar(['ordenes'], $this->admin);

    expect(OrdenReparacion::query()->count())->toBe(0)
        ->and(DB::table('orden_checklist_tecnico')->count())->toBe(0);
});
