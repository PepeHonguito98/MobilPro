<?php

/**
 * Repuestos de la orden: pedido para pruebas (sale del stock, no cuenta en el costo), confirmarlo, devolverlo o darlo
 * de baja (no vuelve al stock ni cuenta en el costo), y el costo del repuesto fuera del inventario.
 * Los del inventario cuentan por su precio de venta (decisión del propietario, diciembre de 2026), no por su costo.
 */

use App\Models\ArticuloInventario;
use App\Models\InventarioMovimiento;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Finanzas\Costos;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->orden = e17Orden($this->admin);
    rpComo($this->admin)->post(route('panel.ordenes.estado', $this->orden), ['estado' => 'en_diagnostico'])->assertSessionHasNoErrors();
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => 5, 'activo' => true, 'calidad' => 'OLED']);
    Costos::registrar('articulo', $this->modulo->id, '6000', $this->admin);
});

function rpComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function rpPedir(array $datos, ?User $u = null): mixed
{
    return rpComo($u ?? test()->admin)->post(route('panel.ordenes.repuestos.store', test()->orden), $datos + ['cantidad' => 1]);
}

function rpCosto(OrdenReparacion $o): string
{
    return Costos::margenOrden($o->id)['costo'];
}

test('pedido para pruebas: sale del stock, no cuenta en el costo; al confirmarlo cuenta', function () {
    rpPedir(['articulo_inventario_id' => $this->modulo->id, 'prueba' => true])->assertSessionHasNoErrors();
    $r = $this->orden->repuestos()->sole();

    expect($r->estado)->toBe('prueba')
        ->and($this->modulo->fresh()->stock)->toBe(4)
        ->and(rpCosto($this->orden))->toBe('0.00');

    rpComo($this->admin)->post(route('panel.ordenes.repuestos.confirmar', [$this->orden, $r]))->assertSessionHasNoErrors();
    expect($r->fresh()->estado)->toBe('usado')
        ->and($this->modulo->fresh()->stock)->toBe(4)
        ->and(rpCosto($this->orden))->toBe('25000.00');

    // No se confirma dos veces.
    rpComo($this->admin)->post(route('panel.ordenes.repuestos.confirmar', [$this->orden, $r]))->assertSessionHasErrors('repuesto');
    rpComo($this->admin)->get(route('panel.ordenes.show', $this->orden))->assertInertia(fn ($p) => $p
        ->where('orden.costo_repuestos', ['total' => '25000.00', 'completo' => true])
        ->where('orden.repuestos.0.costo_unitario', '25000.00'));
});

test('en prueba que no funciona: devolver reintegra el stock; dar de baja no, pide motivo y no cuenta en el costo', function () {
    rpPedir(['articulo_inventario_id' => $this->modulo->id, 'prueba' => true])->assertSessionHasNoErrors();
    rpPedir(['articulo_inventario_id' => $this->modulo->id, 'prueba' => true])->assertSessionHasNoErrors();
    [$sano, $roto] = $this->orden->repuestos()->orderBy('id')->get()->all();
    expect($this->modulo->fresh()->stock)->toBe(3);

    rpComo($this->admin)->post(route('panel.ordenes.repuestos.devolver', [$this->orden, $sano]), [])->assertSessionHasNoErrors();
    rpComo($this->admin)->post(route('panel.ordenes.repuestos.baja', [$this->orden, $roto]), ['motivo' => ''])->assertSessionHasErrors('motivo');
    rpComo($this->admin)->post(route('panel.ordenes.repuestos.baja', [$this->orden, $roto]), ['motivo' => 'No dio imagen al probarlo'])->assertSessionHasNoErrors();

    expect($sano->fresh()->estado)->toBe('devuelto')
        ->and($roto->fresh()->estado)->toBe('baja')
        ->and($roto->fresh()->motivo_devolucion)->toBe('No dio imagen al probarlo')
        ->and($roto->fresh()->devuelto_por)->toBe($this->admin->id)
        ->and($this->modulo->fresh()->stock)->toBe(4)
        ->and(rpCosto($this->orden))->toBe('0.00');

    // Ni uno devuelto ni uno dado de baja se confirman, devuelven o dan de baja otra vez.
    rpComo($this->admin)->post(route('panel.ordenes.repuestos.confirmar', [$this->orden, $sano]))->assertSessionHasErrors('repuesto');
    rpComo($this->admin)->post(route('panel.ordenes.repuestos.devolver', [$this->orden, $roto]), [])->assertSessionHasErrors('motivo');
    rpComo($this->admin)->post(route('panel.ordenes.repuestos.baja', [$this->orden, $sano]), ['motivo' => 'Otra vez'])->assertSessionHasErrors('motivo');
    expect($this->modulo->fresh()->stock)->toBe(4);
});

