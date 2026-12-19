<?php

/**
 * P01 — Reorganización de la experiencia técnica: recepción sin precio, tablero único en cuatro
 * sectores ordenado por el compromiso con el cliente, tomar orden, notas, checklist opcional,
 * reparación directa, espera de repuesto con responsable, presupuesto no aceptado, cierre
 * (OK / no reparada) sin entrega automática, entregados del día, patrón y estadísticas.
 *
 * SQLite en memoria; las órdenes se crean y trabajan por las rutas reales.
 */

use App\Models\Falla;
use App\Models\OrdenAsignacion;
use App\Models\OrdenChecklistTecnico;
use App\Models\OrdenCredencialAcceso;
use App\Models\OrdenNota;
use App\Models\OrdenReparacion;
use App\Models\TipoEquipo;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Estadisticas\EstadisticasTaller;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\Requisitos;
use App\Support\Ordenes\SectoresTaller;
use App\Support\Ordenes\TrabajoTecnico;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->tecnico2 = e17Usuario('tecnico', ['name' => 'Técnico Dos']);
});

/** Sectores del tablero único como $u (ids por sector). */
function p01Sectores($u, array $query = []): array
{
    auth()->forgetGuards();
    $res = [];
    test()->actingAs($u)->get(route('panel.tablero', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$res) {
            $p->component('Tablero/Index')->where('vista', 'taller');
            $res = $p->toArray()['props']['sectores'];
        });

    return $res;
}

function p01Ids(array $sector): array
{
    return collect($sector)->pluck('id')->all();
}

function p01Como($u)
{
    auth()->forgetGuards();

    return test()->actingAs($u);
}

/** Orden «A cotizar» (sin precio) recibida por la vendedora. */
function p01SinPrecio(array $cambios = []): OrdenReparacion
{
    return e17Orden(test()->vendedor, array_merge(['precio_modalidad' => 'cotizar'], $cambios));
}

test('1-2: se crea una orden sin precio («A cotizar») destinada a diagnóstico y cotización; elegir la modalidad sigue siendo obligatorio', function () {
    $o = p01SinPrecio();
    expect($o->precio_modalidad)->toBeNull()->and($o->precio_desde)->toBeNull()->and($o->estado)->toBe('recibido')
        ->and(SectoresTaller::etiqueta($o, null))->toBe('Diagnóstico y cotización')
        ->and(SectoresTaller::sector($o->estado, null))->toBe('disponibles');

    // Sin elegir modalidad (ni «A cotizar») sigue rechazándose: no se olvida el precio por descuido.
    [$cliente, $dispositivo] = e17Base();
    p01Como($this->vendedor)->post(route('panel.ordenes.store'), e17Recepcion([
        'cliente_id' => $cliente->id, 'dispositivo_id' => $dispositivo->id, 'tipo_dispositivo' => 'celular', 'estado_encendido' => 'enciende',
        'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado', 'categoria_cliente' => 'minorista',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'), 'falla_declarada' => 'No carga', 'precio_modalidad' => null,
    ]))->assertSessionHasErrors('precio_modalidad');

    // Aparece en «Disponibles para trabajar».
    expect(p01Ids(p01Sectores($this->tecnico)['disponibles']))->toContain($o->id);
});

