<?php

/**
 * P01d — Corrección del flujo operativo y simplificación definitiva.
 *
 * - Motivos opcionales: liberar, cambiar responsable, estados, excepción, sin reparación,
 *   no reparada, devoluciones y solicitudes. El registro automático (usuario y fecha) sigue.
 * - El Admin programador libera cualquier orden (sin vista previa de rol).
 * - Precio = aceptación: con precio fijo al recibir no hay segunda autorización; al terminar se
 *   registra una sola vez el presupuesto aprobado (cargo) y la entrega no duplica pagos.
 *   Un presupuesto rechazado o abierto anula esa aceptación.
 * - «Otro» con «Detallar trabajo a realizar»: es la descripción principal del trabajo.
 * - Patrón visible sin contraseña (con registro); PIN y contraseña siguen protegidos.
 *
 * SQLite en memoria; todo por las rutas reales y con una cuenta de programador real (sin vista previa).
 */

use App\Models\ClienteMovimiento;
use App\Models\OrdenAsignacion;
use App\Models\OrdenCotizacion;
use App\Models\OrdenCredencialAcceso;
use App\Models\OrdenEntrega;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\OrdenSolicitud;
use App\Models\TipoTrabajo;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Ordenes\FlujoOrden;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->tecnico2 = e17Usuario('tecnico', ['name' => 'Técnico Dos']);
});

function p01dComo($u)
{
    auth()->forgetGuards();

    return test()->actingAs($u);
}

function p01dOtro(): TipoTrabajo
{
    return TipoTrabajo::query()->firstOrCreate(['nombre' => 'Otro'], ['activo' => true, 'orden' => 990]);
}

test('motivos opcionales: liberar, excepción, sin reparación y solicitudes no se bloquean sin motivo (queda el registro)', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p01dComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();

    // Un técnico no libera la orden de otro; el programador sí, sin motivo.
    p01dComo($this->tecnico2)->post(route('panel.ordenes.liberar', $o))->assertSessionHasErrors('orden');
    p01dComo($this->programador)->post(route('panel.ordenes.liberar', $o))->assertSessionHasNoErrors();
    $a = OrdenAsignacion::query()->where('orden_id', $o->id)->where('accion', 'liberar')->latest('id')->firstOrFail();
    expect($o->fresh()->tecnico_id)->toBeNull()->and($a->user_id)->toBe($this->programador->id)
        ->and($a->tecnico_anterior_id)->toBe($this->tecnico->id)->and($a->motivo)->toBeNull();

    // Cambiar de responsable sin motivo.
    p01dComo($this->programador)->patch(route('panel.ordenes.datos', $o), ['tecnico_id' => $this->tecnico2->id])->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico2->id);

    // Excepción administrativa sin justificación: queda marcada con usuario y fecha.
    p01dComo($this->programador)->post(route('panel.ordenes.estado', $o), ['estado' => 'cancelado', 'excepcion' => true])->assertSessionHasNoErrors();
    $h = $o->historial()->reorder()->orderByDesc('id')->firstOrFail();
    expect($o->fresh()->estado)->toBe('cancelado')->and($h->excepcion)->toBeTrue()->and($h->user_id)->toBe($this->programador->id);

    // Sin reparación sin motivo.
    $s = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p01dComo($this->programador)->post(route('panel.ordenes.tomar', $s))->assertSessionHasNoErrors();
    p01dComo($this->programador)->post(route('panel.ordenes.sin-reparacion', $s))->assertSessionHasNoErrors();
    expect($s->fresh()->estado)->toBe('sin_reparacion');

    // Pedir un cambio de pacto sin motivo.
    $p = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p01dComo($this->tecnico)->post(route('panel.ordenes.solicitudes.store', $p), ['tipo' => 'prioridad', 'valor' => 'urgente'])->assertSessionHasNoErrors();
    expect(OrdenSolicitud::query()->where('orden_id', $p->id)->count())->toBe(1);
});