test('un repuesto registrado también se puede dar de baja y deja de contar en el costo', function () {
    rpPedir(['articulo_inventario_id' => $this->modulo->id])->assertSessionHasNoErrors();
    $r = $this->orden->repuestos()->sole();
    expect(rpCosto($this->orden))->toBe('25000.00');

    rpComo($this->admin)->post(route('panel.ordenes.repuestos.baja', [$this->orden, $r]), ['motivo' => 'Se rompió al instalarlo'])->assertSessionHasNoErrors();
    expect(rpCosto($this->orden))->toBe('0.00')->and($this->modulo->fresh()->stock)->toBe(4);
});

test('el costo del repuesto fuera del inventario lo carga también el técnico; sin ver importes no se envía', function () {
    rpPedir(['descripcion' => 'Flex de carga (comprado afuera)', 'costo' => '3500,50'])->assertSessionHasNoErrors();
    rpPedir(['descripcion' => 'Otro flex', 'costo' => 'mucho'])->assertSessionHasErrors('costo');
    expect(rpCosto($this->orden))->toBe('3500.50');

    $tecnico = e17Usuario('tecnico');
    rpPedir(['descripcion' => 'Tornillo', 'costo' => '999'], $tecnico)->assertSessionHasNoErrors();
    expect($this->orden->repuestos()->where('descripcion', 'Tornillo')->value('costo_unitario'))->toEqual(999)
        ->and(rpCosto($this->orden))->toBe('4499.50');
    rpComo($tecnico)->get(route('panel.ordenes.show', $this->orden))->assertInertia(fn ($p) => $p
        ->where('orden.costo_repuestos', ['total' => '4499.50', 'completo' => true]));

    rpComo(e17Usuario('asistente'))->get(route('panel.ordenes.show', $this->orden))->assertOk()->assertInertia(fn ($p) => $p
        ->where('orden.costo_repuestos', null)
        ->where('orden.repuestos.0.costo_unitario', null));
});

test('sin permiso de trabajar la orden no se confirma ni se da de baja', function () {
    rpPedir(['articulo_inventario_id' => $this->modulo->id, 'prueba' => true])->assertSessionHasNoErrors();
    $r = $this->orden->repuestos()->sole();
    $vendedor = e17Usuario('vendedor');

    rpComo($vendedor)->post(route('panel.ordenes.repuestos.confirmar', [$this->orden, $r]))->assertForbidden();
    rpComo($vendedor)->post(route('panel.ordenes.repuestos.baja', [$this->orden, $r]), ['motivo' => 'No funciona'])->assertForbidden();
    expect($r->fresh()->estado)->toBe('prueba');
});

// --- Guardar los elegidos en ORDEN LISTA sin terminar la orden ---------------------------

function rpGuardar(array $datos, ?User $u = null): mixed
{
    return rpComo($u ?? test()->admin)->post(route('panel.ordenes.repuestos.guardar', test()->orden), $datos);
}

