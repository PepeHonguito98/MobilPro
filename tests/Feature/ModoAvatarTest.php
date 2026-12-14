<?php

/**
 * MODO AVATAR: activación global, exclusividad del Programador, edición, importes, papelera,
 * recuperación, reversiones y auditoría.
 */

use App\Models\Asiento;
use App\Models\Auditoria;
use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\Dispositivo;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Avatar\Huerfanos;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Finanzas\Conciliacion;
use App\Support\Finanzas\Contabilidad;
use App\Support\Ordenes\Cotizaciones;
use App\Support\Ordenes\PagosOrden;
use App\Support\Ventas\RegistroVentas;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    avEncender($this->admin);
});

function avEncender(User $u, bool $si = true): void
{
    $u->forceFill(['preferencias' => array_merge((array) $u->preferencias, ['avatar' => $si])])->save();
}

function avComo(?User $u = null): mixed
{
    auth()->forgetGuards();

    return test()->actingAs(($u ?? test()->admin)->fresh());
}

/** Cambia un campo de la orden o la venta por la ruta real. */
function avEditar(OrdenReparacion|Venta $b, string $campo, mixed $valor, array $extra = [], ?string $entidad = null, ?int $id = null)
{
    $m = $b->getMorphClass();

    return avComo()->put(route('panel.avatar.editar', [$m, $b->id]), $extra + ['motivo' => 'Corrección',
        'cambios' => [['entidad' => $entidad ?? $m, 'id' => $id ?? $b->id, 'campo' => $campo, 'valor' => $valor]]]);
}

function avEntregar(OrdenReparacion $o): OrdenReparacion
{
    avComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'entregado', 'motivo' => 'Se retiró', 'retirado_por' => 'Laura', 'confirma_cargo' => true])->assertSessionHasNoErrors();

    return $o->fresh();
}

function avVenta(?Cliente $cliente, array $pagos = [], string $precio = '10000.00'): Venta
{
    return RegistroVentas::confirmar(['cliente_id' => $cliente?->id, 'lineas' => [['tipo' => 'otro', 'descripcion' => 'Funda', 'cantidad' => 2, 'precio' => $precio]],
        'descuento' => '0.00', 'pagos' => $pagos], test()->admin);
}

function avImporte(OrdenReparacion|Venta $b, int $doc, array $lineas, string $descuento = '0')
{
    return avComo()->put(route('panel.avatar.importe', [$b->getMorphClass(), $b->id]), ['motivo' => 'Precio mal cargado', 'documento' => $doc, 'lineas' => $lineas, 'descuento' => $descuento, 'confirma_cargo' => true]);
}

function avSaldo(int $clienteId): string
{
    return CuentaCorriente::saldo($clienteId);
}

/** Ningún concepto de la conciliación queda con diferencias sin explicar. */
function avConcilia(): void
{
    Contabilidad::sincronizar();
    foreach (Conciliacion::clientes()['conceptos'] as $c) {
        expect($c['sin_explicar'])->toBe('0.00', $c['nombre']);
    }
}

// ---------------------------------------------------------------- activación y exclusividad

test('el interruptor es del Programador, se audita y vale para todas las pantallas', function () {
    avEncender($this->admin, false);
    $o = e17Orden($this->admin);
    avComo()->get(route('panel.avatar.show', ['orden', $o->id]))->assertForbidden();
    avEditar($o, 'imei1', '123')->assertForbidden();

    avComo()->put(route('panel.preferencias.avatar'), ['activo' => true])->assertSessionHasNoErrors();

    expect(Auditoria::where('accion', 'avatar.modo')->sole()->despues['activo'])->toBeTrue();
    avComo()->get(route('panel'))->assertInertia(fn (Assert $p) => $p->where('avatar', ['puede' => true, 'encendido' => true, 'activo' => true]));
    avComo()->get(route('panel.avatar.show', ['orden', $o->id]))->assertOk();
    avComo()->get(route('panel.avatar.index'))->assertOk();
});

test('ningún otro rol puede encenderlo ni usarlo, aunque tenga la preferencia guardada', function (string $rol) {
    $o = e17Orden($this->admin);
    $u = e17Usuario($rol);
    avComo($u)->put(route('panel.preferencias.avatar'), ['activo' => true])->assertForbidden();
    avEncender($u);

    $m = ['motivo' => 'x', 'confirmacion' => $o->numero];
    avComo($u)->get(route('panel.avatar.index'))->assertForbidden();
    avComo($u)->get(route('panel.avatar.show', ['orden', $o->id]))->assertForbidden();
    avComo($u)->put(route('panel.avatar.editar', ['orden', $o->id]), $m)->assertForbidden();
    avComo($u)->post(route('panel.avatar.estado', $o->id), $m)->assertForbidden();
    avComo($u)->put(route('panel.avatar.importe', ['orden', $o->id]), $m)->assertForbidden();
    avComo($u)->post(route('panel.avatar.revertir', ['orden', $o->id]), $m)->assertForbidden();
    avComo($u)->delete(route('panel.avatar.eliminar', ['orden', $o->id]), $m)->assertForbidden();
    avComo($u)->post(route('panel.avatar.restaurar', ['orden', $o->id]), $m)->assertForbidden();
    avComo($u)->post(route('panel.avatar.deshacer', 1), $m)->assertForbidden();
    expect(OrdenReparacion::find($o->id))->not->toBeNull();
})->with(['socio', 'vendedor', 'tecnico', 'asistente']);

test('sin sesión o con la cuenta desactivada no se usa', function () {
    auth()->forgetGuards();
    $this->get(route('panel.avatar.index'))->assertRedirect(route('login'));
    $this->admin->forceFill(['activo' => false])->save();
    expect(ModoAvatar::activo($this->admin->fresh()))->toBeFalse();
});

// ---------------------------------------------------------------- edición

