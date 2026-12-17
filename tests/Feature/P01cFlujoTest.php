<?php

/**
 * P01c — Supremacía del programador, simplificación y flujo operativo del taller.
 *
 * - Recepción mínima (cliente, equipo, falla, cómo se dañó; precio opcional).
 * - Tomar abre la orden (redirección a la ficha), con asignación, reloj y estado.
 * - Diagnóstico y precio en un paso: el texto es también la descripción del presupuesto.
 * - «REPARACIÓN APROBADA»: un solo mecanismo (Cotizaciones::decidir), con su registro.
 * - «ORDEN LISTA»: repuestos con descuento de stock, trabajo realizado, OK directo a
 *   «Listo para retirar» y control de calidad opcional; «No reparado» con motivo.
 * - Acciones bloqueadas: todos los faltantes juntos, cada uno con su acceso; nada se aplica.
 * - Nombre del equipo sin la marca repetida («TCL 40 SE», no «TCL TCL 40 SE»).
 *
 * SQLite en memoria; todo por las rutas reales y con una cuenta de programador real (sin vista previa).
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\OrdenControlCalidad;
use App\Models\OrdenReparacion;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Ordenes\Requisitos;
use App\Support\Ordenes\TrabajoTecnico;
use App\Support\Ordenes\VerificacionEquipo;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
});

function p01cComo($u)
{
    auth()->forgetGuards();

    return test()->actingAs($u);
}

function p01cArticulo(int $stock = 5): ArticuloInventario
{
    return ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => $stock, 'activo' => true, 'calidad' => 'OLED']);
}

/** Requisitos devueltos en la sesión (decodificados). */
function p01cRequisitos(): array
{
    $texto = session('errors')?->getBag('default')->first(Requisitos::CLAVE);

    return $texto ? json_decode($texto, true) : [];
}

/** Recepción mínima: lo visible del formulario P01c (sin encendido, elementos, acceso ni tipo). */
function p01cRecepcion(array $cambios = []): array
{
    [$cliente, $dispositivo] = e17Base();

    return array_merge([
        'cliente_id' => $cliente->id, 'dispositivo_id' => $dispositivo->id,
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subMinutes(5)->format('Y-m-d\TH:i'),
        'falla_declarada' => 'No carga', 'como_se_dano' => 'Caída', 'precio_modalidad' => 'cotizar',
    ], $cambios);
}

test('recepción mínima: alcanza con cliente, equipo, falla y cómo se dañó; lo demás toma sus valores de siempre', function () {
    p01cComo($this->programador)->post(route('panel.ordenes.store'), p01cRecepcion())->assertSessionHasNoErrors();
    $o = OrdenReparacion::query()->latest('id')->firstOrFail();
    expect($o->estado_encendido)->toBe('no_probado')
        ->and($o->desbloqueo)->toBe('no_informado')
        ->and($o->tipo_dispositivo)->toBe('celular')
        ->and([$o->porta_sim, $o->chip_memoria, $o->funda])->toBe([null, null, null])
        ->and($o->precio_modalidad)->toBeNull();
});

