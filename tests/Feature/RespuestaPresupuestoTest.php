<?php

/**
 * Filtro «Fallas y trabajos», «Cliente informado» mientras se espera la respuesta, y aviso al equipo (notificación con su
 * propio sonido y mensaje en el Chat Global) cuando el cliente aprueba o rechaza el presupuesto.
 */

use App\Models\Ajuste;
use App\Models\ChatMensaje;
use App\Models\Falla;
use App\Models\Notificacion;
use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Models\TipoTrabajo;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Notificaciones\Notificaciones;
use App\Support\Notificaciones\TiposNotificacion;
use App\Support\Ordenes\FiltroFallas;
use App\Support\Ordenes\FlujoAutomatico;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Ordenes\TableroTaller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    Notificaciones::olvidar();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
});

afterEach(fn () => Notificaciones::olvidar());

function respComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Orden con un presupuesto enviado al cliente, sin respuesta. */
function respCotizada(array $cambios = []): OrdenReparacion
{
    $o = e17Orden(test()->admin, $cambios);
    e17CotizarYAprobar($o, test()->admin, aprobar: false);

    return $o->fresh();
}

function respDecidir(OrdenReparacion $o, string $decision, User $quien): mixed
{
    return respComo($quien)->post(route('panel.ordenes.cotizaciones.decidir', [$o, $o->cotizaciones()->reorder()->latest('id')->firstOrFail()]), [
        'decision' => $decision, 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'medio' => 'whatsapp',
    ]);
}

/** @return list<int> */
function respAvisados(string $tipo): array
{
    return Notificacion::query()->where('tipo', $tipo)->orderBy('user_id')->pluck('user_id')->all();
}

function respLatido(User $u): array
{
    return respComo($u)->postJson(route('panel.presencia.latido'), ['pestana' => 'pestana-resp-01', 'ruta' => '/panel'])->assertOk()->json();
}

function respInformar(OrdenReparacion $o): mixed
{
    return respComo(test()->vendedor)->patch(route('panel.ordenes.cliente-informado', $o), ['informado' => true]);
}

/** @return list<int> órdenes que muestra el listado con esos filtros */
function respListado(array $filtros): array
{
    $ids = [];
    respComo(test()->admin)->get(route('panel.ordenes.index', $filtros))->assertOk()
        ->assertInertia(function (Assert $p) use (&$ids) {
            $ids = collect($p->toArray()['props']['ordenes']['data'])->pluck('id')->sort()->values()->all();

            return $p;
        });

    return $ids;
}

// ------------------------------------------------------------------ Filtro «Fallas y trabajos»