test('modifica cualquier dato de una orden entregada y deja quién, cuándo, dónde, qué y por qué', function () {
    $o = avEntregar(e17Orden($this->admin));
    $entrega = $o->entrega;

    avComo()->put(route('panel.avatar.editar', ['orden', $o->id]), ['motivo' => 'El cliente avisó', 'cambios' => [
        ['entidad' => 'orden', 'id' => $o->id, 'campo' => 'imei1', 'valor' => '356938035643809'],
        ['entidad' => 'orden', 'id' => $o->id, 'campo' => 'falla_declarada', 'valor' => 'No da imagen'],
        ['entidad' => 'orden', 'id' => $o->id, 'campo' => 'fecha_ingreso', 'valor' => '2024-03-05T09:30'],
        ['entidad' => 'orden', 'id' => $o->id, 'campo' => 'porta_sim', 'valor' => true],
        ['entidad' => 'orden', 'id' => $o->id, 'campo' => 'cliente_snapshot.nombre', 'valor' => 'Laura G.'],
        ['entidad' => 'entrega', 'id' => $entrega->id, 'campo' => 'fecha', 'valor' => '2024-03-10T22:15'],
        ['entidad' => 'entrega', 'id' => $entrega->id, 'campo' => 'retirado_por', 'valor' => 'Hermano'],
    ]])->assertSessionHasNoErrors();

    $o->refresh();
    expect($o->imei1)->toBe('356938035643809')->and($o->falla_declarada)->toBe('No da imagen')
        ->and($o->fecha_ingreso->format('Y-m-d H:i'))->toBe('2024-03-05 09:30')->and($o->porta_sim)->toBeTrue()
        ->and($o->cliente_snapshot['nombre'])->toBe('Laura G.')
        // La entrega se guarda en UTC: 22:15 de Argentina son las 01:15 del día siguiente.
        ->and($o->entrega->fecha->format('Y-m-d H:i'))->toBe('2024-03-11 01:15')->and($o->entrega->retirado_por)->toBe('Hermano');

    $x = AvatarIntervencion::where('campo', 'imei1')->sole();
    expect($x->usuario)->toBe('Programador')->and($x->user_id)->toBe($this->admin->id)->and($x->entorno)->toBe('produccion')
        ->and($x->modulo)->toBe('orden')->and($x->referencia)->toBe($o->numero)->and($x->anterior['valor'])->toBeNull()
        ->and($x->nuevo['valor'])->toBe('356938035643809')->and($x->motivo)->toBe('El cliente avisó')->and($x->created_at)->not->toBeNull()
        ->and(AvatarIntervencion::where('operacion', 'editar')->pluck('lote')->unique())->toHaveCount(1);
});

test('sin motivo no se guarda nada', function () {
    $o = e17Orden($this->admin);
    avEditar($o, 'imei1', '1', ['motivo' => '  '])->assertSessionHasErrors('motivo');
    expect($o->fresh()->imei1)->toBeNull()->and(AvatarIntervencion::count())->toBe(0);
});

test('lo que mueve dinero, numeración o estado no se edita como un dato', function (string $campo) {
    $o = e17Orden($this->admin);
    $antes = $o->fresh()->getAttributes();
    avEditar($o, $campo, '5')->assertSessionHasErrors('cambios');
    expect($o->fresh()->getAttributes())->toBe($antes);
})->with(['id', 'numero', 'estado', 'avatar_eliminada_at', 'reparacion_mensaje_id', 'no_existe']);

test('valores inválidos, desactualizados o de otra orden se rechazan', function () {
    $o = e17Orden($this->admin);
    $otra = avEntregar(e17Orden($this->admin));
    $k = "orden.{$o->id}.";
    avEditar($o, 'fecha_ingreso', 'ayer')->assertSessionHasErrors($k.'fecha_ingreso');
    avEditar($o, 'fecha_ingreso', '')->assertSessionHasErrors($k.'fecha_ingreso');
    avEditar($o, 'precio_desde', '-5')->assertSessionHasErrors($k.'precio_desde');
    avEditar($o, 'prioridad', 'ya')->assertSessionHasErrors($k.'prioridad');
    avEditar($o, 'tecnico_id', 99999)->assertSessionHasErrors($k.'tecnico_id');
    avEditar($o, 'cliente_id', 99999)->assertSessionHasErrors($k.'cliente_id');
    avEditar($o, 'retirado_por', 'X', [], 'entrega', $otra->entrega->id)->assertSessionHasErrors('cambios');
    avComo()->put(route('panel.avatar.editar', ['orden', $o->id]), ['motivo' => 'x', 'cambios' => [
        ['entidad' => 'orden', 'id' => $o->id, 'campo' => 'imei1', 'valor' => '2', 'previo' => '1'],
    ]])->assertSessionHasErrors($k.'imei1');
    expect(AvatarIntervencion::where('operacion', 'editar')->count())->toBe(0);
});

test('cambia el modelo y los comprobantes lo acompañan; deshacer lo devuelve igual', function () {
    $o = e17Orden($this->admin);
    $foto = $o->equipo_snapshot;
    $d = Dispositivo::create(['marca_id' => $o->dispositivo->marca_id, 'modelo' => 'Galaxy S21', 'clave' => Dispositivo::claveDe('Samsung', 'Galaxy S21')]);

    avEditar($o, 'dispositivo_id', $d->id)->assertSessionHasNoErrors();
    expect($o->fresh()->equipo_snapshot['modelo'])->toBe('Galaxy S21')->and($o->fresh()->dispositivo_id)->toBe($d->id);

    avComo()->post(route('panel.avatar.deshacer', AvatarIntervencion::sole()->id), ['motivo' => 'Me equivoqué'])->assertSessionHasNoErrors();
    expect($o->fresh()->equipo_snapshot)->toEqual($foto)->and(AvatarIntervencion::latest('id')->first()->recupera_id)->not->toBeNull();
});

test('asignar técnico a una orden cerrada queda en su historial', function () {
    $o = avEntregar(e17Orden($this->admin));
    $t = e17Usuario('tecnico');
    avEditar($o, 'tecnico_id', $t->id)->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBe($t->id)->and($o->asignaciones()->latest('id')->first()->tecnico_id)->toBe($t->id);
});

test('deshacer avisa si el dato cambió después', function () {
    $o = e17Orden($this->admin);
    avEditar($o, 'serie', 'A1')->assertSessionHasNoErrors();
    $x = AvatarIntervencion::sole();
    $o->fresh()->forceFill(['serie' => 'B2'])->save();

    avComo()->post(route('panel.avatar.deshacer', $x->id), ['motivo' => 'x'])->assertSessionHasErrors('forzar');
    expect($o->fresh()->serie)->toBe('B2');
    avComo()->post(route('panel.avatar.deshacer', $x->id), ['motivo' => 'x', 'forzar' => true])->assertSessionHasNoErrors();
    expect($o->fresh()->serie)->toBeNull();
});

test('el historial de intervenciones no se modifica ni se borra', function () {
    avEditar(e17Orden($this->admin), 'serie', 'A1');
    $x = AvatarIntervencion::sole();
    expect(fn () => $x->update(['motivo' => 'otro']))->toThrow(LogicException::class)
        ->and(fn () => $x->delete())->toThrow(LogicException::class);
});

// ---------------------------------------------------------------- cambio de cliente