test('guardar deja los repuestos en la orden sin terminarla: stock y costo en el momento', function () {
    rpGuardar([
        'repuestos' => [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 2]],
        'externos' => [['descripcion' => 'Flex comprado afuera', 'costo' => '1.500,50', 'cantidad' => 1]],
    ])->assertSessionHasNoErrors();

    expect($this->orden->fresh()->estado)->toBe('en_diagnostico')
        ->and($this->modulo->fresh()->stock)->toBe(3)
        ->and(InventarioMovimiento::query()->where('origen_type', 'orden_repuesto')->count())->toBe(1)
        ->and(rpCosto($this->orden))->toBe('51500.50');
    rpComo($this->admin)->get(route('panel.ordenes.show', $this->orden))->assertInertia(fn ($p) => $p->has('orden.repuestos', 2)
        ->where('orden.repuestos.0.estado', 'usado')->where('orden.repuestos.1.externo', true));
});

test('guardar como prueba: también los de afuera quedan en prueba y no cuentan en el costo', function () {
    rpGuardar([
        'prueba' => true,
        'repuestos' => [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1]],
        'externos' => [['descripcion' => 'Flex', 'costo' => '1500']],
    ])->assertSessionHasNoErrors();

    expect($this->orden->repuestos()->pluck('estado')->unique()->all())->toBe(['prueba'])
        ->and($this->modulo->fresh()->stock)->toBe(4)
        ->and(rpCosto($this->orden))->toBe('0.00');
});

test('terminar después de guardar no descuenta otra vez', function () {
    rpGuardar(['repuestos' => [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1]]])->assertSessionHasNoErrors();

    rpComo($this->admin)->post(route('panel.ordenes.cerrar', $this->orden), ['resultado' => 'no_reparada', 'observacion' => 'No tiene arreglo', 'repuestos' => []])
        ->assertSessionHasNoErrors();

    expect($this->orden->fresh()->estado)->toBe('sin_reparacion')
        ->and($this->modulo->fresh()->stock)->toBe(4)
        ->and($this->orden->repuestos()->count())->toBe(1);
});

test('si a uno le falta stock no se guarda ninguno; sin elegir nada, avisa', function () {
    $otro = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A20', 'precio_venta' => 1000, 'stock' => 0, 'activo' => true]);

    rpGuardar(['repuestos' => [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1], ['articulo_inventario_id' => $otro->id, 'cantidad' => 1]]])
        ->assertSessionHasErrors('requisitos');
    rpGuardar([])->assertSessionHasErrors('repuestos');

    expect($this->orden->repuestos()->count())->toBe(0)->and($this->modulo->fresh()->stock)->toBe(5);
});

test('se guardan en toda orden abierta y en ninguna terminada', function () {
    $abiertas = ['recibido', 'pendiente_diagnostico', 'en_diagnostico', 'esperando_aprobacion', 'esperando_repuesto', 'pendiente_reparacion', 'en_reparacion', 'en_control_calidad'];

    foreach (array_keys(OrdenReparacion::ESTADOS) as $estado) {
        $this->orden->forceFill(['estado' => $estado])->save();
        $r = rpGuardar(['externos' => [['descripcion' => "En {$estado}", 'costo' => '10']]]);
        in_array($estado, $abiertas, true) ? $r->assertSessionHasNoErrors() : $r->assertSessionHasErrors('orden');
    }

    expect($this->orden->repuestos()->count())->toBe(count($abiertas));
});

test('no los guarda quien no trabaja órdenes ni otro técnico que no la tiene a cargo', function () {
    $datos = ['repuestos' => [['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1]]];
    $this->orden->forceFill(['tecnico_id' => e17Usuario('tecnico')->id])->save();

    rpGuardar($datos, e17Usuario('vendedor'))->assertForbidden();
    rpGuardar($datos, e17Usuario('tecnico'))->assertSessionHasErrors('orden');

    expect($this->modulo->fresh()->stock)->toBe(5);
});