test('recorrido completo con el programador: recibir, tomar, diagnóstico y precio, aprobar, ORDEN LISTA con repuesto, entregar', function () {
    $articulo = p01cArticulo(5);
    p01cComo($this->programador)->post(route('panel.ordenes.store'), p01cRecepcion())->assertSessionHasNoErrors();
    $o = OrdenReparacion::query()->latest('id')->firstOrFail();

    // Tomar: abre la ficha, registra la asignación, el reloj y el estado.
    p01cComo($this->programador)->post(route('panel.ordenes.tomar', $o))->assertRedirect(route('panel.ordenes.show', $o));
    $o->refresh();
    expect($o->tecnico_id)->toBe($this->programador->id)->and($o->toma_at)->not->toBeNull()->and($o->estado)->toBe('en_diagnostico');
    p01cComo($this->programador)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.p01.autorizada', false)->where('orden.p01.equipo_verificado', false));

    // Diagnóstico y precio en un paso (confirma el equipo): presupuesto pendiente de aprobación.
    p01cComo($this->programador)->post(route('panel.ordenes.diagnostico-precio', $o), [
        'diagnostico' => 'Pin de carga roto: cambio del pin', 'precio' => '30.000', 'confirmar_equipo' => true,
    ])->assertSessionHasNoErrors();
    $o->refresh();
    $c = $o->cotizaciones()->sole();
    expect($o->diagnosticos()->count())->toBe(1)
        ->and($c->estado)->toBe('pendiente')
        ->and($c->detalles()->sole()->descripcion)->toBe('Pin de carga roto: cambio del pin')
        ->and((float) $c->getRawOriginal('total'))->toBe(30000.0)
        ->and($o->estado)->toBe('esperando_aprobacion')
        ->and(VerificacionEquipo::verificado($o))->toBeTrue();

    // Guardar de nuevo lo mismo no duplica nada.
    p01cComo($this->programador)->post(route('panel.ordenes.diagnostico-precio', $o), ['diagnostico' => 'Pin de carga roto: cambio del pin', 'precio' => '30000'])
        ->assertSessionHasNoErrors();
    expect($o->diagnosticos()->count())->toBe(1)->and($o->cotizaciones()->count())->toBe(1);

    // REPARACIÓN APROBADA: registro de autorización (usuario, fecha, medio, importe) y cargo en cuenta.
    p01cComo($this->programador)->post(route('panel.ordenes.aprobar', $o), ['medio' => 'whatsapp'])->assertSessionHasNoErrors();
    $c->refresh();
    $o->refresh();
    expect($c->estado)->toBe('aprobada')
        ->and($c->autorizacion->user_id)->toBe($this->programador->id)
        ->and($c->autorizacion->medio)->toBe('whatsapp')
        ->and($c->cargo_movimiento_id)->not->toBeNull()
        ->and($o->estado)->toBe('en_reparacion');
    // Aprobar dos veces no agrega otro registro.
    p01cComo($this->programador)->post(route('panel.ordenes.aprobar', $o))->assertSessionHasNoErrors();
    expect($o->cotizaciones()->count())->toBe(1);

    // ORDEN LISTA: repuesto del inventario (2 unidades), trabajo, OK y sin control de calidad.
    p01cComo($this->programador)->post(route('panel.ordenes.cerrar', $o), [
        'resultado' => 'ok', 'trabajo' => 'Cambio de pin de carga',
        'repuestos' => [['articulo_inventario_id' => $articulo->id, 'cantidad' => 2]],
    ])->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('listo_para_retirar')
        ->and($o->reparacion_trabajo)->toBe('Cambio de pin de carga')
        ->and($articulo->fresh()->stock)->toBe(3)
        ->and($o->repuestos()->sole()->cantidad)->toBe(2)
        ->and(InventarioMovimiento::query()->where('tipo', 'uso_reparacion')->where('origen_id', $o->repuestos()->sole()->id)->count())->toBe(1)
        ->and($o->historial()->where('estado_nuevo', 'en_control_calidad')->exists())->toBeFalse();

    // Un segundo envío (doble toque) no descuenta otra vez.
    p01cComo($this->programador)->post(route('panel.ordenes.cerrar', $o), [
        'resultado' => 'ok', 'trabajo' => 'Cambio de pin de carga', 'repuestos' => [['articulo_inventario_id' => $articulo->id, 'cantidad' => 2]],
    ])->assertSessionHasErrors('orden');
    expect($articulo->fresh()->stock)->toBe(3)->and($o->repuestos()->count())->toBe(1);

    // Entrega directa desde «Listo para retirar».
    p01cComo($this->programador)->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'estado_final' => 'Reparado', 'conformidad' => true])
        ->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('entregado')
        ->and($o->historial()->pluck('estado_nuevo')->all())->toContain('en_diagnostico', 'esperando_aprobacion', 'en_reparacion', 'listo_para_retirar', 'entregado')
        ->and($o->historial()->where('estado_nuevo', 'listo_para_retirar')->value('observacion'))->toStartWith(TrabajoTecnico::PREFIJO_OK);
});

test('ORDEN LISTA con control de calidad opcional: queda registrado y la orden igual queda lista para retirar', function () {
    $o = e17Orden($this->vendedor, ['autorizacion_previa_importe' => '50000', 'autorizacion_previa_detalle' => 'Cambio de pin']);
    p01cComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_reparacion');
    // Un control con observaciones tampoco frena la orden.
    p01cComo($this->tecnico)->post(route('panel.ordenes.cerrar', $o), [
        'resultado' => 'ok', 'trabajo' => 'Cambio de pin',
        'control' => ['audio' => ['resultado' => 'no_verificado', 'observacion' => 'Parlante bajo']] + collect(config('taller.control_calidad'))
            ->except('audio')->map(fn () => ['resultado' => 'verificado'])->all(),
        'control_observaciones' => 'El parlante suena bajo: avisar al cliente',
    ])->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('listo_para_retirar')
        ->and($o->historial()->pluck('estado_nuevo')->all())->toContain('en_control_calidad', 'listo_para_retirar')
        ->and(OrdenControlCalidad::query()->where('orden_id', $o->id)->value('resultado'))->toBe('rechazado');
});

test('NO REPARADO: motivo opcional; si se escribe, la orden queda sin reparación con el motivo', function () {
    // P01d: sin motivo también se cierra (queda quién y cuándo).
    $sin = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p01cComo($this->tecnico)->post(route('panel.ordenes.tomar', $sin))->assertSessionHasNoErrors();
    p01cComo($this->tecnico)->post(route('panel.ordenes.cerrar', $sin), ['resultado' => 'no_reparada'])->assertSessionHasNoErrors();
    expect($sin->fresh()->estado)->toBe('sin_reparacion')
        ->and($sin->historial()->reorder()->orderByDesc('id')->value('observacion'))->toBe(TrabajoTecnico::PREFIJO_NO_REPARADA);

    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p01cComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p01cComo($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'no_reparada', 'observacion' => 'Placa en corto, no hay repuesto'])
        ->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('sin_reparacion')
        ->and($o->historial()->reorder()->orderByDesc('id')->value('observacion'))->toContain('Placa en corto');
});

