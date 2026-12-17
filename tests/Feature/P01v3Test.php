<?php

/**
 * P01 v3 — catálogo por tipo de equipo, reloj desactivado, mensaje estructurado al cliente,
 * trabajo realizado = lo informado, repuestos externos y entrega «sin reparación».
 *
 * SQLite en memoria; todo por las rutas reales salvo la carga del catálogo (que en los tests
 * la migración no hace: se llama a CatalogoEquipos::cargar con un archivo de prueba).
 */

use App\Models\ArticuloInventario;
use App\Models\Asiento;
use App\Models\Dispositivo;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\MedioPago;
use App\Models\OrdenCambio;
use App\Models\OrdenCotizacion;
use App\Models\OrdenMensajeCliente;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\TipoEquipo;
use App\Support\Catalogo\CatalogoEquipos;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Costos;
use App\Support\Ordenes\TableroTaller;
use App\Support\Ordenes\TiposEquipo;
use App\Support\Ordenes\TrabajoTecnico;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->asistente = e17Usuario('asistente', ['name' => 'Ana Asistente']);
    $this->medio = MedioPago::claves()[0];
});

function p3Como($u)
{
    auth()->forgetGuards();

    return test()->actingAs($u);
}

/** Archivo de catálogo de prueba con la forma del real. */
function p3Catalogo(array $categorias): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'p01v3').'.json';
    file_put_contents($ruta, json_encode(['fuente' => 'test', 'categorias' => $categorias]));

    return $ruta;
}

function p3Contenido(string $trabajo = 'Cambio de módulo', array $mas = []): array
{
    return array_merge(['equipo' => 'Samsung Galaxy A13', 'falla' => 'No da imagen', 'diagnostico' => 'Módulo roto',
        'trabajo' => $trabajo, 'precio' => '$ 50.000', 'adicional' => ''], $mas);
}

/** Orden autorizada y tomada (en reparación), lista para «ORDEN LISTA». */
function p3EnReparacion($quien): OrdenReparacion
{
    $o = e17Orden(test()->vendedor, ['autorizacion_previa_importe' => '50000', 'autorizacion_previa_detalle' => 'Cambio de módulo']);
    p3Como($quien)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();

    return $o->fresh();
}

function p3Show(OrdenReparacion $o, $quien): array
{
    $props = null;
    p3Como($quien)->get(route('panel.ordenes.show', $o))->assertOk()->assertInertia(function (Assert $p) use (&$props) {
        $props = $p->toArray()['props'];
    });

    return $props['orden'];
}

// ------------------------------------------------------------------ Catálogo

test('catálogo: la carga crea tablets, laptops y televisores sin duplicar marcas ni modelos y completa solo el tipo vacío', function () {
    $samsung = Marca::obtenerOCrear('Samsung');
    $previo = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy Tab A9', 'clave' => Dispositivo::claveDe('SAMSUNG', 'Galaxy Tab A9')]);
    $ruta = p3Catalogo([
        'tablet' => [['marca' => 'samsung', 'modelos' => ['Galaxy Tab A9', 'Galaxy Tab S9'], 'fuentes' => ['https://example.test/samsung']],
            ['marca' => 'Apple', 'modelos' => ['iPad (9.ª generación)'], 'fuentes' => ['https://support.apple.com/es-lamr/102852']]],
        'laptop' => [['marca' => 'Lenovo', 'modelos' => ['IdeaPad 3 15'], 'fuentes' => ['https://example.test/lenovo']]],
        'televisor' => [['marca' => ' LG ', 'modelos' => ['OLED55C3'], 'fuentes' => []]],
    ]);

    $r = CatalogoEquipos::cargar($ruta);
    expect($r)->toBe(['marcas' => 3, 'creados' => 4, 'completados' => 1, 'sin_cambios' => 0])
        ->and(Marca::query()->where('nombre', 'SAMSUNG')->count())->toBe(1)
        ->and($previo->fresh()->tipo_equipo)->toBe('tablet')->and($previo->fresh()->fuente)->toBeNull()
        ->and(Dispositivo::query()->where('modelo', 'IdeaPad 3 15')->value('tipo_equipo'))->toBe('laptop')
        ->and(Dispositivo::query()->where('modelo', 'OLED55C3')->first()->marca->nombre)->toBe('LG')
        ->and(Dispositivo::query()->where('modelo', 'Galaxy Tab S9')->value('fuente'))->toBe(CatalogoEquipos::FUENTE)
        ->and(Dispositivo::query()->where('modelo', 'Galaxy Tab S9')->value('fuente_ref'))->toBe('https://example.test/samsung')
        ->and(Dispositivo::query()->where('modelo', 'Galaxy Tab S9')->value('activo'))->toBeFalsy();

    // Repetir la carga no duplica nada.
    expect(CatalogoEquipos::cargar($ruta))->toBe(['marcas' => 0, 'creados' => 0, 'completados' => 0, 'sin_cambios' => 5])
        ->and(Dispositivo::query()->count())->toBe(5);

    // Revertir borra solo lo creado por la carga que nada usa (el usado por una orden se conserva).
    $tv = Dispositivo::query()->where('modelo', 'OLED55C3')->firstOrFail();
    e17Orden($this->programador, ['dispositivo_id' => $tv->id, 'tipo_dispositivo' => 'televisor']);
    expect(CatalogoEquipos::revertir())->toBe(3)
        ->and(Dispositivo::query()->pluck('modelo')->sort()->values()->all())->toBe(['Galaxy Tab A9', 'OLED55C3']);
});