test('cambiar el cliente con saldo pide confirmación y traslada la deuda', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    $viejo = $o->cliente_id;
    $nuevo = Cliente::create(['nombre' => 'Ana', 'apellido' => 'Ruiz']);

    avEditar($o, 'cliente_id', $nuevo->id)->assertSessionHasErrors('saldo');
    expect($o->fresh()->cliente_id)->toBe($viejo);

    avEditar($o, 'cliente_id', $nuevo->id, ['confirma_saldo' => true])->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->cliente_snapshot['nombre'])->toContain('Ana')->and(avSaldo($viejo))->toBe('0.00')->and(avSaldo($nuevo->id))->toBe('-30000.00')
        ->and(CuentaCorriente::totalesDeOrigen($o))->toMatchArray(['cargado' => '30000.00', 'pendiente' => '30000.00']);

    // Corregir el importe después sigue dejando todo en la cuenta del cliente nuevo.
    $c = $o->cotizaciones()->sole();
    avImporte($o, $c->id, [$c->detalles()->sole()->id => '20000'])->assertSessionHasNoErrors();
    expect(avSaldo($viejo))->toBe('0.00')->and(avSaldo($nuevo->id))->toBe('-20000.00');
    avConcilia();
});

test('una venta con el cliente cambiado se anula sin dejar saldos', function () {
    [$viejo] = e17Base();
    $v = avVenta($viejo, [['medio' => 'efectivo', 'importe' => '5000.00']]);
    $nuevo = Cliente::create(['nombre' => 'Ana', 'apellido' => 'Ruiz']);
    avEditar($v, 'cliente_id', $nuevo->id, ['confirma_saldo' => true])->assertSessionHasNoErrors();
    expect(avSaldo($viejo->id))->toBe('0.00')->and(avSaldo($nuevo->id))->toBe('-15000.00');

    avEditar($v, 'cliente_id', null)->assertSessionHasErrors('saldo');
    RegistroVentas::anular($v->fresh(), 'x', false, $this->admin);
    expect(avSaldo($viejo->id))->toBe('0.00')->and(avSaldo($nuevo->id))->toBe('0.00')
        ->and((int) CajaMovimiento::query()->selectRaw('SUM(importe * sentido) AS t')->value('t'))->toBe(0);
    avConcilia();
});

// ---------------------------------------------------------------- estados

test('pasa a cualquier estado, también desde entregada, y se vuelve a entregar sin duplicar la entrega', function () {
    $o = avEntregar(e17Orden($this->admin));
    $entrega = $o->entrega->id;
    expect($o->estado)->toBe('entregado');

    avComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'en_reparacion', 'motivo' => 'Se entregó por error'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_reparacion')->and($o->historial()->reorder()->latest('id')->first()->observacion)->toContain('Se entregó por error');

    avEntregar($o->fresh());
    expect($o->fresh()->estado)->toBe('entregado')->and($o->entrega()->count())->toBe(1)->and($o->entrega()->value('id'))->toBe($entrega);
    $x = AvatarIntervencion::where('operacion', 'estado')->orderBy('id')->get();
    expect($x)->toHaveCount(3)->and($x[1]->anterior['valor'])->toBe('entregado')->and($x[1]->nuevo['valor'])->toBe('en_reparacion');
});

test('entregar exige quién retiró; fuera del modo una entregada no se reabre', function () {
    $o = e17Orden($this->admin);
    avComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'entregado', 'motivo' => 'x', 'confirma_cargo' => true])->assertSessionHasErrors('retirado_por');
    expect($o->fresh()->estado)->toBe('recibido');

    avEntregar($o);
    avComo()->post(route('panel.ordenes.estado', $o), ['estado' => 'en_reparacion', 'excepcion' => true, 'observacion' => 'x'])->assertSessionHasErrors('estado');
    expect($o->fresh()->estado)->toBe('entregado');
});

test('una orden cancelada se recupera', function () {
    $o = e17Orden($this->admin);
    avComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'cancelado', 'motivo' => 'x'])->assertSessionHasNoErrors();
    avComo()->post(route('panel.avatar.deshacer', AvatarIntervencion::sole()->id), ['motivo' => 'x'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('recibido');
});

// ---------------------------------------------------------------- importes

