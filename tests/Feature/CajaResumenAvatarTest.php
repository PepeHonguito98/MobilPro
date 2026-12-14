<?php

/**
 * Caja, etapa A: resumen del período (ingresos reales, costos de repuestos, mercadería y gastos, cobros
 * de órdenes eliminadas aparte) y, en MODO AVATAR, todos los registros con eliminar (reversión por su
 * módulo, con auditoría) y recuperar.
 */

use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\ClienteMovimiento;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\User;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->insumos = GastoCategoria::where('activo', true)->where('nombre', 'like', 'Insumos%')->firstOrFail();
    $this->alquiler = GastoCategoria::where('nombre', 'like', 'Alquiler%')->firstOrFail();
});

function craAvatar(User $u, bool $si = true): void
{
    $u->forceFill(['preferencias' => array_merge((array) $u->preferencias, ['avatar' => $si])])->save();
}

function craComo(?User $u = null): mixed
{
    auth()->forgetGuards();

    return test()->actingAs(($u ?? test()->admin)->fresh());
}

/** @return array<string, string> */
function craPeriodo(): array
{
    $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');

    return ['desde' => $hoy, 'hasta' => $hoy];
}

/** @return array<string, array<string, mixed>> grupos del resumen por clave */
function craResumen(array $filtros = []): array
{
    $grupos = [];
    craComo()->get(route('panel.finanzas.caja', craPeriodo() + $filtros))->assertOk()
        ->assertInertia(function (Assert $p) use (&$grupos) {
            $p->component('Finanzas/Caja');
            $grupos = collect($p->toArray()['props']['resumen']['grupos'])->keyBy('clave')->all();
            $grupos['_total'] = $p->toArray()['props']['resumen'];
        });

    return $grupos;
}

function craGasto(GastoCategoria $categoria, string $importe): Gasto
{
    return Tesoreria::gasto(['categoria_id' => $categoria->id, 'descripcion' => 'Módulo de prueba', 'importe' => $importe, 'medio' => 'efectivo'], null, test()->admin);
}

function craConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

function craEliminar(CajaMovimiento $m, array $datos = [])
{
    return craComo()->post(route('panel.avatar.caja.eliminar', $m->id), $datos + ['motivo' => 'Carga equivocada', 'confirmacion' => 'ELIMINAR']);
}

function craRecuperar(CajaMovimiento $m)
{
    return craComo()->post(route('panel.avatar.caja.recuperar', $m->id), ['motivo' => 'Se eliminó por error']);
}

// ---------------------------------------------------------------- resumen de la vista normal