test('el filtro muestra las órdenes con alguna de las fallas o trabajos marcados, en cualquier tipo de equipo', function () {
    $falla = fn (string $nombre, string $tipo) => Falla::query()->where('nombre', $nombre)
        ->where('tipo_equipo_id', DB::table('tipos_equipo')->where('clave', $tipo)->value('id'))->firstOrFail();
    $casilla = fn (string $nombre) => (string) Falla::query()->where('nombre', $nombre)->min('id');
    $trabajo = (string) TipoTrabajo::query()->where('nombre', 'Cambio de módulo')->value('id');

    $celular = e17Orden($this->admin, ['fallas' => [$falla('No enciende', 'celular')->id]]);
    $tablet = e17Orden($this->admin);
    DB::table('orden_fallas')->insert(['orden_id' => $tablet->id, 'falla_id' => $falla('No enciende', 'tablet')->id]);
    $carga = e17Orden($this->admin, ['fallas' => [$falla('No carga', 'celular')->id]]);
    $modulo = e17Orden($this->admin, ['tipos_trabajo' => [$trabajo]]);
    $otra = e17Orden($this->admin);

    expect(respListado(['fallas' => $casilla('No enciende')]))->toBe([$celular->id, $tablet->id])
        // La casilla de otro tipo de equipo es la misma.
        ->and(respListado(['fallas' => $falla('No enciende', 'tablet')->id]))->toBe([$celular->id, $tablet->id])
        ->and(respListado(['fallas' => $casilla('No enciende').','.$casilla('No carga')]))->toBe([$celular->id, $tablet->id, $carga->id])
        ->and(respListado(['fallas' => $casilla('No carga'), 'trabajos' => $trabajo]))->toBe([$carga->id, $modulo->id])
        ->and(respListado(['tipo' => $trabajo]))->toBe([$modulo->id])
        // Se combina con los demás filtros.
        ->and(respListado(['fallas' => $casilla('No carga'), 'estado' => 'entregado']))->toBe([])
        // Lo que no existe se ignora.
        ->and(respListado(['fallas' => "999999,abc,1' OR 1=1", 'trabajos' => ['x']]))->toHaveCount(5);

    respComo($this->admin)->get(route('panel.ordenes.index', ['fallas' => $casilla('No enciende')]))->assertInertia(fn (Assert $p) => $p
        ->where('filtros.fallas', $casilla('No enciende'))
        ->where('opciones_fallas.fallas', fn ($f) => collect($f)->pluck('texto')->duplicates()->isEmpty()
            && collect($f)->contains(fn ($o) => $o['valor'] === $casilla('No enciende') && $o['texto'] === 'No enciende')));
    // Lo desactivado que ninguna orden usa no se ofrece.
    TipoTrabajo::query()->whereIn('nombre', ['Cambio de módulo', 'FRP'])->update(['activo' => false]);
    expect(array_column(FiltroFallas::opciones()['trabajos'], 'texto'))->toContain('Cambio de módulo (inactivo)')->not->toContain('FRP (inactivo)');
    // El Taller usa el mismo filtro, también en «Entregados hoy».
    FlujoOrden::marcarEntregada($tablet->fresh(), $this->admin, null);
    FlujoOrden::marcarEntregada($otra->fresh(), $this->admin, null);
    respComo($this->admin)->get(route('panel.tablero', ['fallas' => $casilla('No enciende')]))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('filtros.fallas', $casilla('No enciende'))->has('opciones_fallas.trabajos')
        ->has('sectores.disponibles', 1)->where('sectores.disponibles.0.id', $celular->id)
        ->has('sectores.entregados', 1)->where('sectores.entregados.0.id', $tablet->id));
});

// ------------------------------------------------------------------ Cliente informado del presupuesto

test('«Cliente informado» vale mientras se espera la respuesta y no pasa a la etapa siguiente', function () {
    $o = respCotizada();
    expect(TableroTaller::tarjeta($o, $this->vendedor)['cliente_informado'])->toMatchArray(['puede' => true, 'etapa' => 'presupuesto', 'fecha' => null]);
    respInformar($o)->assertSessionHasNoErrors();
    expect(TableroTaller::tarjeta($o->fresh(), $this->vendedor)['cliente_informado']['usuario'])->toBe($this->vendedor->name);

    // Rechaza: no hay nada que informar hasta el presupuesto nuevo, que empieza sin marcar.
    respDecidir($o, 'rechazada', $this->vendedor)->assertSessionHasNoErrors();
    expect($o->fresh()->cliente_informado_at)->toBeNull()
        ->and(TableroTaller::tarjeta($o->fresh(), $this->vendedor)['cliente_informado'])->toBeNull();
    respInformar($o)->assertSessionHasErrors('orden');
    e17CotizarYAprobar($o, $this->admin, '20000', aprobar: false);
    respInformar($o)->assertSessionHasNoErrors();

    // Aprueba y se termina: el aviso de que puede retirar es otro.
    respDecidir($o, 'aprobada', $this->vendedor)->assertSessionHasNoErrors();
    expect($o->fresh()->cliente_informado_at)->toBeNull();
    $o->fresh()->forceFill(['estado' => 'listo_para_retirar'])->save();
    expect(TableroTaller::tarjeta($o->fresh(), $this->vendedor)['cliente_informado'])->toMatchArray(['etapa' => 'retiro', 'fecha' => null]);
});