test('acciones bloqueadas: se informan todos los faltantes juntos, cada uno con su acceso, y no se aplica nada', function () {
    $articulo = p01cArticulo(1);
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p01cComo($this->programador)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();

    // Aprobar sin precio → al precio.
    p01cComo($this->programador)->post(route('panel.ordenes.aprobar', $o))->assertSessionHasErrors(Requisitos::CLAVE);
    $r = p01cRequisitos();
    expect($r['accion'])->toBe('aprobar la reparación')->and($r['faltan'][0]['ancla'])->toBe('diagnostico-precio');

    // ORDEN LISTA sin trabajo, sin aprobación y con un repuesto sin stock: los tres juntos.
    p01cComo($this->programador)->post(route('panel.ordenes.cerrar', $o), [
        'resultado' => 'ok', 'trabajo' => '', 'repuestos' => [['articulo_inventario_id' => $articulo->id, 'cantidad' => 3]],
    ])->assertSessionHasErrors(Requisitos::CLAVE);
    $faltan = collect(p01cRequisitos()['faltan']);
    expect($faltan)->toHaveCount(3)
        ->and($faltan->pluck('ancla')->filter()->values()->all())->toBe(['orden-lista-trabajo', 'autorizacion'])
        ->and($faltan->firstWhere('url', '!=', null)['url'])->toBe(route('panel.inventario.edit', $articulo->id))
        ->and($faltan->firstWhere('url', '!=', null)['texto'])->toContain('Stock insuficiente');
    // Nada se aplicó: ni stock, ni repuestos, ni estado.
    expect($articulo->fresh()->stock)->toBe(1)->and($o->repuestos()->count())->toBe(0)->and($o->fresh()->estado)->toBe('en_diagnostico');

    // Diagnóstico sin texto → al campo.
    p01cComo($this->programador)->post(route('panel.ordenes.diagnostico-precio', $o), ['diagnostico' => '', 'precio' => '1000'])
        ->assertSessionHasErrors(Requisitos::CLAVE);
    expect(p01cRequisitos()['faltan'][0]['ancla'])->toBe('diagnostico-precio');
});

test('con precio fijo al recibir, REPARACIÓN APROBADA no pide otra cotización: la arma con ese precio y la aprueba', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '45000']);
    p01cComo($this->programador)->get(route('panel.ordenes.show', $o))
        ->assertInertia(fn (Assert $p) => $p->where('orden.p01.precio_fijo', '45000.00'));
    p01cComo($this->vendedor)->post(route('panel.ordenes.aprobar', $o), ['medio' => 'presencial'])->assertSessionHasNoErrors();
    $c = $o->cotizaciones()->sole();
    expect($c->estado)->toBe('aprobada')
        ->and((float) $c->getRawOriginal('total'))->toBe(45000.0)
        ->and($c->autorizacion->user_id)->toBe($this->vendedor->id);
});

test('el técnico carga el diagnóstico y el precio, y registra la aprobación del cliente (diciembre de 2026)', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p01cComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p01cComo($this->tecnico)->post(route('panel.ordenes.diagnostico-precio', $o), ['diagnostico' => 'Batería inflada', 'precio' => '20000'])
        ->assertSessionHasNoErrors();
    expect($o->diagnosticos()->sole()->diagnostico)->toBe('Batería inflada')->and((float) $o->cotizaciones()->sole()->getRawOriginal('total'))->toBe(20000.0);
    p01cComo($this->tecnico)->post(route('panel.ordenes.aprobar', $o), ['medio' => 'telefono'])->assertSessionHasNoErrors();
    expect($o->cotizaciones()->sole()->estado)->toBe('aprobada');

    // El asistente sigue sin cotizar ni aprobar.
    $asistente = e17Usuario('asistente');
    $otra = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p01cComo($asistente)->post(route('panel.ordenes.diagnostico-precio', $otra), ['diagnostico' => 'Batería inflada', 'precio' => '20000']);
    p01cComo($asistente)->post(route('panel.ordenes.aprobar', $otra))->assertForbidden();
    expect($otra->cotizaciones()->count())->toBe(0);
});

test('el programador trabaja cualquier orden, aunque la tenga otro técnico', function () {
    $o = e17Orden($this->vendedor, ['autorizacion_previa_importe' => '50000', 'autorizacion_previa_detalle' => 'Cambio de pin']);
    p01cComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p01cComo($this->programador)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar');
});

test('el nombre del equipo no repite la marca cuando el modelo ya la incluye', function () {
    $d = Dispositivo::create(['marca_id' => Marca::obtenerOCrear('TCL')->id, 'modelo' => 'TCL 40 SE', 'clave' => Dispositivo::claveDe('TCL', 'TCL 40 SE')]);
    $o = e17Orden($this->vendedor, ['dispositivo_id' => $d->id, 'precio_modalidad' => 'cotizar']);
    expect($o->nombreEquipo())->toBe('TCL 40 SE')->and($o->fresh()->nombreEquipoActual())->toBe('TCL 40 SE');
    p01cComo($this->programador)->get(route('panel.tablero'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('sectores.disponibles.0.equipo', 'TCL 40 SE'));
});
