<?php

/**
 * Etapa 15 — Recepción rápida de órdenes: alta rápida de clientes, variante 4G/5G y tipo
 * de equipo desde el catálogo, encendido y elementos recibidos obligatorios, precio
 * estimado, entrega con hora, tipos de trabajo agrupados con detalle, número reservado
 * en la vista previa (sin huecos ni duplicados), estados Pendiente/Cotizado manejados por
 * el sistema, clientes minoristas/mayoristas y horarios del negocio.
 */

use App\Http\Controllers\Panel\Ordenes\OrdenController;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\DispositivoCodigo;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\OrdenReserva;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Models\UsuarioPermiso;
use App\Models\UsuarioRol;
use App\Support\Ajustes\Negocio;
use App\Support\Catalogo\IdentidadEquipo;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Numerador;
use App\Support\Ordenes\ReservaNumero;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $samsung = Marca::obtenerOCrear('Samsung');
    $nuevo = fn (string $modelo, array $codigos) => tap(
        Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe('Samsung', $modelo)]),
        fn ($d) => collect($codigos)->each(fn ($c) => DispositivoCodigo::create(['dispositivo_id' => $d->id, 'codigo' => $c])),
    );
    $this->a17 = $nuevo('Galaxy A17', ['SM-A175F', 'SM-A175N']);
    $this->a17_5g = $nuevo('Galaxy A17 5G', ['SM-A176B']);
    $this->a05 = $nuevo('Galaxy A05', ['SM-A055F']);
    $this->tab = $nuevo('Galaxy Tab A9', ['SM-X110']);
});

function e15Datos(array $cambios = []): array
{
    return e17Recepcion(array_merge([
        'cliente_id' => test()->cliente->id,
        'dispositivo_id' => test()->a17->id,
        'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende',
        'porta_sim' => 'si', 'chip_memoria' => 'no', 'funda' => 'no',
        'desbloqueo' => 'no_informado',
        'categoria_cliente' => 'minorista', // etapa 16B: obligatoria
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
        'falla_declarada' => 'Pantalla rota',
    ], $cambios));
}

function e15Post(array $cambios = [])
{
    return test()->actingAs(test()->user)->post(route('panel.ordenes.store'), e15Datos($cambios));
}

// --- 1. Alta rápida de clientes ---------------------------------------------------

test('el alta rápida de cliente crea el cliente con su WhatsApp y lo devuelve listo para elegir', function () {
    $r = $this->actingAs($this->user)->postJson(route('panel.clientes.rapido'), [
        'nombre' => 'Marta', 'apellido' => 'Díaz', 'telefono' => '11 2345-6789', 'tipo_contacto' => 'whatsapp', 'categoria' => 'mayorista',
    ])->assertCreated();

    $cliente = Cliente::query()->where('nombre', 'Marta')->firstOrFail();
    expect($r->json('id'))->toBe($cliente->id)
        ->and($r->json('nombre'))->toBe('Marta Díaz')
        ->and($r->json('categoria'))->toBe('mayorista')
        ->and($r->json('contactos.0.tipo'))->toBe('whatsapp')
        ->and($r->json('contactos.0.principal'))->toBeTrue()
        ->and($cliente->contactos()->count())->toBe(1);
});

test('el alta rápida de cliente devuelve el motivo real de cada error', function () {
    $this->actingAs($this->user)->postJson(route('panel.clientes.rapido'), ['nombre' => '', 'apellido' => ''])
        ->assertStatus(422)
        ->assertJsonPath('errors.nombre.0', 'Escribí el nombre.')
        ->assertJsonPath('errors.apellido.0', 'Escribí el apellido.');
    $this->actingAs($this->user)->postJson(route('panel.clientes.rapido'), ['nombre' => 'Ana', 'apellido' => 'Paz', 'telefono' => 'abc', 'tipo_contacto' => 'whatsapp', 'categoria' => 'minorista'])
        ->assertStatus(422)->assertJsonValidationErrors('telefono');
    expect(Cliente::query()->where('nombre', 'Ana')->exists())->toBeFalse();
});