test('corregir un presupuesto aprobado reemplaza el cargo sin tocar los movimientos ni la caja', function () {
    $o = e17Orden($this->admin);
    $c = e17CotizarYAprobar($o, $this->admin, '30000');
    avComo()->post(route('panel.ordenes.pagos', $o), ['importe' => '10000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $viejo = ClienteMovimiento::findOrFail($c->cargo_movimiento_id);
    $caja = CajaMovimiento::count();
    $linea = $c->detalles()->sole()->id;

    avImporte($o, $c->id, [$linea => '25000,50'], '500')->assertSessionHasNoErrors();

    expect($c->fresh()->total)->toBe('24500.50')->and($viejo->fresh()->importe)->toBe('30000.00')->and($viejo->reversion()->exists())->toBeTrue()
        ->and(CuentaCorriente::totalesDeOrigen($o->fresh()))->toMatchArray(['cargado' => '24500.50', 'pagado' => '10000.00', 'pendiente' => '14500.50'])
        ->and(CajaMovimiento::count())->toBe($caja);
    avConcilia();

    avComo()->post(route('panel.avatar.deshacer', AvatarIntervencion::sole()->id), ['motivo' => 'x'])->assertSessionHasErrors('cargo');
    avComo()->post(route('panel.avatar.deshacer', AvatarIntervencion::sole()->id), ['motivo' => 'x', 'confirma_cargo' => true])->assertSessionHasNoErrors();
    expect(CuentaCorriente::totalesDeOrigen($o->fresh())['cargado'])->toBe('30000.00')->and($c->fresh()->total)->toBe('30000.00');
    avConcilia();
});

test('un presupuesto sin aprobar cambia de importe sin cargar nada', function () {
    $o = e17Orden($this->admin);
    $c = e17CotizarYAprobar($o, $this->admin, '30000', false);
    avImporte($o, $c->id, [$c->detalles()->sole()->id => '40000'])->assertSessionHasNoErrors();
    expect($c->fresh()->total)->toBe('40000.00')->and(ClienteMovimiento::count())->toBe(0);
});

test('en una orden entregada la diferencia va en un asiento de hoy', function (string $precio, string $diferencia) {
    $o = e17Orden($this->admin);
    $c = e17CotizarYAprobar($o, $this->admin, '30000');
    avEntregar($o);
    Contabilidad::sincronizar();
    $original = Asiento::where('origen_clave', 'entrega:'.$o->entrega()->value('id'))->sole();

    avImporte($o, $c->id, [$c->detalles()->sole()->id => $precio])->assertSessionHasNoErrors();

    expect((float) $original->fresh()->total)->toBe(30000.0)
        ->and(Asiento::where('origen_clave', 'like', "avatar_orden:{$o->id}:%")->sole()->total + 0)->toEqual((float) $diferencia)
        ->and($o->entrega()->value('importe_final') + 0)->toEqual((float) $precio);
    avConcilia();
})->with([['45000', '15000.00'], ['12000', '18000.00'], ['0', '30000.00']]);

test('con el período actual cerrado no se corrige el importe y no queda nada a medias', function () {
    $o = e17Orden($this->admin);
    $c = e17CotizarYAprobar($o, $this->admin, '30000');
    avEntregar($o);
    Contabilidad::sincronizar();
    DB::table('periodos_contables')->insert(['periodo' => now(CuentaCorriente::ZONA)->format('Y-m'), 'estado' => 'cerrado', 'cerrado_por' => $this->admin->id, 'cerrado_at' => now()]);

    avImporte($o, $c->id, [$c->detalles()->sole()->id => '45000'])->assertSessionHasErrors();
    expect($c->fresh()->total)->toBe('30000.00')->and(CuentaCorriente::totalesDeOrigen($o->fresh())['cargado'])->toBe('30000.00');
});

test('corregir una venta con cliente actualiza cargo, estado y asiento; anularla después no deja restos', function () {
    [$cliente] = e17Base();
    $v = avVenta($cliente, [['medio' => 'efectivo', 'importe' => '20000.00']]);
    Contabilidad::sincronizar();
    expect($v->estado)->toBe('pagada');

    avImporte($v, $v->id, [$v->detalles()->sole()->id => '12500'])->assertSessionHasNoErrors();
    $v->refresh();
    expect($v->total)->toBe('25000.00')->and($v->estado)->toBe('pendiente')->and(avSaldo($cliente->id))->toBe('-5000.00');
    avConcilia();

    RegistroVentas::anular($v, 'x', false, $this->admin);
    expect(avSaldo($cliente->id))->toBe('0.00');
    avConcilia();
});

test('no se corrige el importe de ventas sin cliente, anuladas ni importes inválidos', function () {
    [$cliente] = e17Base();
    $sin = avVenta(null, [['medio' => 'efectivo', 'importe' => '20000.00']]);
    avImporte($sin, $sin->id, [$sin->detalles()->sole()->id => '1'])->assertSessionHasErrors('importe');
    $v = avVenta($cliente);
    avImporte($v, $v->id, [$v->detalles()->sole()->id => '-1'])->assertSessionHasErrors('importe');
    avImporte($v, $v->id, [$v->detalles()->sole()->id => '10'], '99999')->assertSessionHasErrors('importe');
    avImporte($v, $v->id, [])->assertSessionHasErrors();
    RegistroVentas::anular($v, 'x', false, $this->admin);
    avImporte($v, $v->id, [$v->detalles()->sole()->id => '1'])->assertSessionHasErrors('importe');
    expect($sin->fresh()->total)->toBe('20000.00')->and($v->fresh()->total)->toBe('20000.00');
});

// ---------------------------------------------------------------- reversiones

test('revertir exige confirmación y revierte un solo movimiento con su caja', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    foreach (['10000', '5000'] as $importe) {
        avComo()->post(route('panel.ordenes.pagos', $o), ['importe' => $importe, 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    }
    $pago = ClienteMovimiento::where('tipo', 'pago')->orderBy('id')->firstOrFail();
    $ruta = route('panel.avatar.revertir', ['orden', $o->id]);

    avComo()->post($ruta, ['movimiento' => $pago->id, 'motivo' => 'x', 'confirmacion' => 'si'])->assertSessionHasErrors('confirmacion');
    expect($pago->reversion()->exists())->toBeFalse();

    avComo()->post($ruta, ['movimiento' => $pago->id, 'motivo' => 'x', 'confirmacion' => 'REVERTIR'])->assertSessionHasNoErrors();
    expect(CuentaCorriente::totalesDeOrigen($o)['pagado'])->toBe('5000.00')->and(CajaMovimiento::where('tipo', 'reversion')->count())->toBe(1);
    avComo()->post($ruta, ['movimiento' => $pago->id, 'motivo' => 'x', 'confirmacion' => 'REVERTIR'])->assertSessionHasErrors('movimiento');

    // Ni el de otra operación ni el cargo de una venta.
    $v = avVenta($o->cliente);
    avComo()->post($ruta, ['movimiento' => $v->cargo_movimiento_id, 'motivo' => 'x', 'confirmacion' => 'REVERTIR'])->assertSessionHasErrors('movimiento');
    avComo()->post(route('panel.avatar.revertir', ['venta', $v->id]), ['movimiento' => $v->cargo_movimiento_id, 'motivo' => 'x', 'confirmacion' => 'REVERTIR'])->assertSessionHasErrors('movimiento');
    avConcilia();
});

test('corregir un cobro de una orden entregada de $1 a $28.000 deja el saldo en cero', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '28000');
    avComo()->post(route('panel.ordenes.pagos', $o), ['importe' => '1', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $o = avEntregar($o);
    expect($o->entrega->saldo_pendiente)->toBe('27999.00');
    $pago = OrdenPago::where('orden_id', $o->id)->sole();
    $ruta = route('panel.avatar.cobro', ['orden', $o->id]);
    $cajaAntes = CajaMovimiento::count();

    avComo()->put($ruta, ['pago' => $pago->id, 'importe' => '28000', 'motivo' => ''])->assertSessionHasErrors('motivo');
    avComo()->put($ruta, ['pago' => $pago->id, 'importe' => '0', 'motivo' => 'Error de tipeo'])->assertSessionHasErrors('importe');
    avComo()->put($ruta, ['pago' => $pago->id, 'importe' => '1', 'motivo' => 'Error de tipeo'])->assertSessionHasErrors('importe');
    avComo()->put($ruta, ['pago' => $pago->id, 'importe' => '30000', 'motivo' => 'Error de tipeo'])->assertSessionHasErrors('importe');
    expect(CajaMovimiento::count())->toBe($cajaAntes)->and(OrdenPago::where('orden_id', $o->id)->count())->toBe(1);

    avComo()->put($ruta, ['pago' => $pago->id, 'importe' => '28000', 'motivo' => 'Error de tipeo'])->assertSessionHasNoErrors();

    $o = $o->fresh();
    $resumen = PagosOrden::resumen($o);
    expect($resumen['pagado'])->toBe('28000.00')->and($resumen['saldo'])->toBe('0.00')->and($resumen['historial'])->toHaveCount(1)
        ->and($resumen['historial'][0]['importe'])->toBe('28000.00')
        ->and(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('0.00')
        ->and($o->entrega->importe_pagado)->toBe('28000.00')->and($o->entrega->saldo_pendiente)->toBe('0.00');
    // El cobro original no se tocó: sigue en el libro, revertido, con su caja revertida y otro cobro vigente.
    expect(OrdenPago::where('orden_id', $o->id)->count())->toBe(2)->and(Dinero::normalizar($pago->fresh()->getRawOriginal('importe')))->toBe('1.00')
        ->and(ClienteMovimiento::find($pago->cliente_movimiento_id)->reversion()->exists())->toBeTrue()
        ->and(CajaMovimiento::where('tipo', 'reversion')->count())->toBe(1);
    $x = AvatarIntervencion::where('operacion', 'cobro')->sole();
    expect($x->motivo)->toBe('Error de tipeo')->and($x->anterior['importe'])->toBe('1.00')->and($x->nuevo['importe'])->toBe('28000.00')->and($x->referencia)->toBe($o->numero);
    // El cobro ya revertido no se vuelve a corregir.
    avComo()->put($ruta, ['pago' => $pago->id, 'importe' => '5', 'motivo' => 'Otra vez'])->assertSessionHasErrors('pago');
    avConcilia();
});

test('corregir un cobro solo lo hace el Programador con el modo encendido y sobre su propia orden', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '10000');
    avComo()->post(route('panel.ordenes.pagos', $o), ['importe' => '1', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $pago = OrdenPago::where('orden_id', $o->id)->sole();
    $otra = e17Orden($this->admin);
    $u = e17Usuario('vendedor');
    avEncender($u);

    avComo($u)->put(route('panel.avatar.cobro', ['orden', $o->id]), ['pago' => $pago->id, 'importe' => '10000', 'motivo' => 'x'])->assertForbidden();
    avComo()->put(route('panel.avatar.cobro', ['orden', $otra->id]), ['pago' => $pago->id, 'importe' => '10000', 'motivo' => 'x'])->assertSessionHasErrors('pago');
    avComo()->put(route('panel.avatar.cobro', ['venta', 1]), ['pago' => $pago->id, 'importe' => '10000', 'motivo' => 'x'])->assertNotFound();
    expect(OrdenPago::where('orden_id', $o->id)->count())->toBe(1);
});

test('revertir el cargo de una orden entregada también corrige la contabilidad', function () {
    $o = e17Orden($this->admin);
    $c = e17CotizarYAprobar($o, $this->admin, '30000');
    avEntregar($o);
    Contabilidad::sincronizar();
    avComo()->post(route('panel.avatar.revertir', ['orden', $o->id]), ['movimiento' => $c->fresh()->cargo_movimiento_id, 'motivo' => 'x', 'confirmacion' => 'REVERTIR'])->assertSessionHasNoErrors();
    expect(avSaldo($o->cliente_id))->toBe('0.00')->and((float) $o->entrega()->value('importe_final'))->toBe(0.0);
    avConcilia();
});

// ---------------------------------------------------------------- papelera

test('eliminar una orden con cobros exige revertirlos antes; ya revertidos, se oculta, se recupera y queda igual', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    avComo()->post(route('panel.ordenes.pagos', $o), ['importe' => '10000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $foto = fn () => [ClienteMovimiento::count(), CajaMovimiento::count(), avSaldo($o->cliente_id), DB::table('inventario_movimientos')->count()];

    avComo()->get(route('panel.avatar.show', ['orden', $o->id]))->assertInertia(fn (Assert $p) => $p
        ->where('dependencias.0.texto', 'Movimientos de caja (neto cobrado)')->where('dependencias.0.importe', '10000.00')->where('dependencias.1.cantidad', 2));

    // Con un cobro vigente en la caja no se elimina: quedaría un ingreso sin orden.
    $antesBloqueo = $foto();
    avComo()->delete(route('panel.avatar.eliminar', ['orden', $o->id]), ['motivo' => 'Duplicada', 'confirmacion' => $o->numero])->assertSessionHasErrors('cobros');
    expect($foto())->toBe($antesBloqueo)->and(OrdenReparacion::find($o->id))->not->toBeNull();

    $pago = ClienteMovimiento::where('tipo', 'pago')->where('origen_id', $o->id)->firstOrFail();
    avComo()->post(route('panel.avatar.revertir', ['orden', $o->id]), ['movimiento' => $pago->id, 'motivo' => 'Prueba', 'confirmacion' => 'REVERTIR'])->assertSessionHasNoErrors();
    $antes = $foto();
    avComo()->delete(route('panel.avatar.eliminar', ['orden', $o->id]), ['motivo' => 'Duplicada', 'confirmacion' => 'otra'])->assertSessionHasErrors('confirmacion');
    avComo()->delete(route('panel.avatar.eliminar', ['orden', $o->id]), ['motivo' => 'Duplicada', 'confirmacion' => $o->numero])->assertRedirect(route('panel.avatar.index'));

    expect($foto())->toBe($antes)->and(OrdenReparacion::find($o->id))->toBeNull();
    avComo()->get(route('panel.ordenes.show', $o->id))->assertNotFound();
    avComo()->post(route('panel.ordenes.pagos', $o->id), ['importe' => '1', 'medio' => 'efectivo'])->assertNotFound();
    avComo()->get(route('panel.ordenes.index'))->assertInertia(fn (Assert $p) => $p->where('ordenes.data', []));
    avComo()->get(route('panel.clientes.show', $o->cliente_id))->assertOk();
    avComo()->get(route('panel'))->assertOk();
    avEditar($o, 'serie', 'X')->assertNotFound();
    avComo()->get(route('panel.avatar.index'))->assertInertia(fn (Assert $p) => $p->where('papelera.0.numero', $o->numero));
    avComo()->get(route('panel.avatar.show', ['orden', $o->id]))->assertOk();
    avConcilia();

    // El número no se reutiliza.
    expect(e17Orden($this->admin)->numero)->not->toBe($o->numero);

    avComo()->post(route('panel.avatar.restaurar', ['orden', $o->id]), ['motivo' => 'Era válida'])->assertSessionHasNoErrors();
    avComo()->get(route('panel.ordenes.show', $o->id))->assertOk();
    expect($foto())->toBe($antes);
    avComo()->post(route('panel.avatar.restaurar', ['orden', $o->id]), ['motivo' => 'x'])->assertSessionHasErrors('motivo');
    expect(AvatarIntervencion::whereIn('operacion', ['eliminar', 'restaurar'])->pluck('operacion')->all())->toBe(['eliminar', 'restaurar']);
});

/** Cobro vigente de una orden de prueba, como lo dejaba la papelera antes de exigir la reversión. */
function avOrdenConCobroEnPapelera(): OrdenReparacion
{
    $o = e17Orden(test()->admin);
    e17CotizarYAprobar($o, test()->admin, '30000');
    avComo()->post(route('panel.ordenes.pagos', $o), ['importe' => '10000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    DB::table('ordenes_reparacion')->where('id', $o->id)->update(['avatar_eliminada_at' => now(), 'avatar_eliminada_por' => test()->admin->id]);

    return $o;
}

/** Entrada neta de caja de una orden. */
function avCajaNeta(int $ordenId): string
{
    return CajaMovimiento::where('origen_type', 'orden')->where('origen_id', $ordenId)->get()
        ->reduce(fn ($s, $m) => $m->sentido > 0 ? Dinero::sumar($s, Dinero::normalizar($m->getRawOriginal('importe'))) : Dinero::restar($s, Dinero::normalizar($m->getRawOriginal('importe'))), '0.00');
}

test('eliminar con «revertir los cobros» los revierte en la misma acción, con motivo y sin dejar ingresos huérfanos', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    avComo()->post(route('panel.ordenes.pagos', $o), ['importe' => '10000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();

    avComo()->delete(route('panel.avatar.eliminar', ['orden', $o->id]), ['motivo' => 'Era de prueba', 'confirmacion' => $o->numero, 'revertir_cobros' => true])
        ->assertSessionHasNoErrors()->assertRedirect(route('panel.avatar.index'));

    expect(OrdenReparacion::find($o->id))->toBeNull()
        ->and(avCajaNeta($o->id))->toBe('0.00')
        ->and(CajaMovimiento::where('tipo', 'reversion')->count())->toBe(1)
        ->and(Huerfanos::consulta()->count())->toBe(0)
        ->and(CuentaCorriente::totalesDeOrigen(OrdenReparacion::withoutGlobalScopes()->find($o->id))['pagado'])->toBe('0.00');
    $x = AvatarIntervencion::where('operacion', 'cobro_huerfano')->sole();
    expect($x->motivo)->toBe('Era de prueba')->and($x->referencia)->toBe($o->numero)->and($x->usuario)->toBe('Programador')
        ->and(AvatarIntervencion::where('operacion', 'eliminar')->count())->toBe(1);
    // Caja y contabilidad: la reversión se asienta y todo concilia.
    Contabilidad::sincronizar();
    expect(Asiento::where('origen_clave', 'like', 'caja:%')->count())->toBeGreaterThanOrEqual(2);
    avConcilia();
});

test('un cobro de una orden que ya está en la papelera se identifica y se revierte desde el MODO AVATAR', function () {
    $o = avOrdenConCobroEnPapelera();
    $visible = e17Orden($this->admin);
    e17CotizarYAprobar($visible, $this->admin, '20000');
    avComo()->post(route('panel.ordenes.pagos', $visible), ['importe' => '5000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    $caja = CajaMovimiento::where('origen_id', $o->id)->where('tipo', 'cobro_orden')->sole();
    $deVisible = CajaMovimiento::where('origen_id', $visible->id)->where('tipo', 'cobro_orden')->sole();

    // Se identifica en el MODO AVATAR y en la caja; el de una orden visible no.
    avComo()->get(route('panel.avatar.index'))->assertInertia(fn (Assert $p) => $p->has('huerfanos', 1)
        ->where('huerfanos.0.id', $caja->id)->where('huerfanos.0.orden', $o->numero)->where('huerfanos.0.importe', '10000.00'));
    avComo()->get(route('panel.finanzas.caja'))->assertInertia(fn (Assert $p) => $p
        ->where('movimientos.data', fn ($m) => collect($m)->firstWhere('id', $caja->id)['sin_orden'] === true && collect($m)->firstWhere('id', $deVisible->id)['sin_orden'] === false));

    // Exige motivo y la palabra REVERTIR; no toca lo que no es huérfano.
    $ruta = route('panel.avatar.huerfanos.revertir', $caja->id);
    avComo()->post($ruta, ['motivo' => 'x', 'confirmacion' => 'si'])->assertSessionHasErrors('confirmacion');
    avComo()->post($ruta, ['motivo' => '', 'confirmacion' => 'REVERTIR'])->assertSessionHasErrors('motivo');
    avComo()->post(route('panel.avatar.huerfanos.revertir', $deVisible->id), ['motivo' => 'x', 'confirmacion' => 'REVERTIR'])->assertSessionHasErrors('movimiento');
    expect(CajaMovimiento::where('tipo', 'reversion')->count())->toBe(0);

    avComo()->post($ruta, ['motivo' => 'Orden de prueba', 'confirmacion' => 'REVERTIR'])->assertSessionHasNoErrors();

    expect(avCajaNeta($o->id))->toBe('0.00')->and(avCajaNeta($visible->id))->toBe('5000.00')->and(Huerfanos::consulta()->count())->toBe(0)
        ->and(CajaMovimiento::where('tipo', 'reversion')->count())->toBe(1)
        ->and($caja->fresh()->reversion()->exists())->toBeTrue();
    $x = AvatarIntervencion::where('operacion', 'cobro_huerfano')->sole();
    expect($x->motivo)->toBe('Orden de prueba')->and($x->referencia)->toBe($o->numero)->and($x->registro_id)->toBe($caja->id);
    avComo()->post($ruta, ['motivo' => 'x', 'confirmacion' => 'REVERTIR'])->assertSessionHasErrors('movimiento');
    avComo()->get(route('panel.avatar.index'))->assertInertia(fn (Assert $p) => $p->has('huerfanos', 0)->where('intervenciones.data.0.operacion', 'Reversión de cobro de orden eliminada'));
    Contabilidad::sincronizar();
    expect(Asiento::where('origen_clave', 'like', 'caja:%')->count())->toBeGreaterThanOrEqual(3);
    avConcilia();
});

test('un cobro de una orden que ya no existe también se revierte sin tocar nada más', function () {
    $caja = CajaMovimiento::create(['fecha' => now(), 'tipo' => 'cobro_orden', 'sentido' => 1, 'importe' => '7000.00', 'medio' => 'efectivo', 'concepto' => 'Pago OR-F-9999',
        'user_id' => $this->admin->id, 'origen_type' => 'orden', 'origen_id' => 987654]);

    avComo()->get(route('panel.avatar.index'))->assertInertia(fn (Assert $p) => $p->where('huerfanos.0.id', $caja->id)->where('huerfanos.0.orden', null)
        ->where('huerfanos.0.motivo_huerfano', 'La orden ya no existe'));
    avComo()->post(route('panel.avatar.huerfanos.revertir', $caja->id), ['motivo' => 'Se borró la orden', 'confirmacion' => 'REVERTIR'])->assertSessionHasNoErrors();

    expect(avCajaNeta(987654))->toBe('0.00')->and(Huerfanos::consulta()->count())->toBe(0)
        ->and(AvatarIntervencion::where('operacion', 'cobro_huerfano')->sole()->referencia)->toBe('orden #987654');
    Contabilidad::sincronizar();
});

test('revertir ingresos huérfanos es solo del Programador con el modo encendido', function () {
    $o = avOrdenConCobroEnPapelera();
    $caja = CajaMovimiento::where('origen_id', $o->id)->where('tipo', 'cobro_orden')->sole();
    $socio = e17Usuario('socio');
    $ruta = route('panel.avatar.huerfanos.revertir', $caja->id);

    avComo($socio)->post($ruta, ['motivo' => 'x', 'confirmacion' => 'REVERTIR'])->assertForbidden();
    avEncender($this->admin, false);
    avComo()->post($ruta, ['motivo' => 'x', 'confirmacion' => 'REVERTIR'])->assertForbidden();
    expect(CajaMovimiento::where('tipo', 'reversion')->count())->toBe(0);
});

test('eliminar una venta conserva su dinero en los informes', function () {
    [$cliente] = e17Base();
    $v = avVenta($cliente, [['medio' => 'efectivo', 'importe' => '20000.00']]);
    avComo()->delete(route('panel.avatar.eliminar', ['venta', $v->id]), ['motivo' => 'x', 'confirmacion' => $v->numero])->assertSessionHasNoErrors();

    expect(Venta::find($v->id))->toBeNull()->and(DB::table('ventas')->where('id', $v->id)->value('estado'))->toBe('pagada');
    avComo()->get(route('panel.ventas.show', $v->id))->assertNotFound();
    avComo()->get(route('panel.ventas.index'))->assertOk();
    avComo()->get(route('panel.avatar.show', ['venta', $v->id]))->assertOk();
    avConcilia();
    expect(Asiento::where('origen_clave', "venta:{$v->id}")->exists())->toBeTrue()
        ->and($v->detalles()->first()->fresh()->load('venta')->venta)->not->toBeNull();
});

// ---------------------------------------------------------------- entornos

test('en DEMO interviene la demo y su historial no se mezcla con el de PRODUCCIÓN', function () {
    PreparadorDemo::preparar();
    $u = $this->admin;
    $u->forceFill(['preferencias' => ['avatar' => true, 'simulacion' => true]])->save();
    ModoAvatar::olvidar();

    avComo()->get(route('panel.avatar.index'))->assertOk();
    $id = ModoDemo::usar(function () use ($u) {
        $c = Cliente::create(['nombre' => 'Demo', 'apellido' => 'Uno']);

        return Venta::create(['numero' => 'VT-DEMO-1', 'fecha' => now(), 'cliente_id' => $c->id, 'user_id' => $u->id, 'subtotal' => 1, 'descuento' => 0, 'total' => 1, 'estado' => 'pendiente'])->id;
    });
    avComo()->put(route('panel.avatar.editar', ['venta', $id]), ['motivo' => 'x', 'cambios' => [['entidad' => 'venta', 'id' => $id, 'campo' => 'observaciones', 'valor' => 'Demo']]])->assertSessionHasNoErrors();

    expect(AvatarIntervencion::count())->toBe(0)
        ->and(ModoDemo::usar(fn () => AvatarIntervencion::sole()->entorno))->toBe('demo');

    // El interruptor se guarda en la base real también desde DEMO.
    avComo()->put(route('panel.preferencias.avatar'), ['activo' => false])->assertSessionHasNoErrors();
    expect($u->fresh()->preferencias['avatar'])->toBeFalse();
});

test('sin la migración la aplicación funciona y el modo no está disponible', function () {
    $o = e17Orden($this->admin);
    (require database_path('migrations/2026_12_22_100000_modo_avatar.php'))->down();
    ModoAvatar::olvidar();

    avComo()->get(route('panel.ordenes.show', $o->id))->assertOk()->assertInertia(fn (Assert $p) => $p->where('avatar', ['puede' => true, 'encendido' => true, 'activo' => false]));
    avComo()->get(route('panel.avatar.index'))->assertForbidden();
    ModoAvatar::olvidar();
});

// ---------------------------------------------------------------- hallazgos de la auditoría

test('corregir el importe exige confirmar el cargo nuevo', function () {
    $o = e17Orden($this->admin);
    $c = e17CotizarYAprobar($o, $this->admin, '30000');
    avComo()->put(route('panel.avatar.importe', ['orden', $o->id]), ['motivo' => 'x', 'documento' => $c->id, 'lineas' => [$c->detalles()->sole()->id => '20000']])
        ->assertSessionHasErrors('cargo');
    expect($c->fresh()->total)->toBe('30000.00')->and($c->detalles()->sole()->precio_unitario)->toEqual('30000.00')
        ->and(ClienteMovimiento::count())->toBe(1)->and(AvatarIntervencion::count())->toBe(0);

    avImporte($o, $c->id, [$c->detalles()->sole()->id => '20000'])->assertSessionHasNoErrors();
    expect(Cotizaciones::totalAprobado($o))->toBe('20000.00');
});

test('una aprobación parcial se corrige al importe nuevo y deshacer la devuelve igual', function () {
    $o = e17Orden($this->admin);
    $c = e17CotizarYAprobar($o, $this->admin, '30000', false);
    Cotizaciones::decidir($c, ['decision' => 'aprobada', 'fecha' => now()->format('Y-m-d\TH:i'), 'medio' => 'whatsapp', 'importe_autorizado' => '20000.00'], $this->admin);

    avImporte($o, $c->id, [$c->detalles()->sole()->id => '25000'])->assertSessionHasNoErrors();
    expect(avSaldo($o->cliente_id))->toBe('-25000.00');
    avComo()->post(route('panel.avatar.deshacer', AvatarIntervencion::sole()->id), ['motivo' => 'x', 'confirma_cargo' => true])->assertSessionHasNoErrors();
    expect(avSaldo($o->cliente_id))->toBe('-20000.00')->and($c->fresh()->total)->toBe('30000.00')->and(Cotizaciones::totalAprobado($o))->toBe('20000.00');
});

test('revertir una devolución de dinero de una orden entregada no toca el ingreso', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    $pago = CuentaCorriente::registrar($o->cliente, ['tipo' => 'credito', 'importe' => '40000.00', 'concepto' => 'Pago'], $this->admin, $o);
    $dev = CuentaCorriente::registrar($o->cliente, ['tipo' => 'devolucion', 'importe' => '5000.00', 'concepto' => 'Devolución'], $this->admin, $o);
    avEntregar($o);
    Contabilidad::sincronizar();

    avComo()->post(route('panel.avatar.revertir', ['orden', $o->id]), ['movimiento' => $dev->id, 'motivo' => 'x', 'confirmacion' => 'REVERTIR'])->assertSessionHasNoErrors();
    expect((float) $o->entrega()->value('importe_final'))->toBe(30000.0)->and(Asiento::where('origen_clave', 'like', 'avatar_orden:%')->exists())->toBeFalse();
});

test('después de cambiar el cliente se puede aprobar otra versión del presupuesto', function () {
    $o = e17Orden($this->admin);
    $c = e17CotizarYAprobar($o, $this->admin, '30000');
    $viejo = $o->cliente_id;
    $nuevo = Cliente::create(['nombre' => 'Ana', 'apellido' => 'Ruiz']);
    avEditar($o, 'cliente_id', $nuevo->id, ['confirma_saldo' => true])->assertSessionHasNoErrors();

    $v2 = Cotizaciones::nuevaVersion($c->fresh(), $this->admin);
    Cotizaciones::decidir($v2, ['decision' => 'aprobada', 'fecha' => now()->format('Y-m-d\TH:i'), 'medio' => 'whatsapp'], $this->admin);
    expect(avSaldo($viejo))->toBe('0.00')->and(avSaldo($nuevo->id))->toBe('-30000.00');
    avConcilia();
});

test('una orden reabierta reconoce al volver a entregarse lo que se cargó después', function (bool $avatar) {
    $o = e17Orden($this->admin);
    avComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'sin_reparacion', 'motivo' => 'x'])->assertSessionHasNoErrors();
    avEntregar($o->fresh());
    Contabilidad::sincronizar();
    avComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'en_diagnostico', 'motivo' => 'x'])->assertSessionHasNoErrors();
    $c = e17CotizarYAprobar($o->fresh(), $this->admin, '30000');
    if ($avatar) {
        avEntregar($o->fresh());
    } else {
        avComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'listo_para_retirar', 'motivo' => 'x'])->assertSessionHasNoErrors();
        avComo()->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'estado_final' => 'Ok', 'conformidad' => true])->assertSessionHasNoErrors();
    }
    expect($o->fresh()->estado)->toBe('entregado')->and((float) $o->entrega()->value('importe_final'))->toBe(30000.0)->and($o->entrega()->count())->toBe(1);
    avConcilia();

    avImporte($o, $c->id, [$c->detalles()->sole()->id => '10000'])->assertSessionHasNoErrors();
    expect((float) $o->entrega()->value('importe_final'))->toBe(10000.0);
    avConcilia();
})->with([true, false]);

test('corregir un presupuesto aprobado después de la entrega no resta el ingreso ya reconocido', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    avEntregar($o);
    Contabilidad::sincronizar();
    avComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'en_reparacion', 'motivo' => 'x'])->assertSessionHasNoErrors();
    $this->travel(1)->minutes();
    $extra = Cotizaciones::guardarBorrador($o->fresh(), null, ['lineas' => [['tipo' => 'servicio', 'descripcion' => 'Extra', 'cantidad' => '1.00', 'precio_unitario' => '10000.00']], 'fecha' => now()->format('Y-m-d')], $this->admin);
    Cotizaciones::decidir($extra, ['decision' => 'aprobada', 'fecha' => now()->format('Y-m-d\TH:i'), 'medio' => 'whatsapp'], $this->admin);

    avImporte($o, $extra->id, [$extra->detalles()->sole()->id => '0'])->assertSessionHasNoErrors();
    expect((float) $o->entrega()->value('importe_final'))->toBe(30000.0);
    avEntregar($o->fresh());
    avConcilia();
});