test('catálogo: la carga tolera que el archivo no exista', function () {
    expect(CatalogoEquipos::cargar(sys_get_temp_dir().'/no-existe-p01v3.json'))->toBe(['marcas' => 0, 'creados' => 0, 'completados' => 0, 'sin_cambios' => 0]);
});

test('buscador por tipo: tablet, laptop y televisor devuelven los cargados y no los celulares; gana el tipo de la columna', function () {
    CatalogoEquipos::cargar(p3Catalogo([
        'tablet' => [['marca' => 'Samsung', 'modelos' => ['Galaxy Tab S9'], 'fuentes' => []]],
        'laptop' => [['marca' => 'Samsung', 'modelos' => ['Galaxy Book4'], 'fuentes' => []]],
        'televisor' => [['marca' => 'Samsung', 'modelos' => ['Crystal UHD 55'], 'fuentes' => []]],
    ]));
    $samsung = Marca::obtenerOCrear('Samsung');
    Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy S24', 'clave' => Dispositivo::claveDe('SAMSUNG', 'Galaxy S24')]);
    // Nombre de tablet pero cargado como celular: gana la columna.
    $forzado = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy Tab Phone', 'clave' => 'tabphone', 'tipo_equipo' => 'celular']);
    // Sin columna: se infiere del nombre (Tab → tablet).
    Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy Tab A7', 'clave' => 'taba7']);

    $buscar = fn (string $tipo) => collect(p3Como($this->programador)->getJson(route('panel.dispositivos.buscar', ['q' => 'galaxy', 'tipo' => $tipo, 'detalle' => 1]))
        ->assertOk()->json())->pluck('modelo')->sort()->values()->all();

    expect($buscar('tablet'))->toBe(['Galaxy Tab A7', 'Galaxy Tab S9'])
        ->and($buscar('laptop'))->toBe(['Galaxy Book4'])
        ->and($buscar('celular'))->toBe(['Galaxy S24', 'Galaxy Tab Phone']);
    $tv = p3Como($this->programador)->getJson(route('panel.dispositivos.buscar', ['q' => 'crystal', 'tipo' => 'televisor', 'detalle' => 1]))->assertOk()->json();
    expect(collect($tv)->pluck('modelo')->all())->toBe(['Crystal UHD 55'])->and($tv[0]['tipo'])->toBe('televisor');
    // La respuesta sin detalle mantiene su forma.
    expect(p3Como($this->programador)->getJson(route('panel.dispositivos.buscar', ['q' => 'book4', 'tipo' => 'laptop']))->json())
        ->toBe([['id' => Dispositivo::query()->where('modelo', 'Galaxy Book4')->value('id'), 'marca' => 'SAMSUNG', 'modelo' => 'Galaxy Book4']]);
    // Un tipo que no existe se ignora (no filtra).
    expect(count(p3Como($this->programador)->getJson(route('panel.dispositivos.buscar', ['q' => 'galaxy', 'tipo' => 'nave']))->json()))->toBe(5)
        ->and($forzado->fresh()->tipoEfectivo())->toBe('celular');
});

