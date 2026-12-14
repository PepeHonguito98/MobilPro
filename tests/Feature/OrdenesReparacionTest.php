<?php

/**
 * Etapa 12 — Órdenes de reparación: numeración, recepción, estados, cotizaciones,
 * repuestos (stock), control de calidad, pagos (cuenta corriente) y entrega.
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\Dispositivo;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\OrdenControlCalidad;
use App\Models\OrdenCotizacion;
use App\Models\OrdenEstadoHistorial;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Inventario\Stock;
use App\Support\Numerador;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $marca = Marca::obtenerOCrear('Samsung');
    $this->dispositivo = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy A13', 'clave' => Dispositivo::claveDe('Samsung', 'Galaxy A13')]);
});

/** PNG de 1×1 (las pruebas no dependen de la extensión GD). */
const OP_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

function opDatosOrden(array $cambios = []): array
{
    return e17Recepcion(array_merge([
        'cliente_id' => test()->cliente->id,
        'dispositivo_id' => test()->dispositivo->id,
        'tipo_dispositivo' => 'celular',
        'color' => 'Negro',
        'imei1' => '356938035643809',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'si', 'funda' => 'no',
        'desbloqueo' => 'no_informado',
        'categoria_cliente' => 'minorista', // etapa 16B: obligatoria
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'),
        'falla_declarada' => 'No carga',
        'checklist' => [['item' => 'enciende', 'resultado' => 'funciona'], ['item' => 'pin_carga', 'resultado' => 'falla', 'observacion' => 'flojo']],
        'accesorios' => [['nombre' => 'Funda', 'cantidad' => 1], ['nombre' => '   ']],
    ], $cambios));
}

function opCrearOrden(array $cambios = []): OrdenReparacion
{
    test()->actingAs(test()->user)->post(route('panel.ordenes.store'), opDatosOrden($cambios))->assertSessionHasNoErrors();

    return OrdenReparacion::latest('id')->firstOrFail();
}

function opEstado(OrdenReparacion $o, string $estado, array $extra = [])
{
    return test()->actingAs(test()->user)->post(route('panel.ordenes.estado', $o), ['estado' => $estado] + $extra);
}