test('la marca del presupuesto se borra si la orden se cierra sin respuesta', function () {
    $o = respCotizada();
    respInformar($o)->assertSessionHasNoErrors();
    FlujoOrden::cambiar($o->fresh(), 'cancelado', 'No responde', $this->admin);

    expect($o->fresh()->cliente_informado_at)->toBeNull();
});

// ------------------------------------------------------------------ Aviso de la respuesta

test('la respuesta avisa al equipo y queda en el Chat Global sin el importe', function (string $decision, string $tipo, string $texto) {
    $asistente = e17Usuario('asistente');
    $suyo = e17Usuario('tecnico');
    e17Usuario('tecnico'); // no participa
    $o = respCotizada();
    $o->forceFill(['tecnico_id' => $suyo->id])->save();
    respDecidir($o, $decision, $this->vendedor)->assertSessionHasNoErrors();

    // Quien registró la respuesta no se avisa a sí mismo.
    expect(respAvisados($tipo))->toBe([$this->admin->id, $asistente->id, $suyo->id])
        ->and(Notificacion::query()->whereIn('tipo', TiposNotificacion::RESPUESTAS)->distinct()->pluck('tipo')->all())->toBe([$tipo]);
    $m = ChatMensaje::query()->sole();
    expect($m->texto)->toContain($o->numero)->toContain($texto)->toContain('WhatsApp')->not->toContain('30')
        ->and($m->tipo)->toBe('aviso')->and($m->user_id)->toBe($this->vendedor->id);

    $latido = respLatido($asistente);
    expect($latido['respuesta_sonora'])->toBe(['id' => $latido['notificacion_sonora'], 'aprobada' => $decision === 'aprobada'])
        ->and($latido['chat_sin_leer'])->toBe(0); // primera vez que abre: parte de lo que hay
})->with([
    'aprobado' => ['aprobada', 'presupuesto_aprobado', 'APROBÓ'],
    'rechazado' => ['rechazada', 'presupuesto_rechazado', 'RECHAZÓ'],
]);

test('el botón «REPARACIÓN APROBADA» avisa una sola vez', function () {
    $o = respCotizada();
    $aprobar = fn () => respComo($this->admin)->post(route('panel.ordenes.aprobar', $o), ['medio' => 'telefono'])->assertSessionHasNoErrors();
    $aprobar();
    $aprobar();

    expect(respAvisados('presupuesto_aprobado'))->toBe([$this->admin->id, $this->vendedor->id])->and(ChatMensaje::query()->count())->toBe(1);
});