test('una laptop del catálogo se recibe como laptop (el tipo de la columna valida la orden)', function () {
    $lenovo = Marca::obtenerOCrear('Lenovo');
    $laptop = Dispositivo::create(['marca_id' => $lenovo->id, 'modelo' => 'IdeaPad 3', 'clave' => 'ideapad3', 'tipo_equipo' => 'laptop']);
    $o = e17Orden($this->programador, ['dispositivo_id' => $laptop->id, 'tipo_dispositivo' => 'laptop']);
    expect($o->tipo_dispositivo)->toBe('laptop');
});

test('reloj inteligente: no se ofrece en la recepción, una orden vieja lo sigue mostrando y en Ajustes se reactiva', function () {
    $reloj = TipoEquipo::query()->where('clave', 'reloj')->firstOrFail();
    expect($reloj->activo)->toBeFalse()
        ->and(collect(TiposEquipo::opciones())->pluck('valor')->all())->not->toContain('reloj')
        ->and(TiposEquipo::claves())->not->toContain('reloj')
        ->and(collect(TiposEquipo::opciones())->pluck('valor')->all())->toContain('tablet', 'laptop', 'televisor');

    $vieja = e17Orden($this->programador);
    $vieja->forceFill(['tipo_dispositivo' => 'reloj'])->save();
    expect(p3Show($vieja, $this->programador)['unidad']['tipo'])->toBe('Reloj inteligente');

    p3Como($this->programador)->put(route('panel.ajustes.equipos.update', $reloj->id), [
        'nombre' => $reloj->nombre, 'identificacion' => $reloj->identificacion, 'activo' => true, 'orden' => $reloj->orden,
    ])->assertSessionHasNoErrors();
    expect(collect(TiposEquipo::opciones())->pluck('valor')->all())->toContain('reloj');
});

