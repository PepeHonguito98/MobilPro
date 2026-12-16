<?php

/**
 * Caja, etapa B: apertura y cierre único por jornada con bloqueo y desbloqueo, retiros del personal y su
 * rendición, permisos y consistencia de caja y contabilidad.
 */

use App\Models\Asiento;
use App\Models\CajaMovimiento;
use App\Models\GastoCategoria;
use App\Models\JornadaCaja;
use App\Models\JornadaCajaEvento;
use App\Models\JornadaCajaMedio;
use App\Models\RetiroCaja;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Jornadas;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vendedora']);
    $this->otro = e17Usuario('vendedor', ['name' => 'Otro vendedor']);
    $this->socio = e17Usuario('socio', ['name' => 'Socia']);
});

function cddComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function cddIngreso(User $u, string $importe = '1000', string $medio = 'efectivo'): CajaMovimiento
{
    return Tesoreria::ingreso(['importe' => $importe, 'medio' => $medio, 'concepto' => 'Ingreso de prueba'], $u);
}

function cddConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

function cddJornada(): JornadaCaja
{
    return Jornadas::de(Jornadas::hoy()) ?? throw new RuntimeException('Sin jornada');
}

// ---------------------------------------------------------------- apertura

test('la apertura cuenta el efectivo, pide motivo si no coincide y se hace una sola vez', function () {
    cddIngreso($this->admin, '5000');

    cddComo($this->vendedor)->post(route('panel.caja_dia.apertura'), ['contado' => '4800'])->assertSessionHasErrors('observaciones');
    expect(Jornadas::de(Jornadas::hoy())?->apertura_at)->toBeNull();

    cddComo($this->vendedor)->post(route('panel.caja_dia.apertura'), ['contado' => '4800', 'observaciones' => 'Faltan 200 del cambio'])->assertSessionHasNoErrors();
    $j = cddJornada();
    expect(Dinero::normalizar($j->getRawOriginal('apertura_esperado')))->toBe('5000.00')
        ->and(Dinero::normalizar($j->getRawOriginal('apertura_diferencia')))->toBe('-200.00')
        ->and($j->apertura_por)->toBe($this->vendedor->id)
        ->and(JornadaCajaEvento::where('accion', 'apertura')->sole()->motivo)->toBe('Faltan 200 del cambio');

    cddComo($this->otro)->post(route('panel.caja_dia.apertura'), ['contado' => '5000'])->assertSessionHasErrors('contado');
    // Sin apertura igual se opera (no bloquea).
    expect(cddIngreso($this->otro)->exists)->toBeTrue();
});

// ---------------------------------------------------------------- bloqueo durante el cierre

test('iniciar el cierre bloquea el dinero para los demás; quien lo inició opera y un socio lo desbloquea', function () {
    cddComo($this->vendedor)->post(route('panel.caja_dia.cierre.iniciar'))->assertSessionHasNoErrors();
    expect(cddJornada()->estado)->toBe('cerrando');

    // Los demás, aunque sean Programador, no registran dinero (cualquier módulo pasa por la caja).
    foreach ([$this->otro, $this->socio, $this->admin] as $u) {
        expect(fn () => cddIngreso($u))->toThrow(ValidationException::class);
    }
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    cddComo($this->otro)->post(route('panel.ordenes.pagos', $o), ['importe' => '1000', 'medio' => 'efectivo'])->assertSessionHasErrors('importe');
    expect(CajaMovimiento::where('tipo', 'cobro_orden')->count())->toBe(0);
    // Quien lo inició sí.
    expect(cddIngreso($this->vendedor)->exists)->toBeTrue();
    // Un segundo inicio informa quién lo tiene.
    cddComo($this->otro)->post(route('panel.caja_dia.cierre.iniciar'))->assertSessionHasErrors('cierre');

    // Solo socio o Programador desbloquean, con motivo.
    cddComo($this->otro)->post(route('panel.caja_dia.desbloquear', cddJornada()), ['motivo' => 'Se fue sin cerrar'])->assertForbidden();
    cddComo($this->socio)->post(route('panel.caja_dia.desbloquear', cddJornada()), ['motivo' => 'x'])->assertSessionHasErrors('motivo');
    cddComo($this->socio)->post(route('panel.caja_dia.desbloquear', cddJornada()), ['motivo' => 'Se fue sin cerrar'])->assertSessionHasNoErrors();

    $j = cddJornada();
    expect($j->estado)->toBe('abierta')->and($j->desbloqueado_por)->toBe($this->socio->id)
        ->and(cddIngreso($this->otro)->exists)->toBeTrue();
    $eventos = JornadaCajaEvento::orderBy('id')->get();
    expect($eventos->pluck('accion')->all())->toBe(['inicio_cierre', 'desbloqueo'])
        ->and($eventos[0]->user_id)->toBe($this->vendedor->id)
        ->and($eventos[1]->user_id)->toBe($this->socio->id)
        ->and($eventos[1]->datos['cierre_iniciado_por'])->toBe($this->vendedor->id);
});