test('volver a «Entregado» nunca carga el precio sin avisar', function () {
    $o = e17Orden($this->admin, ['precio_modalidad' => 'fijo', 'precio_desde' => '30000']);
    avComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'sin_reparacion', 'motivo' => 'x'])->assertSessionHasNoErrors();
    avEntregar($o->fresh());
    avComo()->post(route('panel.avatar.estado', $o->id), ['estado' => 'en_reparacion', 'motivo' => 'x'])->assertSessionHasNoErrors();
    avComo()->post(route('panel.avatar.deshacer', AvatarIntervencion::latest('id')->first()->id), ['motivo' => 'x'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('entregado')->and(ClienteMovimiento::count())->toBe(0);

    // Sin entrega previa sí se carga, pero solo si se confirma.
    $p = e17Orden($this->admin, ['precio_modalidad' => 'fijo', 'precio_desde' => '30000']);
    $datos = ['estado' => 'entregado', 'motivo' => 'x', 'retirado_por' => 'Laura'];
    avComo()->post(route('panel.avatar.estado', $p->id), $datos)->assertSessionHasErrors('cargo');
    expect($p->fresh()->estado)->toBe('recibido')->and(ClienteMovimiento::count())->toBe(0);
    avComo()->post(route('panel.avatar.estado', $p->id), $datos + ['confirma_cargo' => true])->assertSessionHasNoErrors();
    expect(avSaldo($p->cliente_id))->toBe('-30000.00');
    avConcilia();
});