test('admin de dispositivos: alta y edición con tipo de equipo (también uno desactivado); el formulario recibe los tipos', function () {
    $marca = Marca::obtenerOCrear('Lenovo');
    p3Como($this->programador)->post(route('panel.dispositivos.store'), ['marca_id' => $marca->id, 'modelo' => 'ThinkPad E14', 'tipo_equipo' => 'laptop', 'codigos' => []])
        ->assertSessionHasNoErrors();
    $d = Dispositivo::query()->where('modelo', 'ThinkPad E14')->firstOrFail();
    expect($d->tipo_equipo)->toBe('laptop');

    p3Como($this->programador)->get(route('panel.dispositivos.edit', $d))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('dispositivo.tipo_equipo', 'laptop')
        ->where('tipos', fn ($t) => collect($t)->pluck('clave')->contains('reloj') && collect($t)->pluck('clave')->contains('laptop')));
    p3Como($this->programador)->get(route('panel.dispositivos.create'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('tipos'));

    p3Como($this->programador)->put(route('panel.dispositivos.update', $d), ['marca_id' => $marca->id, 'modelo' => 'ThinkPad E14', 'tipo_equipo' => 'reloj', 'codigos' => []])
        ->assertSessionHasNoErrors();
    expect($d->fresh()->tipo_equipo)->toBe('reloj');
    // Sin el campo no se toca; vacío lo borra; uno inexistente no se acepta.
    p3Como($this->programador)->put(route('panel.dispositivos.update', $d), ['marca_id' => $marca->id, 'modelo' => 'ThinkPad E14', 'codigos' => []])->assertSessionHasNoErrors();
    expect($d->fresh()->tipo_equipo)->toBe('reloj');
    p3Como($this->programador)->put(route('panel.dispositivos.update', $d), ['marca_id' => $marca->id, 'modelo' => 'ThinkPad E14', 'tipo_equipo' => 'nave', 'codigos' => []])
        ->assertSessionHasErrors('tipo_equipo');
    p3Como($this->programador)->put(route('panel.dispositivos.update', $d), ['marca_id' => $marca->id, 'modelo' => 'ThinkPad E14', 'tipo_equipo' => '', 'codigos' => []])
        ->assertSessionHasNoErrors();
    expect($d->fresh()->tipo_equipo)->toBeNull();

    p3Como($this->programador)->get(route('panel.dispositivos.index'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('dispositivos.data.0.tipo_equipo', null));
});

// ------------------------------------------------------------------ Mensaje al cliente

test('mensaje al cliente: se guarda preparado, se actualiza, se marca enviado y desde ahí no cambia; no aprueba ni cambia el estado', function () {
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p3Como($this->programador)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    p3Como($this->programador)->post(route('panel.ordenes.diagnostico-precio', $o), ['diagnostico' => 'Módulo roto, cambiar', 'precio' => '50000', 'confirmar_equipo' => true])
        ->assertSessionHasNoErrors();
    $o->refresh();
    $estado = $o->estado;
    $cot = $o->cotizaciones()->latest('id')->firstOrFail();
    $estadoCot = $cot->estado;

    p3Como($this->tecnico)->post(route('panel.ordenes.mensajes-cliente.guardar', $o), ['contenido' => p3Contenido('Cambio de módulo'), 'texto' => 'Hola Laura…'])
        ->assertSessionHasNoErrors();
    $m = OrdenMensajeCliente::query()->sole();
    expect($m->estado)->toBe('preparado')->and($m->contenido['trabajo'])->toBe('Cambio de módulo');

    // Con mensaje_id de un preparado: se actualiza (no se crea otro).
    p3Como($this->tecnico)->post(route('panel.ordenes.mensajes-cliente.guardar', $o), ['contenido' => p3Contenido('Cambio de módulo original'), 'texto' => 'Hola de nuevo', 'mensaje_id' => $m->id])
        ->assertSessionHasNoErrors();
    expect(OrdenMensajeCliente::query()->count())->toBe(1)->and($m->fresh()->contenido['trabajo'])->toBe('Cambio de módulo original');

    p3Como($this->tecnico)->post(route('panel.ordenes.mensajes-cliente.enviado', [$o, $m]))->assertSessionHasNoErrors();
    $m->refresh();
    expect($m->estado)->toBe('enviado')->and($m->enviado_por)->toBe($this->tecnico->id)->and($m->enviado_at)->not->toBeNull();

    // Enviado otra vez: error; guardar con su id crea uno nuevo y el enviado queda intacto.
    p3Como($this->tecnico)->post(route('panel.ordenes.mensajes-cliente.enviado', [$o, $m]))->assertSessionHasErrors(['mensaje' => 'Ese mensaje ya figura como enviado.']);
    p3Como($this->tecnico)->post(route('panel.ordenes.mensajes-cliente.guardar', $o), ['contenido' => p3Contenido('Otra cosa'), 'texto' => 'Otro', 'mensaje_id' => $m->id])
        ->assertSessionHasNoErrors();
    expect(OrdenMensajeCliente::query()->count())->toBe(2)->and($m->fresh()->contenido['trabajo'])->toBe('Cambio de módulo original')->and($m->fresh()->texto)->toBe('Hola de nuevo');
    expect(fn () => $m->fresh()->update(['texto' => 'x']))->toThrow(LogicException::class)
        ->and(fn () => $m->fresh()->delete())->toThrow(LogicException::class);

    // Nada de esto aprobó el presupuesto ni movió la orden.
    expect($o->fresh()->estado)->toBe($estado)->and($cot->fresh()->estado)->toBe($estadoCot)->and($estadoCot)->not->toBe('aprobada')
        ->and(OrdenCotizacion::query()->where('estado', 'aprobada')->count())->toBe(0);

    // La ficha los muestra, más nuevo primero.
    $show = p3Show($o, $this->programador);
    expect($show['mensajes_cliente'])->toHaveCount(2)
        ->and($show['mensajes_cliente'][0]['estado'])->toBe('preparado')
        ->and($show['mensajes_cliente'][1]['estado'])->toBe('enviado')->and($show['mensajes_cliente'][1]['enviado_por'])->toBe('Técnico Uno')
        ->and($show['mensajes_cliente'][1]['contenido']['precio'])->toBe('$ 50.000')
        ->and($show['mensajes_cliente'][1]['autor'])->toBe('Técnico Uno');
    // El técnico ve los importes de la orden; sin importes (asistente) no se envía el precio del contenido.
    expect(p3Show($o, $this->tecnico)['mensajes_cliente'][1]['contenido']['precio'])->toBe('$ 50.000')
        ->and(p3Show($o, e17Usuario('asistente'))['mensajes_cliente'][1]['contenido']['precio'])->toBe('');
});

test('mensaje al cliente: validación, otra orden y permisos (sin permiso no se prepara ni se marca enviado)', function () {
    $o = e17Orden($this->vendedor);
    $otra = e17Orden($this->vendedor);
    p3Como($this->programador)->post(route('panel.ordenes.mensajes-cliente.guardar', $o), ['contenido' => p3Contenido(''), 'texto' => ''])
        ->assertSessionHasErrors(['contenido.trabajo', 'texto']);

    p3Como($this->asistente)->post(route('panel.ordenes.mensajes-cliente.guardar', $o), ['contenido' => p3Contenido(), 'texto' => 'Hola'])->assertForbidden();
    $sinRol = e17Usuario(null);
    p3Como($sinRol)->post(route('panel.ordenes.mensajes-cliente.guardar', $o), ['contenido' => p3Contenido(), 'texto' => 'Hola'])->assertForbidden();
    expect(OrdenMensajeCliente::query()->count())->toBe(0);

    p3Como($this->vendedor)->post(route('panel.ordenes.mensajes-cliente.guardar', $o), ['contenido' => p3Contenido(), 'texto' => 'Hola'])->assertSessionHasNoErrors();
    $m = OrdenMensajeCliente::query()->sole();
    p3Como($this->asistente)->post(route('panel.ordenes.mensajes-cliente.enviado', [$o, $m]))->assertForbidden();
    p3Como($this->programador)->post(route('panel.ordenes.mensajes-cliente.enviado', [$otra, $m]))->assertNotFound();
    expect($m->fresh()->estado)->toBe('preparado');
    // Un mensaje de otra orden no se actualiza desde esta: se crea uno nuevo.
    p3Como($this->programador)->post(route('panel.ordenes.mensajes-cliente.guardar', $otra), ['contenido' => p3Contenido('X'), 'texto' => 'X', 'mensaje_id' => $m->id])
        ->assertSessionHasNoErrors();
    expect($m->fresh()->contenido['trabajo'])->toBe('Cambio de módulo')->and(OrdenMensajeCliente::query()->where('orden_id', $otra->id)->count())->toBe(1);
    // El programador puede todo.
    p3Como($this->programador)->post(route('panel.ordenes.mensajes-cliente.enviado', [$o, $m]))->assertSessionHasNoErrors();
    expect($m->fresh()->estado)->toBe('enviado');
});

// ------------------------------------------------------------------ Trabajo informado

test('ORDEN LISTA con el mismo texto informado: guarda el mensaje y no registra cambio', function () {
    $o = p3EnReparacion($this->tecnico);
    p3Como($this->tecnico)->post(route('panel.ordenes.mensajes-cliente.guardar', $o), ['contenido' => p3Contenido('Cambio de módulo'), 'texto' => 'Hola'])->assertSessionHasNoErrors();
    $m = OrdenMensajeCliente::query()->sole();
    p3Como($this->tecnico)->post(route('panel.ordenes.mensajes-cliente.enviado', [$o, $m]))->assertSessionHasNoErrors();

    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => '  Cambio de módulo ', 'mensaje_cliente_id' => $m->id])
        ->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('listo_para_retirar')->and($o->reparacion_mensaje_id)->toBe($m->id)
        ->and(OrdenCambio::query()->where('orden_id', $o->id)->where('campo', 'reparacion_trabajo')->count())->toBe(0)
        ->and(OrdenCambio::query()->where('orden_id', $o->id)->count())->toBe(OrdenCambio::query()->where('orden_id', $o->id)->where('campo', '!=', 'reparacion_trabajo')->count());
    $show = p3Show($o, $this->programador);
    expect($show['reparacion']['mensaje_id'])->toBe($m->id)->and($show['reparacion']['modificado_respecto_mensaje'])->toBeFalse();
});

