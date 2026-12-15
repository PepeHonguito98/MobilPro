<?php

/**
 * Caja del día: cancelar lo hecho por error. Quien abrió, inició o terminó el cierre lo cancela el mismo día, con
 * motivo; socio o Programador, siempre. Al cancelar un cierre que ajustó la caja, el ajuste se revierte.
 */

use App\Models\CajaMovimiento;
use App\Models\JornadaCaja;
use App\Models\JornadaCajaEvento;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Jornadas;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vendedora']);
    $this->otro = e17Usuario('vendedor', ['name' => 'Otro vendedor']);
    $this->socio = e17Usuario('socio', ['name' => 'Socia']);
    Tesoreria::ingreso(['importe' => '1000', 'medio' => 'efectivo', 'concepto' => 'Fondo'], $this->admin);
});

function ccComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function ccJornada(): JornadaCaja
{
    return Jornadas::de(Jornadas::hoy()) ?? throw new RuntimeException('Sin jornada');
}

test('quien abrió cancela su apertura (con motivo) y puede volver a abrir; otro vendedor no; el socio siempre', function () {
    ccComo($this->vendedor)->post(route('panel.caja_dia.apertura'), ['contado' => '1000'])->assertSessionHasNoErrors();
    $j = ccJornada();

    ccComo($this->otro)->post(route('panel.caja_dia.apertura.anular', $j), ['motivo' => 'Me equivoqué'])->assertForbidden();
    ccComo($this->vendedor)->post(route('panel.caja_dia.apertura.anular', $j), ['motivo' => 'x'])->assertSessionHasErrors('motivo');
    ccComo($this->vendedor)->post(route('panel.caja_dia.apertura.anular', $j), ['motivo' => 'Apreté sin querer'])->assertSessionHasNoErrors();

    $j->refresh();
    $evento = JornadaCajaEvento::where('accion', 'apertura_anulada')->sole();
    expect($j->apertura_at)->toBeNull()
        ->and($evento->motivo)->toBe('Apreté sin querer')
        ->and($evento->datos['apertura_anterior']['apertura_por'])->toBe($this->vendedor->id);

    ccComo($this->otro)->post(route('panel.caja_dia.apertura'), ['contado' => '1000'])->assertSessionHasNoErrors();
    ccComo($this->socio)->post(route('panel.caja_dia.apertura.anular', $j), ['motivo' => 'La abrió otra persona'])->assertSessionHasNoErrors();
    expect($j->fresh()->apertura_at)->toBeNull();

    // El técnico no abre ni cierra la caja.
    ccComo(e17Usuario('tecnico'))->post(route('panel.caja_dia.apertura.anular', $j), ['motivo' => 'Intento'])->assertForbidden();
});

test('quien inició el cierre lo cancela y la caja vuelve a operar; otro vendedor no', function () {
    ccComo($this->vendedor)->post(route('panel.caja_dia.cierre.iniciar'))->assertSessionHasNoErrors();
    $j = ccJornada();

    ccComo($this->otro)->post(route('panel.caja_dia.desbloquear', $j), ['motivo' => 'No era hora'])->assertForbidden();
    ccComo($this->vendedor)->get(route('panel.caja_dia.index'))->assertInertia(fn ($p) => $p->where('jornada.puede_cancelar_cierre', true));
    ccComo($this->vendedor)->post(route('panel.caja_dia.desbloquear', $j), ['motivo' => 'Apreté sin querer'])->assertSessionHasNoErrors();

    expect($j->fresh()->estado)->toBe('abierta')
        ->and(JornadaCajaEvento::where('accion', 'cierre_cancelado')->sole()->user_id)->toBe($this->vendedor->id)
        ->and(Tesoreria::ingreso(['importe' => '50', 'medio' => 'efectivo', 'concepto' => 'Venta'], $this->otro)->exists)->toBeTrue();
});

test('cancelar un cierre terminado revierte su ajuste, deja el saldo como antes y se puede cerrar de nuevo', function () {
    ccComo($this->vendedor)->post(route('panel.caja_dia.cierre.iniciar'))->assertSessionHasNoErrors();
    ccComo($this->vendedor)->post(route('panel.caja_dia.cierre'), ['efectivo_contado' => '900', 'observaciones' => 'Conté mal el cambio', 'ajustar' => true])
        ->assertSessionHasNoErrors();
    $j = ccJornada();
    $ajuste = CajaMovimiento::findOrFail($j->ajuste_movimiento_id);
    expect(Jornadas::saldo('efectivo'))->toBe('900.00');

    ccComo($this->otro)->post(route('panel.caja_dia.reabrir', $j), ['motivo' => 'No me corresponde'])->assertForbidden();
    ccComo($this->vendedor)->get(route('panel.caja_dia.index'))->assertInertia(fn ($p) => $p->where('jornada.puede_reabrir', true)->where('jornada.con_ajuste', true));
    ccComo($this->vendedor)->post(route('panel.caja_dia.reabrir', $j), ['motivo' => 'Conté mal, vuelvo a contar'])->assertSessionHasNoErrors();

    $evento = JornadaCajaEvento::where('accion', 'cierre_cancelado')->sole();
    expect($j->fresh()->estado)->toBe('abierta')
        ->and($ajuste->reversion()->exists())->toBeTrue()
        ->and($evento->datos['ajuste_revertido_id'])->toBe($ajuste->reversion->id)
        ->and($evento->datos['cierre_anterior']['cerrada_por'])->toBe($this->vendedor->id)
        ->and(Jornadas::saldo('efectivo'))->toBe('1000.00');

    ccComo($this->vendedor)->post(route('panel.caja_dia.cierre.iniciar'))->assertSessionHasNoErrors();
    ccComo($this->vendedor)->post(route('panel.caja_dia.cierre'), ['efectivo_contado' => '1000'])->assertSessionHasNoErrors();
    expect(ccJornada()->estado)->toBe('cerrada');

    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
});

test('un vendedor no cancela el cierre de un día anterior; el socio sí', function () {
    $ayer = now(CuentaCorriente::ZONA)->subDay()->format('Y-m-d');
    $j = JornadaCaja::query()->create(['fecha' => $ayer, 'estado' => 'cerrada', 'cerrada_por' => $this->vendedor->id, 'cerrada_at' => now()->subDay()]);

    ccComo($this->vendedor)->post(route('panel.caja_dia.reabrir', $j), ['motivo' => 'Me equivoqué ayer'])->assertForbidden();
    ccComo($this->socio)->post(route('panel.caja_dia.reabrir', $j), ['motivo' => 'Corregir el cierre de ayer'])->assertSessionHasNoErrors();
    expect($j->fresh()->estado)->toBe('abierta')
        ->and(JornadaCajaEvento::where('accion', 'reapertura')->sole()->user_id)->toBe($this->socio->id);
});