test('precio = aceptación: sin botón de aprobación; al tomarla va a reparación y al terminar se registra un solo presupuesto aprobado', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '45000']);
    expect(FlujoOrden::tieneAutorizacion($o))->toBeTrue();

    p01dComo($this->programador)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_reparacion');
    p01dComo($this->programador)->get(route('panel.ordenes.show', $o))
        ->assertInertia(fn (Assert $p) => $p->where('orden.p01.autorizada', true)->where('orden.p01.puede_cerrar_ok', true)->where('orden.p01.precio_fijo', '45000.00'));

    p01dComo($this->programador)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin de carga'])->assertSessionHasNoErrors();
    $o->refresh();
    $cot = OrdenCotizacion::query()->where('orden_id', $o->id)->sole();
    expect($o->estado)->toBe('listo_para_retirar')->and($cot->estado)->toBe('aprobada')->and($cot->total)->toBe('45000.00')
        ->and(ClienteMovimiento::query()->where('tipo', 'cargo')->count())->toBe(1)
        ->and(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('45000.00');

    // Volver a terminar no duplica nada.
    p01dComo($this->programador)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin de carga'])->assertSessionHasErrors('orden');
    expect(OrdenCotizacion::query()->where('orden_id', $o->id)->count())->toBe(1);

    // Entrega con el pago: un solo pago, un solo cargo, saldo cero.
    p01dComo($this->programador)->post(route('panel.ordenes.entrega', $o), [
        'retirado_por' => 'Laura', 'estado_final' => 'Reparado', 'conformidad' => true, 'pagos' => [['importe' => '45000', 'medio' => 'efectivo']],
    ])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('entregado')
        ->and(OrdenPago::query()->where('orden_id', $o->id)->count())->toBe(1)
        ->and(ClienteMovimiento::query()->where('tipo', 'cargo')->count())->toBe(1)
        ->and(OrdenEntrega::query()->where('orden_id', $o->id)->sole()->saldo_pendiente)->toBe('0.00');
});

test('sin precio se cotiza y espera la aceptación; un presupuesto rechazado bloquea la reparación', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p01dComo($this->programador)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_diagnostico')->and(FlujoOrden::tieneAutorizacion($o))->toBeFalse();

    p01dComo($this->programador)->post(route('panel.ordenes.diagnostico-precio', $o), ['diagnostico' => 'Pin de carga dañado', 'precio' => '30.000', 'confirmar_equipo' => true])
        ->assertSessionHasNoErrors();
    $c = OrdenCotizacion::query()->where('orden_id', $o->id)->sole();
    expect($c->estado)->toBe('pendiente')->and(FlujoOrden::tieneAutorizacion($o->fresh()))->toBeFalse();

    p01dComo($this->programador)->post(route('panel.ordenes.aprobar', $o))->assertSessionHasNoErrors();
    expect($c->fresh()->estado)->toBe('aprobada')->and(FlujoOrden::tieneAutorizacion($o->fresh()))->toBeTrue()
        ->and(OrdenCotizacion::query()->where('orden_id', $o->id)->count())->toBe(1);

    // Precio fijo con un presupuesto nuevo rechazado: ya no cuenta como aceptado.
    $r = e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '20000']);
    p01dComo($this->programador)->post(route('panel.ordenes.diagnostico-precio', $r), ['diagnostico' => 'Además, placa', 'precio' => '90000', 'confirmar_equipo' => true])
        ->assertSessionHasNoErrors();
    expect(FlujoOrden::tieneAutorizacion($r->fresh()))->toBeFalse();
    $nueva = OrdenCotizacion::query()->where('orden_id', $r->id)->latest('id')->firstOrFail();
    p01dComo($this->programador)->post(route('panel.ordenes.cotizaciones.decidir', [$r, $nueva]), [
        'decision' => 'rechazada', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'presencial',
    ])->assertSessionHasNoErrors();
    expect(FlujoOrden::tieneAutorizacion($r->fresh()))->toBeFalse()->and($nueva->fresh()->estado)->toBe('rechazada');
});