test('ORDEN LISTA con otro texto: queda el cambio respecto de lo informado y el mensaje no se toca; un mensaje de otra orden se rechaza', function () {
    $o = p3EnReparacion($this->tecnico);
    $otra = e17Orden($this->vendedor);
    p3Como($this->tecnico)->post(route('panel.ordenes.mensajes-cliente.guardar', $otra), ['contenido' => p3Contenido('Ajeno'), 'texto' => 'Ajeno'])->assertSessionHasNoErrors();
    $ajeno = OrdenMensajeCliente::query()->sole();
    p3Como($this->tecnico)->post(route('panel.ordenes.mensajes-cliente.guardar', $o), ['contenido' => p3Contenido('Cambio de módulo'), 'texto' => 'Hola'])->assertSessionHasNoErrors();
    $m = OrdenMensajeCliente::query()->latest('id')->firstOrFail();
    p3Como($this->tecnico)->post(route('panel.ordenes.mensajes-cliente.enviado', [$o, $m]))->assertSessionHasNoErrors();

    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de módulo', 'mensaje_cliente_id' => $ajeno->id])
        ->assertSessionHasErrors('mensaje_cliente_id');
    expect($o->fresh()->estado)->toBe('en_reparacion');

    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de módulo y batería', 'mensaje_cliente_id' => $m->id])
        ->assertSessionHasNoErrors();
    $c = OrdenCambio::query()->where('orden_id', $o->id)->where('campo', 'reparacion_trabajo')->sole();
    expect($c->anterior)->toBe('Cambio de módulo')->and($c->nuevo)->toBe('Cambio de módulo y batería')
        ->and($c->motivo)->toBe(TrabajoTecnico::MOTIVO_MODIFICADO)->and($c->user_id)->toBe($this->tecnico->id)
        ->and($m->fresh()->contenido['trabajo'])->toBe('Cambio de módulo')->and($m->fresh()->estado)->toBe('enviado')
        ->and($o->fresh()->reparacion_trabajo)->toBe('Cambio de módulo y batería');
    expect(p3Show($o, $this->programador)['reparacion']['modificado_respecto_mensaje'])->toBeTrue();
});