test('3-5: tomar una orden pendiente la asigna al usuario, registra fecha y hora y la pasa a «En diagnóstico»', function () {
    $o = p01SinPrecio();
    p01Como($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    $o->refresh();
    $a = OrdenAsignacion::where('orden_id', $o->id)->where('accion', 'tomar')->firstOrFail();
    expect($o->tecnico_id)->toBe($this->tecnico->id)->and($o->estado)->toBe('en_diagnostico')
        ->and($a->tecnico_id)->toBe($this->tecnico->id)->and($a->user_id)->toBe($this->tecnico->id)->and($a->created_at)->not->toBeNull()
        ->and($o->toma_at)->not->toBeNull()
        ->and($o->historial()->where('estado_nuevo', 'en_diagnostico')->value('user_id'))->toBe($this->tecnico->id);
});

test('6: dos técnicos no pueden tomar la misma orden; reasignar conserva el historial de responsables', function () {
    $o = p01SinPrecio();
    p01Como($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p01Como($this->tecnico2)->post(route('panel.ordenes.tomar', $o))->assertSessionHasErrors('orden');
    expect(session('errors')->first('orden'))->toContain('Técnico Uno')->and($o->fresh()->tecnico_id)->toBe($this->tecnico->id);
    // Tampoco puede cerrarla ni marcar faltantes quien no la tiene.
    p01Como($this->tecnico2)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'no_reparada', 'trabajo' => 'No tiene arreglo posible'])
        ->assertSessionHasErrors('orden');

    // Reasignación (quien asigna) y su historial.
    p01Como($this->vendedor)->patch(route('panel.ordenes.datos', $o), ['tecnico_id' => $this->tecnico2->id])->assertSessionHasNoErrors();
    expect($o->fresh()->tecnico_id)->toBe($this->tecnico2->id)
        ->and(OrdenAsignacion::where('orden_id', $o->id)->orderBy('id')->pluck('accion')->all())->toBe(['tomar', 'asignar']);
});

test('7: las notas guardan usuario, fecha y hora, en orden cronológico y sin sobrescribirse', function () {
    $o = p01SinPrecio();
    p01Como($this->tecnico)->post(route('panel.ordenes.notas', $o), ['texto' => 'Tiene humedad en el conector'])->assertSessionHasNoErrors();
    $this->travel(5)->minutes();
    p01Como($this->vendedor)->post(route('panel.ordenes.notas', $o), ['texto' => 'El cliente llamó para consultar'])->assertSessionHasNoErrors();
    $notas = OrdenNota::where('orden_id', $o->id)->orderBy('id')->get();
    expect($notas)->toHaveCount(2)
        ->and($notas[0]->user_id)->toBe($this->tecnico->id)->and($notas[1]->user_id)->toBe($this->vendedor->id)
        ->and($notas[1]->created_at->gt($notas[0]->created_at))->toBeTrue()
        ->and(fn () => $notas[0]->update(['texto' => 'otro']))->toThrow(LogicException::class);
});