test('el resumen separa ingresos reales, costos con su detalle y cobros de órdenes eliminadas, y cuadra con el resultado', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '50000');
    craComo()->post(route('panel.ordenes.pagos', $o), ['importe' => '40000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $eliminada = e17Orden($this->admin);
    e17CotizarYAprobar($eliminada, $this->admin, '15000');
    craComo()->post(route('panel.ordenes.pagos', $eliminada), ['importe' => '15000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    DB::table('ordenes_reparacion')->where('id', $eliminada->id)->update(['avatar_eliminada_at' => now(), 'avatar_eliminada_por' => $this->admin->id]);

    craGasto($this->insumos, '8500');
    $anulado = craGasto($this->alquiler, '90000');
    Tesoreria::anularGasto($anulado, 'Cargado por error', $this->admin);
    $proveedor = Proveedor::create(['nombre' => 'Repuestos SA']);
    Tesoreria::movimientoProveedor($proveedor, ['tipo' => 'pago', 'importe' => '3000', 'medio' => 'efectivo'], $this->admin);
    Tesoreria::ingreso(['importe' => '1000', 'medio' => 'efectivo', 'concepto' => 'Venta de chatarra'], $this->admin);

    $r = craResumen();

    expect($r['ingresos_reales']['neto'])->toBe('40000.00')
        ->and($r['cobros_eliminadas']['neto'])->toBe('15000.00')
        ->and($r['costos']['neto'])->toBe('-11500.00')
        ->and($r['otros_ingresos']['neto'])->toBe('1000.00')
        ->and(collect($r['costos']['detalle'])->pluck('neto', 'texto')->all())
        ->toBe([$this->insumos->nombre => '-8500.00', 'Pagos a proveedores' => '-3000.00'])
        // Las entradas y salidas incluyen el gasto anulado y su reversión; el resultado es el mismo.
        ->and($r['_total']['resultado'])->toBe('44500.00')
        ->and($r['_total']['entradas'])->toBe('146000.00')
        ->and($r['_total']['salidas'])->toBe('101500.00');
});

test('la vista normal lista solo lo vigente y, a pedido, también lo anulado; no envía acciones de MODO AVATAR', function () {
    $vigente = Tesoreria::ingreso(['importe' => '1000', 'medio' => 'efectivo', 'concepto' => 'Vigente'], $this->admin);
    $anulado = Tesoreria::ingreso(['importe' => '2000', 'medio' => 'efectivo', 'concepto' => 'Anulado'], $this->admin);
    Tesoreria::anularManual($anulado, 'Cargado dos veces', $this->admin);

    craComo()->get(route('panel.finanzas.caja', craPeriodo()))->assertInertia(fn (Assert $p) => $p
        ->has('movimientos.data', 1)->where('movimientos.data.0.id', $vigente->id)->where('movimientos.data.0.avatar', null));
    craComo()->get(route('panel.finanzas.caja', craPeriodo() + ['anulados' => 1]))->assertInertia(fn (Assert $p) => $p->has('movimientos.data', 3));

    craAvatar($this->admin);
    craComo()->get(route('panel.finanzas.caja', craPeriodo()))->assertInertia(fn (Assert $p) => $p
        ->has('movimientos.data', 3)->where('movimientos.data.0.avatar.bloqueo_eliminar', 'No está vigente.'));
});

// ---------------------------------------------------------------- MODO AVATAR: eliminar y recuperar

test('eliminar un ingreso exige motivo y confirmación, deja la reversión y la auditoría; recuperarlo lo registra de nuevo una sola vez', function () {
    craAvatar($this->admin);
    $m = Tesoreria::ingreso(['importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Ingreso extra'], $this->admin);

    craEliminar($m, ['confirmacion' => 'si'])->assertSessionHasErrors('confirmacion');
    craEliminar($m, ['motivo' => 'x'])->assertSessionHasErrors('motivo');
    expect($m->reversion()->exists())->toBeFalse();

    craEliminar($m)->assertSessionHasNoErrors();
    expect($m->fresh()->estado())->toBe('revertido')
        ->and(CajaMovimiento::query()->whereKey($m->id)->exists())->toBeTrue();
    $x = AvatarIntervencion::where('operacion', 'caja_eliminar')->sole();
    expect($x->modulo)->toBe('caja')->and($x->modulo_id)->toBe($m->id)->and($x->motivo)->toBe('Carga equivocada')->and($x->usuario)->toBe('Programador');
    craEliminar($m)->assertSessionHasErrors('movimiento');

    craRecuperar($m)->assertSessionHasNoErrors();
    $nuevo = CajaMovimiento::where('tipo', 'ingreso')->where('id', '!=', $m->id)->sole();
    expect(Dinero::normalizar($nuevo->getRawOriginal('importe')))->toBe('5000.00')
        ->and($nuevo->fecha->format('Y-m-d H:i'))->toBe($m->fecha->format('Y-m-d H:i'))
        ->and(AvatarIntervencion::where('operacion', 'caja_recuperar')->count())->toBe(1);
    craRecuperar($m)->assertSessionHasErrors('movimiento');
    craConsistente();
});

test('eliminar una transferencia revierte sus dos filas y recuperarla las registra de nuevo', function () {
    craAvatar($this->admin);
    Tesoreria::transferencia(['importe' => '7000', 'medio' => 'efectivo', 'medio_destino' => 'transferencia'], $this->admin);
    $fila = CajaMovimiento::where('tipo', 'transferencia')->orderBy('id')->firstOrFail();

    craEliminar($fila)->assertSessionHasNoErrors();
    expect(CajaMovimiento::where('tipo', 'reversion')->count())->toBe(2);

    craRecuperar($fila)->assertSessionHasNoErrors();
    $nuevas = CajaMovimiento::where('tipo', 'transferencia')->whereDoesntHave('reversion')->get();
    expect($nuevas)->toHaveCount(2)->and($nuevas->pluck('operacion')->unique())->toHaveCount(1);
    craConsistente();
});

test('un gasto se elimina y recupera por el módulo de gastos', function () {
    craAvatar($this->admin);
    $g = craGasto($this->insumos, '8500');

    craEliminar($g->movimiento)->assertSessionHasNoErrors();
    expect($g->fresh()->anulado_at)->not->toBeNull()
        ->and(AvatarIntervencion::where('operacion', 'gasto_anular')->count())->toBe(1)
        ->and(AvatarIntervencion::where('operacion', 'caja_eliminar')->count())->toBe(1);

    craRecuperar($g->movimiento)->assertSessionHasNoErrors();
    expect(Gasto::whereNull('anulado_at')->count())->toBe(1)
        ->and(Gasto::whereNull('anulado_at')->sole()->id)->not->toBe($g->id);
    craRecuperar($g->movimiento)->assertSessionHasErrors('movimiento');
    craConsistente();
});

test('un pago a proveedor se elimina revirtiendo el movimiento del proveedor y se recupera como un pago nuevo', function () {
    craAvatar($this->admin);
    $p = Proveedor::create(['nombre' => 'Repuestos SA']);
    $pago = Tesoreria::movimientoProveedor($p, ['tipo' => 'compra', 'importe' => '10000'], $this->admin);
    $pago = Tesoreria::movimientoProveedor($p, ['tipo' => 'pago', 'importe' => '4000', 'medio' => 'efectivo'], $this->admin);
    $caja = CajaMovimiento::where('tipo', 'pago_proveedor')->sole();

    craEliminar($caja)->assertSessionHasNoErrors();
    expect(ProveedorMovimiento::where('revierte_id', $pago->id)->exists())->toBeTrue()
        ->and(Tesoreria::saldoProveedor($p->id)['deuda'])->toBe('10000.00');

    craRecuperar($caja)->assertSessionHasNoErrors();
    expect(Tesoreria::saldoProveedor($p->id)['deuda'])->toBe('6000.00')
        ->and(CajaMovimiento::where('tipo', 'pago_proveedor')->whereDoesntHave('reversion')->count())->toBe(1);
    craConsistente();
});

test('un cobro de orden se elimina revirtiendo la cuenta corriente y se recupera como un cobro nuevo', function () {
    craAvatar($this->admin);
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    craComo()->post(route('panel.ordenes.pagos', $o), ['importe' => '10000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $caja = CajaMovimiento::where('tipo', 'cobro_orden')->sole();

    craEliminar($caja)->assertSessionHasNoErrors();
    expect(CuentaCorriente::totalesDeOrigen($o)['pagado'])->toBe('0.00')
        ->and(ClienteMovimiento::where('movimiento_revertido_id', $caja->cliente_movimiento_id)->exists())->toBeTrue();

    craRecuperar($caja)->assertSessionHasNoErrors();
    expect(CuentaCorriente::totalesDeOrigen($o)['pagado'])->toBe('10000.00')
        ->and(CajaMovimiento::where('tipo', 'cobro_orden')->whereDoesntHave('reversion')->count())->toBe(1);
    craConsistente();
});

test('no se eliminan reversiones, saldos iniciales ni cobros sin cuenta corriente', function () {
    craAvatar($this->admin);
    $m = Tesoreria::ingreso(['importe' => '1000', 'medio' => 'efectivo', 'concepto' => 'Ingreso'], $this->admin);
    $reversion = Caja::revertir($m, 'Prueba de reversión', $this->admin);
    $apertura = Caja::registrar(['tipo' => 'apertura', 'importe' => '500', 'medio' => 'efectivo', 'concepto' => 'Saldo inicial'], $this->admin);
    $cobro = Caja::registrar(['tipo' => 'cobro_venta', 'importe' => '800', 'medio' => 'efectivo', 'concepto' => 'Venta sin cliente'], $this->admin);

    foreach ([$reversion, $apertura, $cobro] as $x) {
        craEliminar($x)->assertSessionHasErrors('movimiento');
        expect($x->reversion()->exists())->toBeFalse();
    }
    expect(AvatarIntervencion::count())->toBe(0);
});

test('sin el MODO AVATAR encendido, o con otro rol, no se elimina ni se recupera', function (?string $rol) {
    $m = Tesoreria::ingreso(['importe' => '1000', 'medio' => 'efectivo', 'concepto' => 'Ingreso'], $this->admin);
    $u = $rol === null ? $this->admin : e17Usuario($rol);
    craAvatar($u, $rol !== null);

    craComo($u)->post(route('panel.avatar.caja.eliminar', $m->id), ['motivo' => 'Carga equivocada', 'confirmacion' => 'ELIMINAR'])->assertForbidden();
    craComo($u)->post(route('panel.avatar.caja.recuperar', $m->id), ['motivo' => 'Carga equivocada'])->assertForbidden();
    expect($m->reversion()->exists())->toBeFalse();
})->with([null, 'socio', 'vendedor', 'tecnico', 'asistente']);

test('el cobro de una orden en la papelera se elimina desde la caja; con el cliente dado de baja se avisa antes y no cambia nada', function () {
    craAvatar($this->admin);
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '15000');
    craComo()->post(route('panel.ordenes.pagos', $o), ['importe' => '15000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    craComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'entregado', 'motivo' => 'Se retiró', 'retirado_por' => 'Laura', 'confirma_cargo' => true])->assertSessionHasNoErrors();
    DB::table('ordenes_reparacion')->where('id', $o->id)->update(['avatar_eliminada_at' => now(), 'avatar_eliminada_por' => $this->admin->id]);
    $caja = CajaMovimiento::where('tipo', 'cobro_orden')->sole();

    DB::table('clientes')->where('id', $o->cliente_id)->update(['deleted_at' => now()]);
    craComo()->get(route('panel.finanzas.caja', craPeriodo()))->assertInertia(fn (Assert $p) => $p
        ->where('movimientos.data.0.avatar.bloqueo_eliminar', fn ($m) => str_contains((string) $m, 'dado de baja')));
    craEliminar($caja)->assertSessionHasErrors('movimiento');
    expect($caja->fresh()->estado())->toBe('vigente')->and(AvatarIntervencion::where('modulo', 'caja')->count())->toBe(0);

    DB::table('clientes')->where('id', $o->cliente_id)->update(['deleted_at' => null]);
    craEliminar($caja)->assertSessionHasNoErrors();
    expect($caja->fresh()->estado())->toBe('revertido')
        ->and(CuentaCorriente::totalesDeOrigen($o)['pagado'])->toBe('0.00')
        ->and(AvatarIntervencion::where('operacion', 'cobro_huerfano')->count())->toBe(1)
        ->and(AvatarIntervencion::where('operacion', 'caja_eliminar')->count())->toBe(1);
    craConsistente();
});
