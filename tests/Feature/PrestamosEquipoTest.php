<?php

/**
 * O3: préstamo de un equipo de «Equipos en venta» al cliente de una orden. Sin depósito; sale del stock y vuelve al
 * devolverlo. La orden no se entrega con un préstamo abierto.
 */

use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\PrestamoEquipo;
use App\Models\User;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->asistente = e17Usuario('asistente');
    $this->tecnico = e17Usuario('tecnico');
    $marca = Marca::obtenerOCrear('MOTOROLA');
    $d = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Moto G24', 'clave' => Dispositivo::claveDe('MOTOROLA', 'Moto G24')]);
    $this->equipo = EquipoVenta::create(['dispositivo_id' => $d->id, 'condicion' => 'usado', 'precio_venta' => 150000, 'stock' => 1]);
    $this->orden = e17Orden($this->admin);
});

function peComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function pePrestar(User $u, array $datos = []): mixed
{
    return peComo($u)->post(route('panel.ordenes.prestamos.store', test()->orden), $datos + ['equipo_venta_id' => test()->equipo->id, 'nota' => 'Con cargador']);
}

test('prestar saca el equipo del stock, se ve en la ficha y en Equipos; devolverlo lo repone', function () {
    pePrestar($this->asistente)->assertSessionHasNoErrors();
    $p = PrestamoEquipo::sole();
    expect($this->equipo->fresh()->stock)->toBe(0)
        ->and(InventarioMovimiento::query()->where('tipo', 'prestamo_equipo')->sole()->cantidad)->toBe(-1);

    peComo($this->admin)->get(route('panel.ordenes.show', $this->orden))->assertInertia(fn ($pg) => $pg
        ->where('orden.prestamos.lista.0.estado', 'prestado')
        ->where('orden.prestamos.lista.0.nota', 'Con cargador'));
    peComo($this->admin)->get(route('panel.equipos.index'))->assertInertia(fn ($pg) => $pg
        ->where('equipos.data.0.prestado.orden', $this->orden->numero));

    // Uno abierto por orden.
    pePrestar($this->asistente)->assertSessionHasErrors('equipo_venta_id');

    peComo($this->asistente)->post(route('panel.ordenes.prestamos.devolver', [$this->orden, $p]), ['nota_devolucion' => 'Sin rayones'])->assertSessionHasNoErrors();
    expect($this->equipo->fresh()->stock)->toBe(1)->and($p->fresh()->estado)->toBe('devuelto');
    peComo($this->asistente)->post(route('panel.ordenes.prestamos.devolver', [$this->orden, $p]), [])->assertSessionHasErrors('nota_devolucion');
    expect($this->equipo->fresh()->stock)->toBe(1);
});

test('sin stock no se presta', function () {
    $this->equipo->forceFill(['stock' => 0])->save();
    pePrestar($this->asistente)->assertSessionHasErrors('equipo_venta_id');
    expect(PrestamoEquipo::count())->toBe(0);
});

test('la orden no se entrega con el equipo prestado sin devolver', function () {
    pePrestar($this->admin)->assertSessionHasNoErrors();
    $this->orden->forceFill(['estado' => 'listo_para_retirar'])->save();

    peComo($this->admin)->post(route('panel.ordenes.entrega', $this->orden), ['retirado_por' => 'Laura', 'conformidad' => true])
        ->assertSessionHasErrors('retirado_por');
    expect($this->orden->fresh()->estado)->toBe('listo_para_retirar');

    peComo($this->admin)->post(route('panel.ordenes.prestamos.devolver', [$this->orden, PrestamoEquipo::sole()]), [])->assertSessionHasNoErrors();
    peComo($this->admin)->post(route('panel.ordenes.entrega', $this->orden), ['retirado_por' => 'Laura', 'conformidad' => true])->assertSessionHasNoErrors();
    expect($this->orden->fresh()->estado)->toBe('entregado');
});

test('el técnico (sin entregar) no presta', function () {
    pePrestar($this->tecnico)->assertForbidden();
});