test('«Otro» con «Detallar trabajo a realizar»: el texto es la descripción principal y no se pierde al editar los tipos', function () {
    $otro = p01dOtro();
    p01dComo($this->programador)->post(route('panel.ordenes.store'), e17Recepcion([
        'cliente_id' => e17Base()[0]->id, 'dispositivo_id' => e17Base()[1]->id, 'tipo_dispositivo' => 'celular',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subMinutes(5)->format('Y-m-d\TH:i'), 'falla_declarada' => 'No da imagen',
        'tipos_trabajo' => [$otro->id], 'tipos_detalle' => [$otro->id => 'Cambio de FPC'], 'precio_modalidad' => 'fijo', 'precio_desde' => '38000',
    ]))->assertSessionHasNoErrors();
    $o = OrdenReparacion::query()->latest('id')->firstOrFail();
    expect($o->trabajoDetallado())->toBe('Cambio de FPC')
        ->and($o->tiposTrabajo->first()->nombreConDetalle($o->tiposTrabajo->first()->pivot->detalle))->toBe('Cambio de FPC');

    p01dComo($this->programador)->get(route('panel.ordenes.show', $o))->assertInertia(fn (Assert $p) => $p
        ->where('orden.p01.trabajo_detallado', 'Cambio de FPC')
        ->where('orden.tipos_trabajo_asignados.0.clave', 'otro')
        ->where('opciones.tipos_trabajo', fn ($l) => collect($l)->firstWhere('valor', (string) $otro->id)['detalle'] === 'otro'));

    // Editar los tipos en la ficha conserva (o cambia) el detalle.
    p01dComo($this->programador)->put(route('panel.ordenes.tipos', $o), ['tipos_trabajo' => [$otro->id]])->assertSessionHasNoErrors();
    expect($o->fresh()->trabajoDetallado())->toBe('Cambio de FPC');
    p01dComo($this->programador)->put(route('panel.ordenes.tipos', $o), ['tipos_trabajo' => [$otro->id], 'tipos_detalle' => [$otro->id => 'Cambio de FPC de pantalla']])
        ->assertSessionHasNoErrors();
    expect($o->fresh()->trabajoDetallado())->toBe('Cambio de FPC de pantalla');

    // Al terminar (precio fijo aceptado) el presupuesto lleva ese texto: no se escribió otra vez.
    p01dComo($this->programador)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p01dComo($this->programador)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de FPC de pantalla'])->assertSessionHasNoErrors();
    expect(OrdenCotizacion::query()->where('orden_id', $o->id)->sole()->detalles()->sole()->descripcion)->toBe('Cambio de FPC de pantalla');
});

test('patrón y PIN visibles sin contraseña para quien ve la orden, y cada acceso registrado', function () {
    $o = e17Orden($this->vendedor, ['desbloqueo' => 'patron', 'credencial_valor' => '1-5-9-6', 'credencial_consentimiento' => true]);
    p01dComo($this->tecnico)->postJson(route('panel.ordenes.credencial.ver', $o))->assertOk()->assertJsonPath('credencial_valor', '1-5-9-6');
    expect(OrdenCredencialAcceso::query()->where('orden_id', $o->id)->where('accion', 'ver')->where('user_id', $this->tecnico->id)->count())->toBe(1);

    $pin = e17Orden($this->vendedor, ['desbloqueo' => 'pin', 'credencial_valor' => '482915', 'credencial_consentimiento' => true]);
    foreach ([$this->tecnico, $this->vendedor, $this->programador] as $quien) {
        p01dComo($quien)->postJson(route('panel.ordenes.credencial.ver', $pin))->assertOk()->assertJsonPath('credencial_valor', '482915');
    }
    expect(OrdenCredencialAcceso::query()->where('orden_id', $pin->id)->where('accion', 'ver')->count())->toBe(3);
});

test('devolver repuesto o dinero no exige motivo', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '10000']);
    p01dComo($this->programador)->post(route('panel.ordenes.pagos', $o), ['tipo' => 'sena', 'importe' => '5000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    p01dComo($this->programador)->post(route('panel.ordenes.devolucion', $o), ['importe' => '1000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    expect(CuentaCorriente::totalesDeOrigen($o)['pagado'])->toBe('4000.00');
});