// ------------------------------------------------------------------ Repuestos externos

test('repuesto externo: no toca el stock ni registra movimiento, guarda el costo, cuenta en el margen y no en el costo de mercaderías', function () {
    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => 3, 'activo' => true, 'calidad' => 'OLED']);
    Costos::registrar('articulo', $articulo->id, '8000', $this->programador);
    $o = p3EnReparacion($this->tecnico);

    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), [
        'resultado' => 'ok', 'trabajo' => 'Cambio de módulo y flex',
        'repuestos' => [['articulo_inventario_id' => $articulo->id, 'cantidad' => 1]],
        'externos' => [['descripcion' => 'Flex de carga (comprado afuera)', 'costo' => '3.500,50', 'cantidad' => 2]],
    ])->assertSessionHasNoErrors();
    $o->refresh();
    expect($o->estado)->toBe('listo_para_retirar')->and($articulo->fresh()->stock)->toBe(2);
    $externo = OrdenRepuesto::query()->where('orden_id', $o->id)->whereNull('articulo_inventario_id')->sole();
    expect($externo->descripcion)->toBe('Flex de carga (comprado afuera)')->and($externo->cantidad)->toBe(2)
        ->and((string) $externo->getRawOriginal('costo_unitario'))->toStartWith('3500.5')
        ->and($externo->precio_unitario)->toBeNull()->and($externo->estado)->toBe('usado')
        ->and(InventarioMovimiento::query()->where('origen_type', 'orden_repuesto')->where('origen_id', $externo->id)->count())->toBe(0)
        ->and(InventarioMovimiento::query()->where('origen_type', 'orden_repuesto')->count())->toBe(1);

    $show = p3Show($o, $this->programador);
    $rep = collect($show['repuestos'])->keyBy('descripcion');
    expect($rep['Flex de carga (comprado afuera)']['externo'])->toBeTrue()->and($rep['Flex de carga (comprado afuera)']['costo_unitario'])->toBe('3500.50')
        ->and($rep['Flex de carga (comprado afuera)']['inventario'])->toBeFalse()
        ->and(collect($show['repuestos'])->firstWhere('externo', false)['costo_unitario'])->toBe('25000.00'); // precio de venta, no los 8000 que costó
    // Sin importes ni costos, el costo no se envía.
    expect(collect(p3Show($o, e17Usuario('asistente'))['repuestos'])->pluck('costo_unitario')->filter()->all())->toBe([]);

    p3Como($this->programador)->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'conformidad' => true, 'pagos' => [['importe' => '50000', 'medio' => $this->medio]]])
        ->assertSessionHasNoErrors();
    Contabilidad::sincronizar($this->programador);
    $entrega = $o->fresh()->entrega;
    $cmv = Asiento::query()->where('origen_clave', "cmv_orden:{$entrega->id}")->sole();
    expect(number_format((float) $cmv->lineas()->sum('debe'), 2, '.', ''))->toBe('8000.00')
        ->and(Costos::margenOrden($o->id)['costo'])->toBe('32001.00');
});