// --- 2 y 3. Variante y tipo desde el catálogo ------------------------------------------

test('la variante 4G/5G sale del catálogo y no se inventa', function () {
    expect(IdentidadEquipo::variante($this->a17))->toBe('4G') // existe «Galaxy A17 5G» aparte
        ->and(IdentidadEquipo::variante($this->a17_5g))->toBe('5G')
        ->and(IdentidadEquipo::variante($this->a05))->toBeNull() // sin respaldo: no se confirma
        ->and(IdentidadEquipo::etiqueta('Galaxy A17', '4G'))->toBe('Galaxy A17 4G')
        ->and(IdentidadEquipo::etiqueta('Galaxy A17 5G', '5G'))->toBe('Galaxy A17 5G');
});

test('el buscador por código técnico distingue las variantes y filtra por tipo de equipo', function () {
    $r = $this->actingAs($this->user)->getJson(route('panel.dispositivos.buscar', ['q' => 'A175', 'detalle' => 1]))->assertOk();
    expect($r->json('0.etiqueta'))->toBe('Galaxy A17 4G')->and($r->json('0.variante'))->toBe('4G')->and($r->json('0.codigo'))->toBe('SM-A175F');

    $r = $this->actingAs($this->user)->getJson(route('panel.dispositivos.buscar', ['q' => 'A17', 'detalle' => 1, 'tipo' => 'celular']))->assertOk();
    expect(collect($r->json())->pluck('etiqueta')->all())->toEqualCanonicalizing(['Galaxy A17 4G', 'Galaxy A17 5G']);

    $tablets = $this->actingAs($this->user)->getJson(route('panel.dispositivos.buscar', ['q' => 'Galaxy', 'detalle' => 1, 'tipo' => 'tablet']))->json();
    expect(collect($tablets)->pluck('modelo')->all())->toBe(['Galaxy Tab A9']);
    expect(IdentidadEquipo::tipo('Galaxy Watch6'))->toBe('reloj')->and(IdentidadEquipo::tipo('iPad Air'))->toBe('tablet')
        ->and(IdentidadEquipo::tipo('Redmi Note 13'))->toBe('celular');
});

test('la orden guarda la variante del catálogo y el código elegido, y rechaza combinaciones incoherentes', function () {
    e15Post(['codigo_tecnico' => 'SM-A175F'])->assertSessionHasNoErrors();
    $o = OrdenReparacion::latest('id')->firstOrFail();
    expect($o->variante)->toBe('4G')->and($o->codigo_tecnico)->toBe('SM-A175F')->and($o->nombreEquipo())->toBe('SAMSUNG Galaxy A17 4G');

    e15Post(['dispositivo_id' => $this->tab->id, 'tipo_dispositivo' => 'celular'])->assertSessionHasErrors('tipo_dispositivo');
    e15Post(['codigo_tecnico' => 'SM-A176B'])->assertSessionHasErrors('codigo_tecnico'); // código de la versión 5G
    e15Post(['dispositivo_id' => $this->tab->id, 'tipo_dispositivo' => 'tablet'])->assertSessionHasNoErrors();
});

// --- 5 y 8. Encendido y elementos recibidos ------------------------------------------