function opCotizar(OrdenReparacion $o, string $precio = '30000', array $extra = []): OrdenCotizacion
{
    test()->actingAs(test()->user)->post(route('panel.ordenes.cotizaciones.store', $o), $extra + [
        'lineas' => [['tipo' => 'repuesto', 'descripcion' => 'Pin de carga', 'cantidad' => '1', 'precio_unitario' => $precio]],
        'descuento' => '0', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasNoErrors();
    // Correcciones funcionales: para cotizar, el técnico verifica el equipo y diagnostica.
    test()->actingAs(test()->user)->post(route('panel.ordenes.equipo.confirmar', $o))->assertSessionHasNoErrors();
    if (! $o->diagnosticos()->exists()) {
        test()->actingAs(test()->user)->post(route('panel.ordenes.diagnostico', $o), ['diagnostico' => 'Pin de carga dañado'])->assertSessionHasNoErrors();
    }

    return $o->cotizaciones()->firstOrFail();
}

function opDecidir(OrdenReparacion $o, OrdenCotizacion $c, string $decision = 'aprobada', array $extra = [])
{
    return test()->actingAs(test()->user)->post(route('panel.ordenes.cotizaciones.decidir', [$o, $c]), $extra + [
        'decision' => $decision, 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'whatsapp',
    ]);
}

function opArticulo(int $stock = 5, array $extra = []): ArticuloInventario
{
    return ArticuloInventario::create($extra + ['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => $stock, 'activo' => true, 'calidad' => 'OLED']);
}

/** Lleva una orden recién creada hasta «en reparación» con cotización aprobada. */
function opHastaReparacion(OrdenReparacion $o): OrdenCotizacion
{
    opEstado($o, 'en_diagnostico')->assertSessionHasNoErrors();
    $c = opCotizar($o);
    opDecidir($o, $c)->assertSessionHasNoErrors();
    opEstado($o, 'en_reparacion')->assertSessionHasNoErrors();

    return $c->fresh();
}

// --- Numeración y recepción --------------------------------------------------------------

test('la numeración es OR-F-000001 correlativa, sin año, y no reutiliza números', function () {
    $a = opCrearOrden();
    $b = opCrearOrden();
    expect($a->numero)->toBe('OR-F-000001')->and($b->numero)->toBe('OR-F-000002');

    // Cada serie (OR-F, OR-M, VT) tiene su propio contador.
    expect(Numerador::siguiente(Numerador::ORDEN_MINORISTA))->toBe('OR-F-000003')
        ->and(Numerador::siguiente(Numerador::ORDEN_MAYORISTA))->toBe('OR-M-000001')
        ->and(Numerador::siguiente(Numerador::VENTA))->toBe('VT-000001');
});

test('la recepción guarda cliente, equipo del catálogo, checklist completo, accesorios, historial y fotos de datos', function () {
    $o = opCrearOrden();

    expect($o->estado)->toBe('recibido')
        ->and($o->dispositivo_id)->toBe($this->dispositivo->id)
        ->and($o->recibido_por)->toBe($this->user->id)
        ->and($o->checklist()->count())->toBe(count(config('taller.checklist')))
        ->and($o->checklist()->where('item', 'pin_carga')->value('resultado'))->toBe('falla')
        ->and($o->checklist()->where('item', 'camaras')->value('resultado'))->toBe('no_probado')
        ->and($o->accesorios()->pluck('nombre')->all())->toBe(['Funda'])
        ->and($o->historial()->count())->toBe(1)
        ->and($o->cliente_snapshot['nombre'])->toBe('Laura Gómez');
});

test('la orden no guarda credenciales en sus columnas (desde la etapa 13 van cifradas en orden_credenciales)', function () {
    $columnas = Schema::getColumnListing('ordenes_reparacion');
    foreach (['pin', 'password', 'contrasena', 'patron', 'clave_desbloqueo'] as $c) {
        expect($columnas)->not->toContain($c);
    }
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), opDatosOrden(['desbloqueo' => '1234']))->assertSessionHasErrors('desbloqueo');
});

test('un modelo fuera del catálogo queda como solicitud y no se crea solo en el catálogo', function () {
    $antes = Dispositivo::count();
    $o = opCrearOrden(['dispositivo_id' => null, 'equipo_no_catalogado' => 'Motorola Moto X99']);

    expect($o->dispositivo_id)->toBeNull()
        ->and($o->solicitud_catalogo)->toBe('pendiente')
        ->and(Dispositivo::count())->toBe($antes);

    $this->actingAs($this->user)->patch(route('panel.ordenes.dispositivo', $o), ['dispositivo_id' => $this->dispositivo->id])->assertSessionHasNoErrors();
    expect($o->fresh()->dispositivo_id)->toBe($this->dispositivo->id)->and($o->fresh()->solicitud_catalogo)->toBe('resuelta');
});

test('valida cliente, equipo, IMEI y fecha de ingreso', function () {
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), opDatosOrden([
        'cliente_id' => null, 'dispositivo_id' => null, 'equipo_no_catalogado' => '', 'imei1' => '12AB',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->addDay()->format('Y-m-d\TH:i'),
    ]))->assertSessionHasErrors(['cliente_id', 'equipo_no_catalogado', 'imei1', 'fecha_ingreso']);

    $this->cliente->delete();
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), opDatosOrden())->assertSessionHasErrors('cliente_id');
    expect(OrdenReparacion::count())->toBe(0);
});

// --- Estados -----------------------------------------------------------------------------

test('solo se permiten las transiciones definidas y cada cambio queda en el historial', function () {
    $o = opCrearOrden();
    opEstado($o, 'listo_para_retirar')->assertSessionHasErrors('estado');
    opEstado($o, 'entregado')->assertSessionHasErrors('estado');
    opEstado($o, 'en_diagnostico', ['observacion' => 'Empiezo'])->assertSessionHasNoErrors();

    $h = $o->historial()->get()->last();
    expect($o->fresh()->estado)->toBe('en_diagnostico')
        ->and($h->estado_anterior)->toBe('recibido')
        ->and($h->user_id)->toBe($this->user->id)
        ->and($h->observacion)->toBe('Empiezo');
});