test('repuesto externo: el stock insuficiente de uno del inventario frena todo, y un externo sin costo no se acepta', function () {
    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => 0, 'activo' => true, 'calidad' => 'OLED']);
    $o = p3EnReparacion($this->tecnico);
    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio', 'externos' => [['descripcion' => 'Flex', 'cantidad' => 1]]])
        ->assertSessionHasErrors('externos.0.costo');
    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio',
        'repuestos' => [['articulo_inventario_id' => $articulo->id, 'cantidad' => 1]], 'externos' => [['descripcion' => 'Flex', 'costo' => '100']]])
        ->assertSessionHasErrors();
    expect(OrdenRepuesto::query()->count())->toBe(0)->and($o->fresh()->estado)->toBe('en_reparacion');
    // Solo externos (sin inventario): se cierra igual, sin chequeo de stock.
    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio', 'externos' => [['descripcion' => 'Flex', 'costo' => '0']]])
        ->assertSessionHasNoErrors();
    expect(OrdenRepuesto::query()->sole()->cantidad)->toBe(1)->and($o->fresh()->estado)->toBe('listo_para_retirar');
});

test('cmv de órdenes históricas: un repuesto libre viejo sin costo no cambia el asiento', function () {
    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => 3, 'activo' => true, 'calidad' => 'OLED']);
    Costos::registrar('articulo', $articulo->id, '5000', $this->programador);
    $o = p3EnReparacion($this->tecnico);
    // Repuesto libre «viejo» (sin costo), como los anteriores a P01 v3.
    OrdenRepuesto::create(['orden_id' => $o->id, 'articulo_inventario_id' => null, 'descripcion' => 'Tornillo', 'cantidad' => 1, 'estado' => 'usado', 'user_id' => $this->tecnico->id]);
    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio',
        'repuestos' => [['articulo_inventario_id' => $articulo->id, 'cantidad' => 1]]])->assertSessionHasNoErrors();
    p3Como($this->programador)->post(route('panel.ordenes.entrega', $o->fresh()), ['retirado_por' => 'Laura', 'conformidad' => true, 'pagos' => []])->assertSessionHasNoErrors();
    Contabilidad::sincronizar($this->programador);
    $cmv = Asiento::query()->where('origen_clave', 'cmv_orden:'.$o->fresh()->entrega->id)->sole();
    expect(number_format((float) $cmv->lineas()->sum('debe'), 2, '.', ''))->toBe('5000.00');
});

// ------------------------------------------------------------------ Entrega sin reparación

test('entregada sin reparación: la ficha y el listado lo marcan; una reparada no', function () {
    $no = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p3Como($this->tecnico)->post(route('panel.ordenes.tomar', $no))->assertSessionHasNoErrors();
    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $no), ['resultado' => 'no_reparada', 'observacion' => 'Placa en corto'])->assertSessionHasNoErrors();
    p3Como($this->programador)->post(route('panel.ordenes.entrega', $no), ['retirado_por' => 'Laura', 'conformidad' => true, 'pagos' => []])->assertSessionHasNoErrors();

    $ok = p3EnReparacion($this->tecnico);
    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $ok), ['resultado' => 'ok', 'trabajo' => 'Cambio de módulo'])->assertSessionHasNoErrors();
    p3Como($this->programador)->post(route('panel.ordenes.entrega', $ok), ['retirado_por' => 'Laura', 'conformidad' => true, 'pagos' => [['importe' => '50000', 'medio' => $this->medio]]])
        ->assertSessionHasNoErrors();
    expect($no->fresh()->estado)->toBe('entregado')->and($ok->fresh()->estado)->toBe('entregado');

    expect(p3Show($no, $this->programador)['entrega']['sin_reparacion'])->toBeTrue()
        ->and(p3Show($ok, $this->programador)['entrega']['sin_reparacion'])->toBeFalse()
        ->and(p3Show($no, $this->programador)['entregada']['sin_reparacion'])->toBeTrue();

    p3Como($this->programador)->get(route('panel.ordenes.index', ['estado' => 'entregado']))->assertOk()->assertInertia(function (Assert $p) use ($no, $ok) {
        $filas = collect($p->toArray()['props']['ordenes']['data'])->keyBy('id');
        expect($filas[$no->id]['entregada']['sin_reparacion'])->toBeTrue()
            ->and($filas[$ok->id]['entregada']['sin_reparacion'])->toBeFalse();
    });
});