// P01c: «¿Enciende?» y los elementos recibidos pasan a «Opciones avanzadas»: son opcionales.
// Sin respuesta quedan «No probado» y sin registrar (null); si se responden, se guardan igual que antes.
test('encendido (Sí o No) y los tres elementos recibidos son opcionales y se guardan por separado', function () {
    e15Post(['estado_encendido' => 'intermitente'])->assertSessionHasErrors('estado_encendido');
    $this->actingAs($this->user)->get(route('panel.ordenes.create'))
        ->assertInertia(fn (Assert $p) => $p->where('opciones.encendido_recepcion', [['valor' => 'enciende', 'texto' => 'Sí'], ['valor' => 'no_enciende', 'texto' => 'No']]));
    expect(OrdenReparacion::count())->toBe(0);
    e15Post(['estado_encendido' => null, 'porta_sim' => null, 'chip_memoria' => null, 'funda' => null])->assertSessionHasNoErrors();
    $sin = OrdenReparacion::query()->latest('id')->firstOrFail();
    expect($sin->estado_encendido)->toBe('no_probado')
        ->and([$sin->porta_sim, $sin->chip_memoria, $sin->funda])->toBe([null, null, null]);
    // (El historial es de solo agregado: la orden no se borra; la siguiente es la más nueva.)

    e15Post(['estado_encendido' => 'no_enciende', 'porta_sim' => 'no', 'chip_memoria' => 'si', 'funda' => 'si'])->assertSessionHasNoErrors();
    $o = OrdenReparacion::query()->latest('id')->firstOrFail();
    expect($o->estado_encendido)->toBe('no_enciende')
        ->and([$o->porta_sim, $o->chip_memoria, $o->funda])->toBe([false, true, true])
        ->and(collect($o->elementosRecibidos())->pluck('recibido', 'clave')->all())->toBe(['porta_sim' => false, 'chip_memoria' => true, 'funda' => true]);

    // Las órdenes anteriores con «No probado» se siguen mostrando tal cual (no se tocan).
    $o->forceFill(['estado_encendido' => 'no_probado'])->save();
    $this->actingAs($this->user)->get(route('panel.ordenes.show', $o))->assertInertia(fn (Assert $p) => $p->where('orden.unidad.encendido', 'No probado'));
});

test('falla declarada y observaciones de recepción quedan separadas', function () {
    e15Post(['falla_declarada' => 'No carga', 'observaciones_recepcion' => 'Marco con golpe en la esquina superior'])->assertSessionHasNoErrors();
    $o = OrdenReparacion::firstOrFail();
    expect($o->falla_declarada)->toBe('No carga')->and($o->observaciones_recepcion)->toBe('Marco con golpe en la esquina superior');
});

// --- 13. Precio estimado ----------------------------------------------------------------

test('precio fijo, aproximado (rango) y máximo, con importes válidos', function () {
    e15Post(['precio_modalidad' => 'fijo', 'precio_desde' => '15.000'])->assertSessionHasNoErrors();
    e15Post(['precio_modalidad' => 'rango', 'precio_desde' => '10000', 'precio_hasta' => '15000,50'])->assertSessionHasNoErrors();
    e15Post(['precio_modalidad' => 'maximo', 'precio_hasta' => '20000'])->assertSessionHasNoErrors();
    // Correcciones funcionales: elegir la modalidad de precio es obligatorio (ya no hay «sin precio»).
    e15Post(['precio_modalidad' => null])->assertSessionHasErrors('precio_modalidad');

    [$fijo, $rango, $maximo] = OrdenReparacion::orderBy('id')->get()->all();
    expect(OrdenReparacion::count())->toBe(3)
        ->and($fijo->textoPrecio())->toBe('$ 15.000,00')
        ->and($rango->textoPrecio())->toBe('Entre $ 10.000,00 y $ 15.000,50')
        ->and($maximo->textoPrecio())->toBe('Hasta $ 20.000,00')
        ->and($fijo->precio_hasta)->toBeNull();

    e15Post(['precio_modalidad' => 'rango', 'precio_desde' => '15000', 'precio_hasta' => '10000'])->assertSessionHasErrors('precio_hasta');
    e15Post(['precio_modalidad' => 'fijo', 'precio_desde' => '0'])->assertSessionHasErrors('precio_desde');
    e15Post(['precio_modalidad' => 'fijo', 'precio_desde' => 'mil'])->assertSessionHasErrors('precio_desde');
    e15Post(['precio_modalidad' => 'maximo'])->assertSessionHasErrors('precio_hasta');
    e15Post(['precio_modalidad' => 'gratis'])->assertSessionHasErrors('precio_modalidad');
});

// --- 6. Entrega estimada ------------------------------------------------------------------