test('no se repara sin cotización aprobada o autorización previa', function () {
    $o = opCrearOrden(['precio_modalidad' => 'cotizar']); // P01d: sin precio (con precio ya está aceptada)
    opEstado($o, 'en_diagnostico');
    opEstado($o, 'en_reparacion')->assertSessionHasErrors('estado');

    $c = opCotizar($o);
    $this->actingAs($this->user)->patch(route('panel.ordenes.cotizaciones.marcar', [$o, $c]), ['estado' => 'pendiente']);
    opEstado($o, 'en_reparacion')->assertSessionHasErrors('estado'); // pendiente de respuesta

    opDecidir($o, $c, 'rechazada');
    opEstado($o, 'en_reparacion')->assertSessionHasErrors('estado');
    // Etapa 15: al marcar la cotización como pendiente, la orden pasó sola a «Cotizado».
    expect($o->fresh()->estado)->toBe('esperando_aprobacion');

    // Con autorización previa al recibir, sí.
    $previa = opCrearOrden(['autorizacion_previa_importe' => '20000', 'autorizacion_previa_detalle' => 'Cambio de pin']);
    opEstado($previa, 'en_diagnostico');
    opEstado($previa, 'en_reparacion')->assertSessionHasNoErrors();

    // P01d: con precio fijo informado al recibir, el cliente ya aceptó: repara sin otra aprobación.
    $fijo = opCrearOrden(['precio_modalidad' => 'fijo', 'precio_desde' => '45000']);
    opEstado($fijo, 'en_diagnostico');
    opEstado($fijo, 'en_reparacion')->assertSessionHasNoErrors();
    // …salvo que haya un presupuesto rechazado (evidencia en contra).
    $rechazo = opCrearOrden(['precio_modalidad' => 'fijo', 'precio_desde' => '45000']);
    opEstado($rechazo, 'en_diagnostico');
    $c = opCotizar($rechazo, '80000');
    opDecidir($rechazo, $c, 'rechazada');
    opEstado($rechazo->fresh(), 'en_reparacion')->assertSessionHasErrors('estado');
});

test('la excepción administrativa: justificación opcional y queda marcada', function () {
    $o = opCrearOrden();
    // P01d: la justificación es opcional (el historial ya guarda usuario, fecha y la marca de excepción).
    opEstado($o, 'listo_para_retirar', ['excepcion' => true])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar');
    $o = opCrearOrden();
    opEstado($o, 'listo_para_retirar', ['excepcion' => true, 'observacion' => 'Error de carga: el equipo ya estaba reparado'])->assertSessionHasNoErrors();
    opEstado($o->fresh(), 'entregado', ['excepcion' => true, 'observacion' => 'Intento entregar por excepción'])->assertSessionHasErrors('estado');

    expect($o->fresh()->estado)->toBe('listo_para_retirar')->and($o->historial()->get()->last()->excepcion)->toBeTrue();
});

test('el historial no se puede modificar', function () {
    $o = opCrearOrden();
    $h = OrdenEstadoHistorial::where('orden_id', $o->id)->first();
    expect(fn () => $h->update(['observacion' => 'cambio']))->toThrow(LogicException::class);
});

// --- Cotizaciones y cuenta corriente ----------------------------------------------------

test('una cotización sin aprobar no genera deuda; aprobada genera un cargo con origen en la orden', function () {
    $o = opCrearOrden();
    opEstado($o, 'en_diagnostico');
    $c = opCotizar($o, '30000,50');
    expect($c->total)->toBe('30000.50')->and(ClienteMovimiento::count())->toBe(0);

    opDecidir($o, $c)->assertSessionHasNoErrors();
    $cargo = ClienteMovimiento::sole();
    expect($cargo->tipo)->toBe('cargo')
        ->and($cargo->origen_type)->toBe('orden')
        ->and($cargo->origen_id)->toBe($o->id)
        ->and($c->fresh()->cargo_movimiento_id)->toBe($cargo->id)
        ->and(CuentaCorriente::resumenDe($this->cliente)['deuda'])->toBe('30000.50');

    // Una respuesta no se registra dos veces.
    opDecidir($o, $c->fresh())->assertSessionHasErrors('decision');
    expect(ClienteMovimiento::count())->toBe(1);
});