// ---------------------------------------------------------------- cierre

test('el cierre exige el efectivo, lo termina quien lo inició, ajusta si se pide y deja los otros medios en borrador', function () {
    cddIngreso($this->admin, '10000');
    cddIngreso($this->admin, '3000', 'transferencia');
    cddIngreso($this->admin, '2000', 'tarjeta');

    cddComo($this->vendedor)->post(route('panel.caja_dia.cierre'), ['efectivo_contado' => '10000'])->assertSessionHasErrors('efectivo_contado');
    cddComo($this->vendedor)->post(route('panel.caja_dia.cierre.iniciar'))->assertSessionHasNoErrors();
    cddComo($this->otro)->post(route('panel.caja_dia.cierre'), ['efectivo_contado' => '10000'])->assertSessionHasErrors('efectivo_contado');
    cddComo($this->vendedor)->post(route('panel.caja_dia.cierre'), [])->assertSessionHasErrors('efectivo_contado');
    cddComo($this->vendedor)->post(route('panel.caja_dia.cierre'), ['efectivo_contado' => '9500'])->assertSessionHasErrors('observaciones');

    cddComo($this->vendedor)->post(route('panel.caja_dia.cierre'), ['efectivo_contado' => '9500', 'observaciones' => 'Faltante sin explicar', 'ajustar' => true,
        'medios' => ['transferencia' => '3000']])->assertSessionHasNoErrors();

    $j = cddJornada();
    expect($j->estado)->toBe('cerrada')->and($j->cerrada_por)->toBe($this->vendedor->id)
        ->and(Dinero::normalizar($j->getRawOriginal('efectivo_esperado')))->toBe('10000.00')
        ->and(Dinero::normalizar($j->getRawOriginal('efectivo_diferencia')))->toBe('-500.00')
        ->and(CajaMovimiento::find($j->ajuste_movimiento_id)?->tipo)->toBe('ajuste')
        ->and(Jornadas::saldo('efectivo'))->toBe('9500.00');
    $medios = JornadaCajaMedio::get()->keyBy('medio');
    // Lo que una vendedora informe de otros medios no se toma: no accede a esos saldos. Los concilia un socio.
    expect($medios['transferencia']->estado)->toBe('borrador')
        ->and($medios['tarjeta']->estado)->toBe('borrador')
        ->and($medios['tarjeta']->contado)->toBeNull();

    // Un socio concilia el borrador después; con diferencia pide motivo.
    cddComo($this->socio)->post(route('panel.caja_dia.medios.conciliar', $medios['tarjeta']), ['contado' => '1900'])->assertSessionHasErrors('observaciones');
    cddComo($this->vendedor)->post(route('panel.caja_dia.medios.conciliar', $medios['tarjeta']), ['contado' => '2000'])->assertForbidden();
    cddComo($this->socio)->post(route('panel.caja_dia.medios.conciliar', $medios['tarjeta']), ['contado' => '2000'])->assertSessionHasNoErrors();
    expect($medios['tarjeta']->fresh()->estado)->toBe('conciliado');
    cddConsistente();
});