test('la entrega estimada guarda la hora y no acepta el pasado', function () {
    $manana = now(CuentaCorriente::ZONA)->addDay()->setTime(17, 30)->format('Y-m-d\TH:i');
    e15Post(['fecha_estimada' => $manana])->assertSessionHasNoErrors();
    $o = OrdenReparacion::firstOrFail();
    expect($o->fecha_estimada->format('Y-m-d\TH:i'))->toBe($manana)->and($o->textoFechaEstimada())->toEndWith('17:30');

    e15Post(['fecha_estimada' => now(CuentaCorriente::ZONA)->subHours(2)->format('Y-m-d\TH:i')])->assertSessionHasErrors('fecha_estimada');
    e15Post(['fecha_estimada' => now(CuentaCorriente::ZONA)->format('Y-m-d')])->assertSessionHasNoErrors(); // hoy, sin hora
});

test('los horarios del negocio se configuran en Ajustes avanzados (solo quien administra)', function () {
    // Etapa 21.6: sin nada guardado rige el horario inicial (lun-vie 10:30-19, sáb 10:30-15).
    expect(Negocio::leer()['horarios'])->toMatchArray(['configurado' => true, 'inicial' => true]);
    $datos = ['nombre_comercial' => 'La Clínica del Celular', 'dias' => [1, 2, 3, 4, 5, 6], 'apertura' => '09:00', 'cierre' => '19:30', 'no_laborables' => ['2026-12-25']];

    UsuarioRol::create(['user_id' => $this->user->id, 'rol' => 'vendedor']); // etapa 16A: un rol sin ajustes
    $this->actingAs($this->user)->put(route('panel.ajustes.negocio'), $datos)->assertForbidden();
    UsuarioPermiso::create(['user_id' => $this->user->id, 'permiso' => 'administrar']);
    $this->user = $this->user->fresh(); // las capacidades se calculan una vez por instancia
    $this->actingAs($this->user)->put(route('panel.ajustes.negocio'), ['cierre' => '08:00'] + $datos)->assertSessionHasErrors('cierre');
    $this->actingAs($this->user)->put(route('panel.ajustes.negocio'), $datos)->assertSessionHasNoErrors();

    $n = Negocio::leer();
    expect($n['nombre_comercial'])->toBe('La Clínica del Celular')
        ->and($n['horarios'])->toMatchArray(['configurado' => true, 'dias' => [1, 2, 3, 4, 5, 6], 'apertura' => '09:00', 'cierre' => '19:30', 'no_laborables' => ['2026-12-25']]);
    $this->actingAs($this->user)->get(route('panel.ordenes.create'))
        ->assertInertia(fn (Assert $p) => $p->where('opciones.horarios.apertura', '09:00')->where('negocio.nombre', 'La Clínica del Celular'));
});

// --- 7 y 12. Técnico opcional -----------------------------------------------------------

test('la orden se crea sin técnico asignado', function () {
    e15Post()->assertSessionHasNoErrors();
    expect(OrdenReparacion::firstOrFail()->tecnico_id)->toBeNull();
});

// --- 10. Tipos de trabajo ------------------------------------------------------------------