test('8: el checklist del técnico es opcional: se agregan y marcan comprobaciones y no impide cerrar', function () {
    $o = e17Orden($this->vendedor, ['autorizacion_previa_importe' => '50000', 'autorizacion_previa_detalle' => 'Cambio de pin de carga']);
    p01Como($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p01Como($this->tecnico)->post(route('panel.ordenes.checklist-tecnico.store', $o), ['texto' => 'Probar carga rápida'])->assertSessionHasNoErrors();
    p01Como($this->tecnico)->post(route('panel.ordenes.checklist-tecnico.store', $o), ['texto' => 'Revisar micrófono'])->assertSessionHasNoErrors();
    $item = OrdenChecklistTecnico::where('orden_id', $o->id)->orderBy('id')->firstOrFail();
    p01Como($this->tecnico)->patch(route('panel.ordenes.checklist-tecnico.marcar', [$o, $item->id]), ['hecho' => true])->assertSessionHasNoErrors();
    expect($item->fresh()->hecho)->toBeTrue()->and($item->fresh()->hecho_por)->toBe($this->tecnico->id)->and($item->fresh()->hecho_at)->not->toBeNull();

    // Queda una comprobación sin marcar y la orden se cierra igual.
    p01Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin de carga'])->assertSessionHasNoErrors();
    // P01c: «ORDEN LISTA» con OK la deja lista para retirar.
    expect($o->fresh()->estado)->toBe('listo_para_retirar')
        ->and(fn () => $item->fresh()->delete())->toThrow(LogicException::class);
});

test('9: una reparación directa (autorizada al recibirla) se registra y, al tomarla, queda en reparación', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar', 'autorizacion_previa_importe' => '60000', 'autorizacion_previa_detalle' => 'Cambio de módulo']);
    expect(SectoresTaller::etiqueta($o, null))->toBe('Reparación directa (autorizada)');
    p01Como($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_reparacion')->and($o->fresh()->tecnico_id)->toBe($this->tecnico->id)
        ->and($o->historial()->orderBy('id')->pluck('estado_nuevo')->all())->toBe(['recibido', 'en_diagnostico', 'en_reparacion']);
});

test('10-12: una reparación aceptada espera un repuesto: conserva el responsable; otra en espera se puede tomar y conserva el estado', function () {
    $o = p01SinPrecio();
    e17CotizarYAprobar($o, $this->admin);
    p01Como($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_reparacion'); // aceptada → en proceso al tomarla

    p01Como($this->tecnico)->post(route('panel.ordenes.falta-repuesto', $o), ['material' => 'Módulo original A13', 'nota' => 'Pedido al proveedor'])
        ->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('esperando_repuesto')->and($o->tecnico_id)->toBe($this->tecnico->id)
        ->and(TrabajoTecnico::materialFaltante($o))->toBe('Módulo original A13 — Pedido al proveedor')
        ->and(OrdenNota::where('orden_id', $o->id)->value('texto'))->toContain('Módulo original A13');
    $sectores = p01Sectores($this->tecnico);
    $tarjeta = collect($sectores['espera'])->firstWhere('id', $o->id);
    expect($tarjeta['etiqueta'])->toBe('Autorizada: espera repuesto')->and($tarjeta['tecnico']['id'])->toBe($this->tecnico->id)
        ->and($tarjeta['cotizada'])->toBeFalse()
        ->and($tarjeta['material'])->toContain('Módulo original A13');

    // Retoma cuando consigue el material: vuelve a reparación con el mismo responsable.
    p01Como($this->tecnico)->post(route('panel.ordenes.retomar', $o), ['nota' => 'Llegó el módulo'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_reparacion')->and($o->fresh()->tecnico_id)->toBe($this->tecnico->id);

    // Otra aceptada que quedó esperando repuesto SIN técnico: un técnico la toma y conserva la espera.
    $otra = p01SinPrecio();
    e17CotizarYAprobar($otra, $this->admin);
    FlujoOrden::cambiar($otra, 'esperando_repuesto', TrabajoTecnico::PREFIJO_FALTA.': Batería', $this->admin);
    p01Como($this->tecnico2)->post(route('panel.ordenes.tomar', $otra))->assertSessionHasNoErrors();
    expect($otra->fresh()->estado)->toBe('esperando_repuesto')->and($otra->fresh()->tecnico_id)->toBe($this->tecnico2->id);
});

test('13-14: un presupuesto no aceptado queda en espera y no puede pasar a reparación autorizada', function () {
    $o = p01SinPrecio();
    e17CotizarYAprobar($o, $this->admin, '30000', false);
    $o->refresh();
    expect($o->estado)->toBe('esperando_aprobacion')
        ->and(p01Ids(p01Sectores($this->tecnico)['espera']))->toContain($o->id);
    $tarjeta = collect(p01Sectores($this->tecnico)['espera'])->firstWhere('id', $o->id);
    expect($tarjeta['etiqueta'])->toBe('Presupuesto enviado: espera respuesta del cliente')->and($tarjeta['autorizada'])->toBeFalse()
        ->and($tarjeta['cotizada'])->toBeTrue(); // cuenta en «Cotizados: esperan respuesta del cliente»

    // Tomarla no la pone en reparación.
    p01Como($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('esperando_aprobacion');
    // En pausa deja de contar como cotizada (va con las pausadas).
    p01Como($this->tecnico)->post(route('panel.ordenes.pausar', $o), ['motivo' => 'desbloqueo', 'detalle' => 'Falta el PIN'])->assertSessionHasNoErrors();
    expect(collect(p01Sectores($this->tecnico)['espera'])->firstWhere('id', $o->id)['cotizada'])->toBeFalse();
    p01Como($this->tecnico)->post(route('panel.ordenes.retomar', $o), ['nota' => 'Ya está'])->assertSessionHasNoErrors();
    // Ni cerrar como OK, ni marcar falta de repuesto, ni cambiar el estado a mano.
    // P01c: terminarla como OK devuelve lo que falta (la aprobación del cliente) con su acceso.
    p01Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin'])->assertSessionHasErrors(Requisitos::CLAVE);
    p01Como($this->tecnico)->post(route('panel.ordenes.falta-repuesto', $o), ['material' => 'Pin de carga'])->assertSessionHasErrors('estado');
    p01Como($this->tecnico)->post(route('panel.ordenes.estado', $o), ['estado' => 'en_reparacion'])->assertSessionHasErrors('estado');
    expect($o->fresh()->estado)->toBe('esperando_aprobacion')->and($o->fresh()->reparacion_fin)->toBeNull();
});

test('15 y 17 (P01c): ORDEN LISTA con OK deja la orden lista para retirar (no la entrega); el control de calidad es opcional', function () {
    $o = p01SinPrecio();
    e17CotizarYAprobar($o, $this->admin);
    p01Como($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p01Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin de carga', 'observacion' => 'Probado con cargador original'])
        ->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('listo_para_retirar')->and($o->reparacion_trabajo)->toBe('Cambio de pin de carga')
        ->and($o->reparacion_observaciones)->toBe('Probado con cargador original')
        ->and($o->reparacion_tecnico_id)->toBe($this->tecnico->id)->and($o->reparacion_fin)->not->toBeNull()
        ->and($o->historial()->reorder()->orderByDesc('id')->value('observacion'))->toStartWith(TrabajoTecnico::PREFIJO_OK)
        ->and($o->historial()->reorder()->orderByDesc('id')->value('user_id'))->toBe($this->tecnico->id)
        ->and($o->entrega()->count())->toBe(0)
        ->and(collect(p01Sectores($this->tecnico)['listos'])->firstWhere('id', $o->id)['etiqueta'])->toBe('Listo para retirar');
    // Terminarla dos veces no duplica nada.
    p01Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Otra vez'])->assertSessionHasErrors('orden');
    expect($o->historial()->where('estado_nuevo', 'listo_para_retirar')->count())->toBe(1);

    // Trazabilidad para estadísticas.
    $r = EstadisticasTaller::resumen(now()->subDay(), now()->addDay());
    $fila = collect($r['tecnicos'])->firstWhere('user_id', $this->tecnico->id);
    expect($fila['reparadas'])->toBe(1)->and($fila['tomadas'])->toBe(1)->and($r['totales']['cotizadas'])->toBe(1);
});

test('16: cerrar como no reparada la deja lista para devolver, con el motivo y quién la cerró', function () {
    $o = p01SinPrecio();
    p01Como($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    // P01d: el motivo ya no es obligatorio (si se escribe, queda en el historial).
    p01Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'no_reparada', 'trabajo' => 'Placa en corto, sin repuesto en el mercado'])
        ->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('sin_reparacion')->and($o->historial()->reorder()->orderByDesc('id')->value('observacion'))->toContain('Placa en corto')
        ->and($o->historial()->reorder()->orderByDesc('id')->value('user_id'))->toBe($this->tecnico->id)
        ->and(collect(p01Sectores($this->tecnico)['listos'])->firstWhere('id', $o->id)['etiqueta'])->toBe('No reparada: lista para devolver')
        ->and(EstadisticasTaller::resumen(now()->subDay(), now()->addDay())['totales']['no_reparadas'])->toBe(1);
});

test('18: el sector «Entregados hoy» muestra las entregas del día, con quién y a qué hora; las de ayer no', function () {
    $ayer = p01SinPrecio();
    FlujoOrden::cambiar($ayer, 'cancelado', 'El cliente la retira', $this->admin);
    p01Como($this->vendedor)->post(route('panel.ordenes.entrega', $ayer), ['retirado_por' => 'Laura', 'estado_final' => 'Sin reparar', 'conformidad' => true]);
    expect($ayer->fresh()->estado)->toBe('entregado');
    $this->travel(1)->days();

    $hoy = p01SinPrecio();
    FlujoOrden::cambiar($hoy, 'cancelado', 'El cliente la retira', $this->admin);
    p01Como($this->vendedor)->post(route('panel.ordenes.entrega', $hoy), ['retirado_por' => 'Laura', 'estado_final' => 'Sin reparar', 'conformidad' => true]);
    $entregados = p01Sectores($this->tecnico)['entregados'];
    expect(p01Ids($entregados))->toBe([$hoy->id])->and($entregados[0]['entregada_por'])->toBe('Vera Vendedora')
        ->and($entregados[0]['entregada_a_las'])->toMatch('/^\d{2}:\d{2}$/');
});

test('19: el orden de prioridad es el compromiso con el cliente: vencidas, próximas, en término y sin fecha al final', function () {
    $zona = CuentaCorriente::ZONA;
    $sinFecha = p01SinPrecio();
    $enDosDias = p01SinPrecio(['fecha_estimada' => now($zona)->addDays(2)->format('Y-m-d\TH:i')]);
    $enTresHoras = p01SinPrecio(['fecha_estimada' => now($zona)->addHours(3)->format('Y-m-d\TH:i')]);
    $vencida = p01SinPrecio(['fecha_estimada' => now($zona)->addDay()->format('Y-m-d\TH:i')]);
    $vencida->forceFill(['fecha_pactada' => now()->subHours(5)])->save(); // pactada en el pasado: vencida

    $disponibles = p01Sectores($this->tecnico)['disponibles'];
    expect(p01Ids($disponibles))->toBe([$vencida->id, $enTresHoras->id, $enDosDias->id, $sinFecha->id])
        ->and(collect($disponibles)->pluck('urgencia')->all())->toBe(['vencida', 'proxima', 'en_termino', 'sin_fecha'])
        // No se inventan fechas ni se cambian compromisos.
        ->and($sinFecha->fresh()->fecha_estimada)->toBeNull()->and($sinFecha->fresh()->fecha_pactada)->toBeNull();
});

test('filtros del tablero: sin asignar, a mi cargo, de otros', function () {
    $libre = p01SinPrecio();
    $mia = p01SinPrecio();
    $ajena = p01SinPrecio();
    p01Como($this->tecnico)->post(route('panel.ordenes.tomar', $mia))->assertSessionHasNoErrors();
    p01Como($this->tecnico2)->post(route('panel.ordenes.tomar', $ajena))->assertSessionHasNoErrors();
    $ids = fn (string $f) => collect(p01Sectores($this->tecnico, ['filtro' => $f]))->flatten(1)->pluck('id')->sort()->values()->all();
    expect($ids('sin_asignar'))->toBe([$libre->id])->and($ids('mias'))->toBe([$mia->id])->and($ids('otros'))->toBe([$ajena->id])
        ->and($ids('todas'))->toBe(collect([$libre->id, $mia->id, $ajena->id])->sort()->values()->all());
});

test('el patrón y el PIN los ve el técnico sin pedir contraseña (queda registrado); no salen en el comprobante', function () {
    $o = e17Orden($this->vendedor, ['desbloqueo' => 'patron', 'credencial_valor' => '1-5-9-6', 'credencial_consentimiento' => true]);
    p01Como($this->tecnico)->postJson(route('panel.ordenes.credencial.ver', $o))->assertOk()->assertJsonPath('credencial_valor', '1-5-9-6');
    expect($o->credencial()->first()->valor)->toBe('1-5-9-6')
        ->and(OrdenCredencialAcceso::where('orden_id', $o->id)->where('accion', 'ver')->where('user_id', $this->tecnico->id)->exists())->toBeTrue();
    $comprobante = p01Como($this->vendedor)->get(route('panel.ordenes.comprobante', [$o, 'recepcion']))->getContent();
    expect($comprobante)->not->toContain('1-5-9-6');

    $pin = e17Orden($this->vendedor, ['desbloqueo' => 'pin', 'credencial_valor' => '482915', 'credencial_consentimiento' => true]);
    p01Como($this->tecnico)->postJson(route('panel.ordenes.credencial.ver', $pin))->assertOk()->assertJsonPath('credencial_valor', '482915');
    expect(p01Como($this->vendedor)->get(route('panel.ordenes.comprobante', [$pin, 'recepcion']))->getContent())->not->toContain('482915');

    // El técnico puede registrar un patrón o un PIN.
    $sin = p01SinPrecio();
    p01Como($this->tecnico)->post(route('panel.ordenes.credencial.store', $sin), ['metodo' => 'patron', 'credencial_valor' => '2-5-8-9', 'credencial_consentimiento' => true])
        ->assertSessionHasNoErrors();
    p01Como($this->tecnico)->post(route('panel.ordenes.credencial.store', $sin), ['metodo' => 'pin', 'credencial_valor' => '1234', 'credencial_consentimiento' => true])
        ->assertSessionHasNoErrors();
    expect($sin->credencial()->first()->valor)->toBe('1234');
});

test('modelo a confirmar: se recibe sin el modelo exacto, sin pedir alta en el catálogo, y se confirma después', function () {
    [$cliente] = e17Base();
    p01Como($this->vendedor)->post(route('panel.ordenes.store'), e17Recepcion([
        'cliente_id' => $cliente->id, 'tipo_dispositivo' => 'celular', 'modelo_a_confirmar' => true, 'estado_encendido' => 'no_enciende',
        'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado', 'categoria_cliente' => 'minorista',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'), 'falla_declarada' => 'No enciende', 'precio_modalidad' => 'cotizar',
    ]))->assertSessionHasNoErrors();
    $o = OrdenReparacion::latest('id')->firstOrFail();
    expect($o->equipo_no_catalogado)->toBe(OrdenReparacion::MODELO_A_CONFIRMAR)->and($o->solicitud_catalogo)->toBe(OrdenReparacion::SOLICITUD_A_CONFIRMAR)
        ->and(OrdenReparacion::where('solicitud_catalogo', 'pendiente')->count())->toBe(0);
    p01Como($this->tecnico)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.p01.modelo_a_confirmar', true)->where('orden.p01.etiqueta', 'Diagnóstico y cotización'));
});

test('la falla «Cambio de FPC» está en el catálogo de celulares', function () {
    $tipo = TipoEquipo::where('clave', 'celular')->firstOrFail();
    expect(Falla::where('tipo_equipo_id', $tipo->id)->where('nombre', 'Cambio de FPC')->count())->toBe(1);
});

test('la ficha ofrece las acciones del técnico según el estado y la autorización', function () {
    $o = p01SinPrecio();
    p01Como($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p01Como($this->tecnico)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.p01.puede_cerrar_ok', false) // sin autorización del cliente
            ->where('orden.p01.puede_cerrar_no', true)->where('orden.p01.puede_falta_repuesto', false)->where('orden.p01.checklist_disponible', true));
});

test('estadísticas: solo quien supervisa consulta la estructura del taller', function () {
    p01Como($this->tecnico)->getJson(route('panel.taller.estadisticas'))->assertForbidden();
    p01Como($this->admin)->getJson(route('panel.taller.estadisticas'))->assertOk()->assertJsonStructure(['desde', 'hasta', 'totales' => EstadisticasTaller::INDICADORES, 'tecnicos']);
});