test('una intervención sincroniza la contabilidad y no deja fechar en un período cerrado algo sin asentar', function () {
    $o = e17Orden($this->admin);
    $c = e17CotizarYAprobar($o, $this->admin, '30000');
    DB::table('periodos_contables')->insert(['periodo' => '2024-03', 'estado' => 'cerrado', 'cerrado_por' => $this->admin->id, 'cerrado_at' => now()]);
    avEntregar($o);
    $id = $o->entrega()->value('id');
    expect(Asiento::where('origen_clave', "entrega:{$id}")->exists())->toBeTrue();
    avEditar($o, 'fecha', '2024-03-10T10:00', [], 'entrega', $id)->assertSessionHasNoErrors();

    DB::table('asiento_lineas')->delete();
    DB::table('asientos')->delete();
    avEditar($o, 'fecha', '2024-03-11T10:00', [], 'entrega', $id)->assertSessionHasErrors('cambios');
});

test('una venta con movimientos no queda sin cliente', function () {
    [$cliente] = e17Base();
    $v = avVenta($cliente, [['medio' => 'efectivo', 'importe' => '20000.00']]);
    avEditar($v, 'cliente_id', null)->assertSessionHasErrors('saldo');
    avImporte($v, $v->id, [$v->detalles()->sole()->id => '0'])->assertSessionHasNoErrors();
    expect($v->fresh()->estado)->toBe('pagada');
});