test('tipos de trabajo agrupados, con humedad primero, hasta 6 y con detalle', function () {
    $activos = TipoTrabajo::query()->activos()->get();
    expect($activos->first()->nombre)->toBe('Mojado / Daño por humedad')
        ->and($activos->pluck('grupo')->unique()->values()->all())->toBe(['humedad', 'hardware', 'software', 'generales'])
        ->and($activos->last()->nombre)->toBe('Otro');
    foreach (['FRP', 'F4', 'Flasheo', 'KG', 'Claro', 'MDM', 'Falla de Wi-Fi', 'Falla de micrófono', 'Paso de información'] as $nombre) {
        expect($activos->contains('nombre', $nombre))->toBeTrue();
    }

    // El alta recibe cada tipo con su grupo y su aclaración (para mostrarlos agrupados).
    $this->actingAs($this->user)->get(route('panel.ordenes.create'))->assertInertia(fn (Assert $p) => $p
        ->where('opciones.tipos_trabajo.0.texto', 'Mojado / Daño por humedad')
        ->where('opciones.tipos_trabajo.0.grupo', 'humedad')
        ->where('opciones.grupos_trabajo.0.valor', 'humedad')
        ->where('opciones.tipos_trabajo', fn ($tipos) => collect($tipos)->firstWhere('texto', 'Backup de información')['detalle'] === 'backup'));

    $backup = TipoTrabajo::where('nombre', 'Backup de información')->value('id');
    $paso = TipoTrabajo::where('nombre', 'Paso de información')->value('id');
    e15Post(['tipos_trabajo' => [$backup]])->assertSessionHasErrors("tipos_detalle.{$backup}");
    e15Post(['tipos_trabajo' => [$backup, $paso], 'tipos_detalle' => [$backup => 'fotos', $paso => 'Contactos y WhatsApp']])->assertSessionHasNoErrors();
    $o = OrdenReparacion::firstOrFail();
    expect($o->tiposTrabajo->mapWithKeys(fn ($t) => [$t->nombre => $t->pivot->detalle])->all())
        ->toBe(['Backup de información' => 'fotos', 'Paso de información' => 'Contactos y WhatsApp']);
    $this->actingAs($this->user)->get(route('panel.ordenes.show', $o))
        ->assertInertia(fn (Assert $p) => $p->where('orden.tipos_trabajo_asignados.0.detalle', 'Solamente fotos'));

    e15Post(['tipos_trabajo' => $activos->take(7)->pluck('id')->all()])->assertSessionHasErrors('tipos_trabajo');
});

test('los tipos que ya no se ofrecen siguen en las órdenes que los tienen', function () {
    $camaras = TipoTrabajo::where('nombre', 'Reparación de cámaras')->firstOrFail();
    expect($camaras->activo)->toBeFalse();
    e15Post(['tipos_trabajo' => [$camaras->id]])->assertSessionHasErrors('tipos_trabajo.0');
});

// --- 11. Estados Pendiente / Cotizado --------------------------------------------------------