test('un día cerrado no admite dinero de nadie; un socio lo reabre y el historial conserva el cierre anterior', function () {
    cddIngreso($this->admin, '1000');
    cddComo($this->vendedor)->post(route('panel.caja_dia.cierre.iniciar'));
    cddComo($this->vendedor)->post(route('panel.caja_dia.cierre'), ['efectivo_contado' => '1000'])->assertSessionHasNoErrors();

    foreach ([$this->vendedor, $this->socio, $this->admin] as $u) {
        expect(fn () => cddIngreso($u))->toThrow(ValidationException::class);
    }
    // Tampoco se revierte (la reversión entra con fecha de hoy) ni se inicia otro cierre: hay uno solo por día.
    $m = CajaMovimiento::where('tipo', 'ingreso')->sole();
    expect(fn () => Tesoreria::anularManual($m, 'Cargado por error', $this->admin))->toThrow(ValidationException::class);
    cddComo($this->vendedor)->post(route('panel.caja_dia.cierre.iniciar'))->assertSessionHasErrors('cierre');
    // Un día distinto sí opera.
    expect(Tesoreria::ingreso(['importe' => '500', 'medio' => 'efectivo', 'concepto' => 'De ayer', 'fecha' => now(CuentaCorriente::ZONA)->subDay()->format('Y-m-d H:i:s')], $this->vendedor)->exists)->toBeTrue();

    // Solo quien cerró (el mismo día) o un socio reabren: otro vendedor no.
    cddComo($this->otro)->post(route('panel.caja_dia.reabrir', cddJornada()), ['motivo' => 'Llegó una venta'])->assertForbidden();
    cddComo($this->socio)->post(route('panel.caja_dia.reabrir', cddJornada()), ['motivo' => 'Llegó una venta'])->assertSessionHasNoErrors();

    expect(cddJornada()->estado)->toBe('abierta')->and(cddIngreso($this->vendedor)->exists)->toBeTrue();
    $reapertura = JornadaCajaEvento::where('accion', 'reapertura')->sole();
    expect($reapertura->user_id)->toBe($this->socio->id)
        ->and($reapertura->datos['cierre_anterior']['cerrada_por'])->toBe($this->vendedor->id)
        ->and(JornadaCaja::count())->toBe(1);
    expect(fn () => JornadaCajaEvento::first()->update(['motivo' => 'otro']))->toThrow(LogicException::class);
});

// ---------------------------------------------------------------- retiros

test('un vendedor retira efectivo con motivo y comprobante opcional; queda en fondos a rendir', function () {
    Storage::fake('local');
    cddIngreso($this->admin, '20000');

    cddComo($this->vendedor)->post(route('panel.caja_dia.retiros.store'), ['importe' => '3000', 'motivo' => ''])->assertSessionHasErrors('motivo');
    cddComo($this->vendedor)->post(route('panel.caja_dia.retiros.store'), [
        'importe' => '3000', 'motivo' => 'Compra de cinta y pegamento', 'comprobante' => UploadedFile::fake()->create('ticket.pdf', 20, 'application/pdf'),
    ])->assertSessionHasNoErrors();

    $r = RetiroCaja::sole();
    expect($r->user_id)->toBe($this->vendedor->id)->and($r->estado())->toBe('pendiente')->and($r->comprobante)->not->toBeNull()
        ->and($r->movimiento->tipo)->toBe('retiro_personal')->and($r->movimiento->medio)->toBe('efectivo')
        ->and(Jornadas::saldo('efectivo'))->toBe('17000.00');
    Storage::disk('local')->assertExists($r->comprobante);
    cddComo($this->vendedor)->get(route('panel.caja_dia.retiros.comprobante', $r))->assertOk();

    Contabilidad::sincronizar();
    $fondos = Contabilidad::cuenta('fondos_a_rendir');
    expect(collect(Contabilidad::sumasYSaldos('2000-01-01', '2100-01-01'))->firstWhere('id', $fondos)['saldo'])->toBe('3000.00');
    cddConsistente();
});