test('la nueva versión aprobada reemplaza a la anterior y revierte su cargo (sin duplicar deuda)', function () {
    $o = opCrearOrden();
    opEstado($o, 'en_diagnostico');
    $v1 = opCotizar($o, '30000');
    opDecidir($o, $v1);

    $this->actingAs($this->user)->post(route('panel.ordenes.cotizaciones.version', [$o, $v1]))->assertSessionHasNoErrors();
    $v2 = $o->cotizaciones()->where('version', 2)->firstOrFail();
    $this->actingAs($this->user)->put(route('panel.ordenes.cotizaciones.update', [$o, $v2]), [
        'lineas' => [['tipo' => 'repuesto', 'descripcion' => 'Pin + flex', 'cantidad' => '1', 'precio_unitario' => '45000']],
        'descuento' => '5000', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasNoErrors();
    opDecidir($o, $v2->fresh())->assertSessionHasNoErrors();

    expect($v1->fresh()->estado)->toBe('reemplazada')
        ->and($v2->fresh()->estado)->toBe('aprobada')
        ->and($v2->fresh()->total)->toBe('40000.00')
        ->and(CuentaCorriente::totalesDeOrigen($o)['cargado'])->toBe('40000.00')
        ->and(CuentaCorriente::resumenDe($this->cliente)['deuda'])->toBe('40000.00');

    // La aprobada no se edita.
    $this->actingAs($this->user)->put(route('panel.ordenes.cotizaciones.update', [$o, $v2]), [
        'lineas' => [['tipo' => 'otro', 'descripcion' => 'x', 'cantidad' => '1', 'precio_unitario' => '1']], 'descuento' => '0', 'sena' => '0',
        'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasErrors('lineas');
});

test('no se abre otra cotización mientras haya una sin respuesta', function () {
    $o = opCrearOrden();
    opCotizar($o);
    $this->actingAs($this->user)->post(route('panel.ordenes.cotizaciones.store', $o), [
        'lineas' => [['tipo' => 'otro', 'descripcion' => 'x', 'cantidad' => '1', 'precio_unitario' => '1']], 'descuento' => '0', 'sena' => '0',
        'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasErrors('lineas');
    expect($o->cotizaciones()->count())->toBe(1);
});

test('una cotización de otra orden no se puede usar desde esta URL', function () {
    $a = opCrearOrden();
    $b = opCrearOrden();
    $c = opCotizar($a);
    opDecidir($b, $c)->assertNotFound();
    expect($c->fresh()->estado)->toBe('borrador');
});

// --- Repuestos e inventario -------------------------------------------------------------

test('el repuesto del inventario descuenta stock una sola vez, con movimiento; la devolución lo reintegra una vez', function () {
    $art = opArticulo(5);
    $o = opCrearOrden();
    opHastaReparacion($o);

    $this->actingAs($this->user)->post(route('panel.ordenes.repuestos.store', $o), ['articulo_inventario_id' => $art->id, 'cantidad' => 2])->assertSessionHasNoErrors();
    $rep = $o->repuestos()->sole();
    $mov = InventarioMovimiento::where('tipo', 'uso_reparacion')->sole();
    expect($art->fresh()->stock)->toBe(3)
        ->and($mov->cantidad)->toBe(-2)
        ->and($mov->stock_anterior)->toBe(5)
        ->and($mov->stock_posterior)->toBe(3)
        ->and($mov->origen_type)->toBe('orden_repuesto')
        ->and($mov->origen_id)->toBe($rep->id);

    $this->actingAs($this->user)->post(route('panel.ordenes.repuestos.devolver', [$o, $rep]), ['motivo' => 'No hizo falta'])->assertSessionHasNoErrors();
    $this->actingAs($this->user)->post(route('panel.ordenes.repuestos.devolver', [$o, $rep]), ['motivo' => 'Otra vez'])->assertSessionHasErrors('motivo');

    expect($art->fresh()->stock)->toBe(5)
        ->and(InventarioMovimiento::where('tipo', 'devolucion_reparacion')->count())->toBe(1)
        ->and(Stock::diferencias())->toBe([]);
});

test('sin stock suficiente no se registra el repuesto ni cambia el stock', function () {
    $art = opArticulo(1);
    $o = opCrearOrden();
    opHastaReparacion($o);

    $this->actingAs($this->user)->post(route('panel.ordenes.repuestos.store', $o), ['articulo_inventario_id' => $art->id, 'cantidad' => 2])
        ->assertSessionHasErrors('articulo_inventario_id');
    expect($art->fresh()->stock)->toBe(1)->and($o->repuestos()->count())->toBe(0)
        ->and(InventarioMovimiento::where('tipo', 'uso_reparacion')->count())->toBe(0);
});

test('un repuesto fuera del inventario se registra sin mover stock', function () {
    $o = opCrearOrden();
    opHastaReparacion($o);
    $antes = InventarioMovimiento::count();
    $this->actingAs($this->user)->post(route('panel.ordenes.repuestos.store', $o), ['descripcion' => 'Tornillo', 'cantidad' => 1])->assertSessionHasNoErrors();
    expect($o->repuestos()->sole()->articulo_inventario_id)->toBeNull()->and(InventarioMovimiento::count())->toBe($antes);
});

// --- Control de calidad, pagos y entrega -------------------------------------------------

test('«listo para retirar» no exige control de calidad: es opcional y, si se hace, queda registrado (P01c)', function () {
    $o = opCrearOrden();
    opHastaReparacion($o);
    // Directo desde reparación, sin checklist.
    opEstado($o, 'listo_para_retirar')->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar');

    // Vuelve a reparación; un control con observaciones queda registrado y no bloquea.
    opEstado($o, 'en_reparacion')->assertSessionHasNoErrors();
    e17Checklist($o, $this->user, ['audio' => ['resultado' => 'no_verificado', 'observacion' => 'No anda el parlante']], 'Falla el audio')->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_control_calidad');
    opEstado($o, 'listo_para_retirar')->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar')
        ->and(OrdenControlCalidad::query()->where('orden_id', $o->id)->value('resultado'))->toBe('rechazado');
});

test('seña, pagos y devolución quedan en la cuenta corriente con origen en la orden, sin duplicar', function () {
    $o = opCrearOrden();
    $this->actingAs($this->user)->post(route('panel.ordenes.pagos', $o), ['importe' => '10000', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    // Sin cotización aprobada, la seña es dinero a favor (no hay deuda).
    expect(ClienteMovimiento::sole()->tipo)->toBe('credito')
        ->and(ClienteMovimiento::sole()->origen_type)->toBe('orden')
        ->and(CuentaCorriente::resumenDe($this->cliente)['a_favor'])->toBe('10000.00');

    // No se devuelve más de lo pagado por la orden.
    $this->actingAs($this->user)->post(route('panel.ordenes.devolucion', $o), ['importe' => '20000', 'motivo' => 'Error', 'medio' => 'efectivo'])->assertSessionHasErrors('importe');
    $this->actingAs($this->user)->post(route('panel.ordenes.devolucion', $o), ['importe' => '4000', 'motivo' => 'Devuelvo parte de la seña', 'medio' => 'efectivo'])->assertSessionHasNoErrors();
    expect(CuentaCorriente::totalesDeOrigen($o)['pagado'])->toBe('6000.00');

    opEstado($o, 'en_diagnostico');
    opDecidir($o, opCotizar($o, '30000'));
    $this->actingAs($this->user)->post(route('panel.ordenes.pagos', $o), ['importe' => '5000', 'medio' => 'transferencia', 'llegada' => 'llego'])->assertSessionHasNoErrors();

    $t = CuentaCorriente::totalesDeOrigen($o);
    expect($t['cargado'])->toBe('30000.00')->and($t['pagado'])->toBe('11000.00')->and($t['pendiente'])->toBe('19000.00')
        ->and(CuentaCorriente::resumenDe($this->cliente)['deuda'])->toBe('19000.00')
        ->and(ClienteMovimiento::where('origen_type', 'orden')->where('origen_id', $o->id)->count())->toBe(4);
});

test('la entrega solo se registra desde un estado entregable y cierra la orden con sus importes', function () {
    $o = opCrearOrden();
    $entregar = fn ($extra = []) => $this->actingAs($this->user)->post(route('panel.ordenes.entrega', $o), $extra + [
        'retirado_por' => 'Laura Gómez', 'estado_final' => 'Funciona, carga bien', 'garantia_dias' => 30, 'conformidad' => true,
    ]);
    $entregar()->assertSessionHasErrors('retirado_por');

    opHastaReparacion($o);
    opEstado($o, 'en_control_calidad');
    e17Checklist($o, $this->user)->assertSessionHasNoErrors(); // correcciones funcionales: checklist
    opEstado($o, 'listo_para_retirar');

    $entregar(['pago_importe' => '30000', 'pago_medio' => 'efectivo'])->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('entregado')
        ->and($o->entrega->importe_final)->toBe('30000.00')
        ->and($o->entrega->saldo_pendiente)->toBe('0.00')
        ->and($o->entrega->garantia_dias)->toBe(30)
        ->and(CuentaCorriente::resumenDe($this->cliente)['estado'])->toBe('al_dia');

    $entregar()->assertSessionHasErrors('retirado_por'); // no se entrega dos veces
    opEstado($o, 'en_reparacion', ['excepcion' => true, 'observacion' => 'Reabrir una orden entregada'])->assertSessionHasErrors('estado');
    $this->actingAs($this->user)->get(route('panel.ordenes.comprobante', [$o, 'entrega']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Ordenes/Comprobante')->where('tipo', 'entrega'));
});

// --- Pantallas, fotos y búsquedas --------------------------------------------------------

test('el panel lista órdenes con indicadores, búsqueda por IMEI y atrasadas marcadas', function () {
    // Etapa 15: no se puede recibir con entrega en el pasado; la orden «se atrasa» después.
    $a = opCrearOrden(['fecha_estimada' => now(CuentaCorriente::ZONA)->addDay()->format('Y-m-d\TH:i')]);
    $a->forceFill(['fecha_estimada' => now(CuentaCorriente::ZONA)->subDays(2)->format('Y-m-d 10:00:00')])->save();
    opCrearOrden(['imei1' => '490154203237518']);

    $this->actingAs($this->user)->get(route('panel.ordenes.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Ordenes/Index')->where('atrasadas', 1)->has('ordenes.data', 2));
    $this->actingAs($this->user)->get(route('panel.ordenes.index', ['buscar' => '4901542']))
        ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 1));
    $this->actingAs($this->user)->get(route('panel.ordenes.index', ['vista' => 'atrasadas']))
        ->assertInertia(fn (Assert $p) => $p->has('ordenes.data', 1)->where('ordenes.data.0.id', $a->id)->where('ordenes.data.0.atrasada', true));
});

test('la ficha, el alta y el comprobante de recepción se muestran; un invitado no entra', function () {
    $o = opCrearOrden();
    auth()->logout();
    $this->get(route('panel.ordenes.show', $o))->assertRedirect(route('login'));
    $this->actingAs($this->user)->get(route('panel.ordenes.show', $o))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Ordenes/Show')->where('orden.numero', $o->numero)->has('orden.transiciones'));
    $this->actingAs($this->user)->get(route('panel.ordenes.create'))->assertOk()->assertInertia(fn (Assert $p) => $p->component('Ordenes/Create'));
    $this->actingAs($this->user)->get(route('panel.ordenes.comprobante', [$o, 'recepcion']))->assertOk();
    $this->actingAs($this->user)->get(route('panel.ordenes.comprobante', [$o, 'entrega']))->assertNotFound();
});

test('las fotos se guardan en el disco privado y solo se ven con sesión desde su orden', function () {
    Storage::fake('local');
    $o = opCrearOrden();
    $otra = opCrearOrden();
    $this->actingAs($this->user)->post(route('panel.ordenes.adjuntos.store', $o), [
        'fotos' => [UploadedFile::fake()->createWithContent('frente.png', base64_decode(OP_PNG))], 'etapa' => 'ingreso',
    ])->assertSessionHasNoErrors();
    $adj = $o->adjuntos()->sole();
    Storage::disk('local')->assertExists($adj->ruta);

    $this->actingAs($this->user)->get(route('panel.ordenes.adjuntos.show', [$o, $adj]))->assertOk();
    $this->actingAs($this->user)->get(route('panel.ordenes.adjuntos.show', [$otra, $adj]))->assertNotFound();
    auth()->logout();
    $this->get(route('panel.ordenes.adjuntos.show', [$o, $adj]))->assertRedirect(route('login'));

    $this->actingAs($this->user)->post(route('panel.ordenes.adjuntos.store', $o), [
        'fotos' => [UploadedFile::fake()->create('virus.exe', 10)], 'etapa' => 'ingreso',
    ])->assertSessionHasErrors('fotos.0');
});

test('búsqueda y alta rápida de cliente (JSON) sin salir del formulario', function () {
    $this->actingAs($this->user)->getJson(route('panel.buscar.clientes', ['q' => 'gómez']))->assertOk()->assertJsonPath('0.nombre', 'Laura Gómez');
    $this->actingAs($this->user)->postJson(route('panel.clientes.rapido'), ['nombre' => 'Pedro', 'apellido' => 'Ruiz', 'telefono' => '11 2345-6789', 'categoria' => 'minorista'])
        ->assertCreated()->assertJsonPath('nombre', 'Pedro Ruiz')->assertJsonPath('contactos.0.principal', true);
    $this->actingAs($this->user)->postJson(route('panel.clientes.rapido'), ['nombre' => '', 'apellido' => 'X'])->assertUnprocessable();
    expect(Cliente::count())->toBe(2);
});