test('la orden nace Pendiente y pasa sola a Cotizado al enviar la cotización; a mano no se puede sin cotización', function () {
    e15Post()->assertSessionHasNoErrors();
    $o = OrdenReparacion::firstOrFail();
    expect($o->estado)->toBe('recibido')->and(OrdenReparacion::ESTADOS[$o->estado])->toBe('Pendiente');

    $this->actingAs($this->user)->post(route('panel.ordenes.estado', $o), ['estado' => 'esperando_aprobacion'])->assertSessionHasErrors('estado');

    $this->actingAs($this->user)->post(route('panel.ordenes.cotizaciones.store', $o), [
        'lineas' => [['tipo' => 'repuesto', 'descripcion' => 'Módulo', 'cantidad' => '1', 'precio_unitario' => '30000']],
        'descuento' => '0', 'sena' => '0', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
    ])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('recibido'); // un borrador todavía no es una cotización enviada

    $c = $o->cotizaciones()->firstOrFail();
    // Correcciones funcionales: sin verificación del equipo ni diagnóstico no se cotiza.
    $this->actingAs($this->user)->patch(route('panel.ordenes.cotizaciones.marcar', [$o, $c]), ['estado' => 'enviada'])->assertSessionHasErrors();
    expect($o->fresh()->estado)->toBe('recibido');
    $this->actingAs($this->user)->post(route('panel.ordenes.equipo.confirmar', $o))->assertSessionHasNoErrors();
    $this->actingAs($this->user)->post(route('panel.ordenes.diagnostico', $o), ['diagnostico' => 'Módulo roto'])->assertSessionHasNoErrors();
    $this->actingAs($this->user)->patch(route('panel.ordenes.cotizaciones.marcar', [$o, $c]), ['estado' => 'enviada'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('esperando_aprobacion')
        ->and(OrdenReparacion::ESTADOS['esperando_aprobacion'])->toBe('Cotizado')
        ->and($o->historial()->get()->last()->estado_nuevo)->toBe('esperando_aprobacion');
});

// --- 14. Número reservado y prevención de duplicados ------------------------------------------

test('la vista previa valida, reserva el número y al cancelar lo libera sin dejar huecos', function () {
    $this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa'), e15Datos(['falla_declarada' => '', 'como_se_dano' => '']))
        ->assertStatus(422)->assertJsonValidationErrors('falla_declarada');
    expect(OrdenReserva::count())->toBe(0);

    $r = $this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa'), e15Datos())->assertOk();
    $numero = $r->json('numero');
    expect($numero)->toEndWith('-000001')->and(OrdenReparacion::count())->toBe(0);

    // Volver a ver la vista previa sin cancelar: el mismo número.
    expect($this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa'), e15Datos())->json('numero'))->toBe($numero);

    // Cancelar libera el número; otra persona lo recibe en su vista previa.
    $token = OrdenReserva::firstOrFail()->token;
    $this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa.liberar'), ['token' => $token])->assertOk();
    $otro = User::factory()->create();
    $r2 = $this->actingAs($otro)->postJson(route('panel.ordenes.vista-previa'), e15Datos())->assertOk();
    expect($r2->json('numero'))->toBe($numero);

    // Confirmar con esa reserva crea la orden con ese número.
    $this->actingAs($otro)->post(route('panel.ordenes.store'), e15Datos(['reserva_token' => $r2->json('token')]))->assertSessionHasNoErrors();
    expect(OrdenReparacion::firstOrFail()->numero)->toBe($numero);
});

test('confirmar dos veces (doble clic o reintento) crea una sola orden', function () {
    $r = $this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa'), e15Datos())->assertOk();
    $datos = e15Datos(['reserva_token' => $r->json('token')]);
    $primera = $this->actingAs($this->user)->post(route('panel.ordenes.store'), $datos);
    $segunda = $this->actingAs($this->user)->post(route('panel.ordenes.store'), $datos);

    expect(OrdenReparacion::count())->toBe(1)
        ->and($primera->headers->get('Location'))->toBe($segunda->headers->get('Location'))
        ->and(OrdenReserva::firstOrFail()->estado)->toBe('usada');
});

test('la reserva de otra persona o vencida no sirve, y un número usado nunca se reutiliza', function () {
    $r = $this->actingAs($this->user)->postJson(route('panel.ordenes.vista-previa'), e15Datos())->json();
    $otro = User::factory()->create();
    $this->actingAs($otro)->post(route('panel.ordenes.store'), e15Datos(['reserva_token' => $r['token']]))->assertSessionHasErrors('reserva_token');

    // Abandonada más de 30 minutos: la toma otra vista previa y el token viejo deja de servir.
    OrdenReserva::query()->update(['updated_at' => now()->subMinutes(ReservaNumero::VENCE_MINUTOS + 1)]);
    $nueva = ReservaNumero::reservar($otro, Numerador::ORDEN_MINORISTA);
    expect($nueva['numero'])->toBe($r['numero']);
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), e15Datos(['reserva_token' => $r['token']]))->assertSessionHasErrors('reserva_token');

    $this->actingAs($otro)->post(route('panel.ordenes.store'), e15Datos(['reserva_token' => $nueva['token']]))->assertSessionHasNoErrors();
    $siguiente = ReservaNumero::reservar($this->user, Numerador::ORDEN_MINORISTA);
    expect($siguiente['numero'])->not->toBe($r['numero'])->and($siguiente['numero'])->toEndWith('-000002');
});

// --- 15. Minorista / mayorista ------------------------------------------------------------------

test('los clientes son minoristas por defecto y se pueden marcar como mayoristas desde la ficha', function () {
    expect($this->cliente->fresh()->categoria)->toBe('minorista');
    $this->actingAs($this->user)->put(route('panel.clientes.update', $this->cliente), [
        'nombre' => 'Laura', 'apellido' => 'Gómez', 'categoria' => 'mayorista',
    ])->assertSessionHasNoErrors();
    expect($this->cliente->fresh()->categoria)->toBe('mayorista');
    $this->actingAs($this->user)->put(route('panel.clientes.update', $this->cliente), ['nombre' => 'Laura', 'apellido' => 'Gómez', 'categoria' => 'vip'])
        ->assertSessionHasErrors('categoria');

    // Desde la ficha, con un clic (sin tocar el resto de los datos).
    $this->actingAs($this->user)->patch(route('panel.clientes.categoria', $this->cliente), ['categoria' => 'minorista'])->assertSessionHasNoErrors();
    expect($this->cliente->fresh())->categoria->toBe('minorista')->nombre->toBe('Laura');
    $this->actingAs($this->user)->patch(route('panel.clientes.categoria', $this->cliente), ['categoria' => 'vip'])->assertSessionHasErrors('categoria');
    $this->actingAs($this->user)->get(route('panel.clientes.show', $this->cliente))
        ->assertInertia(fn (Assert $p) => $p->where('cliente.categoria', 'minorista'));
});

// --- 16 y 17. Recepción múltiple e imagen para WhatsApp ------------------------------------------

test('cada equipo tiene su propia orden y número, y lo que se envía al cliente no incluye credenciales ni datos internos', function () {
    $this->cliente->contactos()->create(['tipo' => 'whatsapp', 'valor' => '1123456789', 'principal' => true]);
    foreach (range(1, 3) as $i) {
        e15Post([
            'dispositivo_id' => $i === 2 ? $this->a17_5g->id : $this->a17->id,
            'desbloqueo' => 'pin', 'credencial_valor' => '4826', 'credencial_consentimiento' => true,
            'precio_modalidad' => 'rango', 'precio_desde' => '10000', 'precio_hasta' => '12000',
        ])->assertSessionHasNoErrors();
    }
    $ordenes = OrdenReparacion::orderBy('id')->get();
    expect($ordenes)->toHaveCount(3)->and($ordenes->pluck('numero')->unique())->toHaveCount(3)
        ->and($ordenes->pluck('cliente_id')->unique()->all())->toBe([$this->cliente->id]);

    $this->actingAs($this->user)->get(route('panel.ordenes.create', ['recibida' => $ordenes[1]->id]))->assertOk()
        ->assertInertia(function (Assert $p) use ($ordenes) {
            $p->where('recibida.numero', $ordenes[1]->numero)
                ->where('recibida.equipo', 'SAMSUNG Galaxy A17 5G')
                ->where('recibida.telefono', '1123456789')
                // Correcciones funcionales: el número se normaliza con el país configurado (+54 9).
                ->where('recibida.whatsapp', '5491123456789')
                ->where('recibida.precio', 'Entre $ 10.000,00 y $ 12.000,00')
                ->where('recibida.elementos', ['Porta SIM'])
                ->missing('recibida.credencial')->missing('recibida.desbloqueo')->missing('recibida.diagnostico');
        });
    $json = json_encode(OrdenController::paraCliente($ordenes[0]->load('cliente.contactos', 'tiposTrabajo')));
    expect($json)->not->toContain('4826')->not->toContain('pin');

    // Con código de país, el número queda listo para abrir el chat; la ficha también lo ofrece.
    $this->cliente->contactos()->update(['valor' => '+54 9 11 2345-6789']);
    $this->actingAs($this->user)->get(route('panel.ordenes.show', $ordenes[0]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('orden.para_cliente.whatsapp', '5491123456789')->has('negocio.nombre'));
});

test('se puede guardar solo el nombre comercial, sin horario (entrega con el comportamiento seguro)', function () {
    UsuarioPermiso::create(['user_id' => $this->user->id, 'permiso' => 'administrar']);
    $this->actingAs($this->user)->put(route('panel.ajustes.negocio'), ['nombre_comercial' => 'Taller Centro', 'apertura' => '', 'cierre' => ''])
        ->assertSessionHasNoErrors();
    expect(Negocio::leer())->nombre_comercial->toBe('Taller Centro')
        ->and(Negocio::leer()['horarios']['configurado'])->toBeFalse();
    $this->actingAs($this->user)->put(route('panel.ajustes.negocio'), ['apertura' => '09:00'])->assertSessionHasErrors(['cierre', 'dias']);
});