test('un socio rinde el retiro con devolución y gasto; la suma tiene que coincidir y la contabilidad cancela los fondos', function () {
    cddIngreso($this->admin, '20000');
    cddComo($this->vendedor)->post(route('panel.caja_dia.retiros.store'), ['importe' => '3000', 'motivo' => 'Insumos'])->assertSessionHasNoErrors();
    $r = RetiroCaja::sole();
    $insumos = GastoCategoria::where('nombre', 'like', 'Insumos%')->firstOrFail();
    $ruta = route('panel.caja_dia.retiros.rendir', $r);

    cddComo($this->vendedor)->post($ruta, ['lineas' => [['tipo' => 'devolucion', 'importe' => '3000']]])->assertForbidden();
    cddComo($this->socio)->post($ruta, ['lineas' => [['tipo' => 'devolucion', 'importe' => '1000']]])->assertSessionHasErrors('lineas');
    cddComo($this->socio)->post($ruta, ['lineas' => [['tipo' => 'gasto', 'importe' => '3000']]])->assertSessionHasErrors('lineas.0.categoria_id');

    cddComo($this->socio)->post($ruta, ['lineas' => [['tipo' => 'devolucion', 'importe' => '500'], ['tipo' => 'gasto', 'importe' => '2500', 'categoria_id' => $insumos->id]]])
        ->assertSessionHasNoErrors();

    expect($r->fresh()->estado())->toBe('rendido')->and($r->fresh()->rendido_por)->toBe($this->socio->id)
        ->and(Dinero::normalizar(CajaMovimiento::where('tipo', 'rendicion_fondos')->sole()->getRawOriginal('importe')))->toBe('500.00')
        ->and(Jornadas::saldo('efectivo'))->toBe('17500.00');
    cddComo($this->socio)->post($ruta, ['lineas' => [['tipo' => 'devolucion', 'importe' => '3000']]])->assertSessionHasErrors('lineas');

    Contabilidad::sincronizar();
    $saldos = collect(Contabilidad::sumasYSaldos('2000-01-01', '2100-01-01'))->keyBy('id');
    expect($saldos[Contabilidad::cuenta('fondos_a_rendir')]['saldo'] ?? '0.00')->toBe('0.00')
        ->and($saldos[$insumos->cuenta_id]['saldo'])->toBe('2500.00');
    cddConsistente();
});

test('un retiro sin rendir se anula con la reversión de su salida; uno rendido no', function () {
    cddIngreso($this->admin, '20000');
    cddComo($this->vendedor)->post(route('panel.caja_dia.retiros.store'), ['importe' => '3000', 'motivo' => 'Cambio'])->assertSessionHasNoErrors();
    $r = RetiroCaja::sole();

    cddComo($this->vendedor)->post(route('panel.caja_dia.retiros.anular', $r), ['motivo' => 'No se usó'])->assertForbidden();
    cddComo($this->socio)->post(route('panel.caja_dia.retiros.anular', $r), ['motivo' => 'No se usó'])->assertSessionHasNoErrors();
    expect($r->fresh()->estado())->toBe('anulado')->and($r->movimiento->fresh()->estado())->toBe('revertido')
        ->and(Jornadas::saldo('efectivo'))->toBe('20000.00');
    cddComo($this->socio)->post(route('panel.caja_dia.retiros.anular', $r), ['motivo' => 'No se usó'])->assertSessionHasErrors('motivo');
    cddConsistente();
});

// ---------------------------------------------------------------- permisos y pantalla

test('técnico y asistente no ven la caja del día ni retiran; vendedor y socio sí', function (string $rol, bool $puede) {
    cddIngreso($this->admin, '100');
    $u = e17Usuario($rol);
    $r = cddComo($u)->get(route('panel.caja_dia.index'));
    $puede ? $r->assertOk() : $r->assertForbidden();
    $p = cddComo($u)->post(route('panel.caja_dia.retiros.store'), ['importe' => '100', 'motivo' => 'Prueba']);
    $puede ? $p->assertSessionHasNoErrors() : $p->assertForbidden();
    $c = cddComo($u)->post(route('panel.caja_dia.cierre.iniciar'));
    $puede ? $c->assertSessionHasNoErrors() : $c->assertForbidden();
})->with([['tecnico', false], ['asistente', false], ['vendedor', true], ['socio', true]]);

test('la pantalla muestra el estado del día, quién inició el cierre y el saldo esperado', function () {
    cddIngreso($this->admin, '4000');
    cddComo($this->vendedor)->post(route('panel.caja_dia.cierre.iniciar'));

    cddComo($this->otro)->get(route('panel.caja_dia.index'))->assertInertia(fn ($p) => $p->component('Finanzas/CajaDelDia')
        ->where('jornada.estado', 'cerrando')->where('jornada.cierre_iniciado.por', 'Vendedora')->where('jornada.cierre_iniciado.soy_yo', false)
        ->where('efectivo_esperado', '4000.00')->where('pendientes', []));
});

test('un retiro hecho desde la caja del día se asienta en el momento', function () {
    cddIngreso($this->admin, '5000');
    Contabilidad::sincronizar();
    $antes = Asiento::query()->count();

    cddComo($this->vendedor)->post(route('panel.caja_dia.retiros.store'), ['importe' => '1000', 'motivo' => 'Compra de insumos'])->assertSessionHasNoErrors();

    expect(Asiento::query()->count())->toBe($antes + 1);
});