test('tablero: las tarjetas entregadas («Mis órdenes» → finalizadas) indican sin reparación y la situación de pago', function () {
    $no = e17Orden($this->vendedor, ['precio_modalidad' => 'cotizar']);
    p3Como($this->tecnico)->post(route('panel.ordenes.tomar', $no))->assertSessionHasNoErrors();
    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $no), ['resultado' => 'no_reparada'])->assertSessionHasNoErrors();
    p3Como($this->programador)->post(route('panel.ordenes.entrega', $no), ['retirado_por' => 'Laura', 'conformidad' => true, 'pagos' => []])->assertSessionHasNoErrors();
    $ok = p3EnReparacion($this->tecnico);
    p3Como($this->tecnico)->post(route('panel.ordenes.cerrar', $ok), ['resultado' => 'ok', 'trabajo' => 'Cambio de módulo'])->assertSessionHasNoErrors();
    p3Como($this->programador)->post(route('panel.ordenes.entrega', $ok), ['retirado_por' => 'Laura', 'conformidad' => true, 'pagos' => [['importe' => '10000', 'medio' => $this->medio]]])
        ->assertSessionHasNoErrors();

    $fin = collect(TableroTaller::misOrdenes($this->tecnico)['finalizadas'])->keyBy('id');
    expect($fin[$no->id]['sin_reparacion'])->toBeTrue()->and($fin[$ok->id]['sin_reparacion'])->toBeFalse()
        ->and($fin[$ok->id]['pago'])->toBe('parcial');
    // El asistente no ve importes: sin situación de pago.
    expect(TableroTaller::tarjeta($ok->fresh(), e17Usuario('asistente'))['pago'])->toBeNull();
    expect(TableroTaller::tarjeta($ok->fresh(), $this->programador)['pago'])->toBe('parcial')
        ->and(TableroTaller::tarjeta($no->fresh(), $this->programador)['pago'])->toBeNull()
        ->and(TableroTaller::tarjeta(e17Orden($this->vendedor), $this->programador))->not->toHaveKey('pago');
});

test('catálogo real (database/data/p01v3): se carga sin duplicar y deja buscables tablets, laptops y televisores', function () {
    $ruta = database_path(CatalogoEquipos::RUTA);
    if (! is_file($ruta)) {
        $this->markTestSkipped('Sin archivo de catálogo.');
    }
    $r = CatalogoEquipos::cargar();
    expect($r['creados'])->toBeGreaterThan(0);
    $ipad = Dispositivo::query()->where('modelo', 'iPad (9.ª generación)')->firstOrFail();
    expect($ipad->marca->nombre)->toBe('APPLE')->and($ipad->tipo_equipo)->toBe('tablet');
    // Marcas sin duplicar (sin distinguir mayúsculas) y una segunda carga no crea nada.
    $nombres = Marca::query()->pluck('nombre')->map(fn ($n) => mb_strtoupper($n));
    expect($nombres->count())->toBe($nombres->unique()->count())
        ->and(CatalogoEquipos::cargar()['creados'])->toBe(0);

    foreach (['laptop', 'televisor', 'tablet'] as $tipo) {
        $d = Dispositivo::query()->where('tipo_equipo', $tipo)->firstOrFail();
        $res = collect(p3Como($this->programador)->getJson(route('panel.dispositivos.buscar', ['q' => $d->modelo, 'tipo' => $tipo, 'detalle' => 1]))->assertOk()->json());
        expect($res->pluck('id')->all())->toContain($d->id)->and($res->pluck('tipo')->unique()->all())->toBe([$tipo]);
        expect(collect(p3Como($this->programador)->getJson(route('panel.dispositivos.buscar', ['q' => $d->modelo, 'tipo' => 'celular']))->json())->pluck('id')->all())
            ->not->toContain($d->id);
    }
});