test('el precio fijo aceptado al recibir no avisa cuando el sistema registra el cargo', function () {
    $tecnico = e17Usuario('tecnico');
    $o = e17Orden($this->vendedor, ['precio_modalidad' => 'fijo', 'precio_desde' => '45000']);
    respComo($tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    respComo($tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin'])->assertSessionHasNoErrors();

    expect(OrdenCotizacion::query()->where('orden_id', $o->id)->value('estado'))->toBe('aprobada')
        ->and(Notificacion::query()->whereIn('tipo', TiposNotificacion::RESPUESTAS)->exists())->toBeFalse()
        ->and(ChatMensaje::query()->exists())->toBeFalse();
});

test('una respuesta nueva reemplaza a la anterior de la misma orden, aunque el estado no haya cambiado', function () {
    $o = respCotizada();
    respDecidir($o, 'rechazada', $this->admin)->assertSessionHasNoErrors();
    $primera = respLatido($this->vendedor)['respuesta_sonora'];
    foreach (['19000', '18000'] as $precio) {
        e17CotizarYAprobar($o, $this->admin, $precio, aprobar: false);
        respDecidir($o, 'rechazada', $this->admin)->assertSessionHasNoErrors();
    }

    expect(respLatido($this->vendedor)['respuesta_sonora']['id'])->toBeGreaterThan($primera['id'])
        ->and(Notificacion::query()->where('user_id', $this->vendedor->id)->where('tipo', 'presupuesto_rechazado')->whereNull('leida_at')->count())->toBe(1)
        ->and(ChatMensaje::query()->count())->toBe(3);
});

test('con otro aviso más nuevo, la respuesta del cliente sigue informada para que suene la suya', function () {
    respDecidir(respCotizada(), 'aprobada', $this->admin)->assertSessionHasNoErrors();
    $o = e17Orden($this->admin);
    FlujoAutomatico::verificarEquipo($o, $this->admin);
    $o->fresh()->forceFill(['estado' => 'en_reparacion'])->save();
    FlujoOrden::cambiar($o->fresh(), 'listo_para_retirar', null, $this->admin);
    $latido = respLatido($this->vendedor);

    expect($latido['notificacion_sonora'])->toBeGreaterThan($latido['respuesta_sonora']['id']);
});

test('desactivada en Configuración no se genera, sin sonido no suena, y el mensaje del chat sale igual', function () {
    $guardar = fn (array $cambio) => Ajuste::guardar(TiposNotificacion::AJUSTE, ['presupuesto_aprobado' => $cambio]);
    $guardar(['activa' => false, 'roles' => ['vendedor'], 'sonido' => true]);
    respDecidir(respCotizada(), 'aprobada', $this->admin)->assertSessionHasNoErrors();
    expect(respAvisados('presupuesto_aprobado'))->toBe([])->and(ChatMensaje::query()->count())->toBe(1);

    $guardar(['activa' => true, 'roles' => ['vendedor'], 'sonido' => false]);
    respDecidir(respCotizada(), 'aprobada', $this->admin)->assertSessionHasNoErrors();
    expect(respAvisados('presupuesto_aprobado'))->toContain($this->vendedor->id)->and(respLatido($this->vendedor)['respuesta_sonora'])->toBeNull();
});

test('si el aviso o el chat fallan, la aprobación y el cargo se guardan igual', function (string $tabla, int $avisos, int $mensajes) {
    Exceptions::fake();
    $o = respCotizada();
    DB::unprepared("CREATE TRIGGER romper_respuesta BEFORE INSERT ON {$tabla} BEGIN SELECT RAISE(ABORT, 'falla'); END");
    respDecidir($o, 'aprobada', $this->admin)->assertSessionHasNoErrors();

    $c = $o->cotizaciones()->firstOrFail();
    expect($c->estado)->toBe('aprobada')->and($c->cargo_movimiento_id)->not->toBeNull()
        ->and(Notificacion::query()->where('tipo', 'presupuesto_aprobado')->count())->toBe($avisos)
        ->and(ChatMensaje::query()->count())->toBe($mensajes);
    Exceptions::assertReportedCount(1);
})->with(['las notificaciones' => ['notificaciones', 0, 1], 'el chat' => ['chat_mensajes', 2, 0]]);

test('«Para avisar al cliente» en el Panel de inicio: listas y presupuestos sin avisar; al marcarlas salen de la lista', function () {
    $lista = e17Orden($this->admin);
    $lista->forceFill(['estado' => 'listo_para_retirar'])->save();
    $presupuesto = respCotizada();
    $enTaller = e17Orden($this->admin);

    $avisar = function () {
        $b = null;
        respComo($this->vendedor)->get(route('panel'))->assertOk()->assertInertia(function (Assert $p) use (&$b) {
            $b = $p->toArray()['props']['panel']['bloques']['para_avisar'] ?? null;
        });

        return $b;
    };

    $b = $avisar();
    expect(array_column($b['retiro'], 'id'))->toBe([$lista->id])
        ->and(array_column($b['presupuesto'], 'id'))->toBe([$presupuesto->id])
        ->and($b['cantidad'])->toBe(2)
        ->and($b['retiro'][0]['mensaje'])->toContain($lista->numero)
        ->and($b['presupuesto'][0]['mensaje'])->toBeNull()
        ->and(collect([...$b['retiro'], ...$b['presupuesto']])->pluck('id'))->not->toContain($enTaller->id);

    respInformar($lista)->assertSessionHasNoErrors();
    respInformar($presupuesto)->assertSessionHasNoErrors();
    expect($avisar())->toMatchArray(['retiro' => [], 'presupuesto' => [], 'cantidad' => 0]);
});
