<?php

/**
 * Tarea 23 — Notificaciones internas cuando una orden pasa a «Listo para retirar».
 *
 * Trabaja con la denegación real (sinRolImplicito). El admin de beforeEach es el id 1: el
 * superadministrador configurado, que es quien puede usar la vista previa de roles.
 */

use App\Models\Notificacion;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Notificaciones\Notificaciones;
use App\Support\Ordenes\FlujoAutomatico;
use App\Support\Ordenes\FlujoOrden;
use App\Support\Reseteo\ReseteoDatos;
use App\Support\Simulacion\Motor\AislamientoViolado;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    Notificaciones::olvidar();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Pablo Admin']);
});

afterEach(fn () => Notificaciones::olvidar());

/** Orden real (recibida por el admin) con el equipo verificado, llevada a «En reparación». */
function noEnReparacion(array $campos = []): OrdenReparacion
{
    $o = e17Orden(test()->admin);
    FlujoAutomatico::verificarEquipo($o, test()->admin);
    $o->refresh()->forceFill(['estado' => 'en_reparacion'] + $campos)->save();

    return $o->fresh();
}

function noCambiar(OrdenReparacion $o, string $estado, User $autor): void
{
    FlujoOrden::cambiar($o->fresh(), $estado, null, $autor->fresh());
}

/** Orden que el admin ya pasó a «Listo para retirar» por el flujo. */
function noLista(array $campos = []): OrdenReparacion
{
    $o = noEnReparacion($campos);
    noCambiar($o, 'listo_para_retirar', test()->admin);

    return $o->fresh();
}

/** Pedidos como $u, sin arrastrar la sesión del usuario anterior. */
function noComo(User $u)
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** @return list<int> ids de los usuarios avisados por esa orden, ordenados (con repeticiones si las hay) */
function noAvisados(OrdenReparacion $o): array
{
    return Notificacion::query()->where('orden_id', $o->id)->orderBy('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
}

/** @param list<User> $usuarios */
function noIds(User ...$usuarios): array
{
    return collect($usuarios)->pluck('id')->sort()->values()->all();
}

function noAviso(User $u, OrdenReparacion $o): Notificacion
{
    return Notificacion::query()->where('user_id', $u->id)->where('orden_id', $o->id)->orderByDesc('id')->firstOrFail();
}

/** $n avisos de $u, cada uno con su propio cambio de estado: «N-1» es el más viejo. */
function noVariosAvisos(User $u, OrdenReparacion $o, int $n): void
{
    foreach (range(1, $n) as $i) {
        $h = $o->historial()->create(['estado_anterior' => 'en_reparacion', 'estado_nuevo' => 'listo_para_retirar', 'user_id' => test()->admin->id]);
        Notificacion::create(['user_id' => $u->id, 'tipo' => Notificacion::ORDEN_LISTA, 'orden_id' => $o->id, 'historial_id' => $h->id, 'datos' => ['numero' => "N-{$i}"]]);
    }
}

function noLatido(User $u): int
{
    return noComo($u)->postJson(route('panel.presencia.latido'), ['pestana' => 'pestana-notif-01', 'ruta' => '/panel'])
        ->assertOk()->json('notificaciones_sin_leer');
}

function noSinTabla(): void
{
    Schema::drop('notificaciones');
    Notificaciones::olvidar();
}

/** La base rechaza los avisos nuevos con ese mensaje (trigger que aborta la inserción). */
function noRomperAvisos(string $mensaje): void
{
    DB::unprepared("CREATE TRIGGER romper_avisos BEFORE INSERT ON notificaciones BEGIN SELECT RAISE(ABORT, '{$mensaje}'); END");
}

// ------------------------------------------------------------------ Destinatarios

test('avisa a todos los programadores, socios, vendedores y asistentes activos, y a nadie más', function () {
    $programador = e17Usuario('admin_programador');
    $socio = e17Usuario('socio');
    $vendedor = e17Usuario('vendedor');
    $asistente = e17Usuario('asistente');
    e17Usuario('tecnico'); // no participa en la orden
    e17Usuario(null);
    e17Usuario('gerente'); // rol desconocido
    foreach (['admin_programador', 'socio', 'vendedor', 'asistente'] as $rol) {
        e17Usuario($rol, ['activo' => false]);
    }

    $o = noLista();

    expect(noAvisados($o))->toBe(noIds($this->admin, $programador, $socio, $vendedor, $asistente));
});

test('el técnico recibe el aviso solo si participa en la orden', function (string $campo) {
    $tecnico = e17Usuario('tecnico');
    $otro = e17Usuario('tecnico');

    $o = noLista([$campo => $tecnico->id]);

    expect(noAvisados($o))->toContain($tecnico->id)->not->toContain($otro->id);
})->with(['tecnico_id', 'reparacion_tecnico_id', 'responsable_id', 'recibido_por']);

test('el técnico con varios vínculos con la orden recibe un solo aviso', function () {
    $tecnico = e17Usuario('tecnico');

    $o = noLista(['tecnico_id' => $tecnico->id, 'reparacion_tecnico_id' => $tecnico->id, 'responsable_id' => $tecnico->id, 'recibido_por' => $tecnico->id]);

    expect(noAvisados($o))->toBe(noIds($this->admin, $tecnico));
});

test('un técnico o una cuenta sin rol, aunque participen, no reciben nada si no pueden ver órdenes', function () {
    $inactivo = e17Usuario('tecnico', ['activo' => false]);
    $sinRol = e17Usuario(null);

    $o = noLista(['tecnico_id' => $inactivo->id, 'responsable_id' => $sinRol->id]);

    expect(noAvisados($o))->toBe([$this->admin->id]);
});

test('el autor del cambio no se avisa a sí mismo', function (string $rol) {
    $autor = e17Usuario($rol);
    $colega = e17Usuario($rol);
    // Ambos participan: así el técnico autor queda afuera por ser el autor, y no por ajeno.
    $o = noEnReparacion(['tecnico_id' => $autor->id, 'responsable_id' => $colega->id]);

    noCambiar($o, 'listo_para_retirar', $autor);

    expect(noAvisados($o))->toBe(noIds($this->admin, $colega));
})->with(['socio', 'vendedor', 'asistente', 'tecnico']);

test('el programador recibe el aviso aunque él haya hecho el cambio', function () {
    $o = noEnReparacion();

    noCambiar($o, 'listo_para_retirar', $this->admin);

    expect(noAvisados($o))->toBe([$this->admin->id]);
});

// ------------------------------------------------------------------ Generación

test('avisa por cada ruta que deja la orden lista', function (string $ruta, array $datos) {
    $tecnico = e17Usuario('tecnico');
    $vendedor = e17Usuario('vendedor');
    $o = noEnReparacion(['tecnico_id' => $tecnico->id]);

    noComo($tecnico)->post(route($ruta, $o), $datos)->assertSessionHasNoErrors();

    expect($o->fresh()->estado)->toBe('listo_para_retirar')
        ->and(noAvisados($o))->toBe(noIds($this->admin, $vendedor));
})->with([
    'cambio de estado' => ['panel.ordenes.estado', ['estado' => 'listo_para_retirar']],
    'botón «Orden lista»' => ['panel.ordenes.lista', []],
    'cierre del técnico' => ['panel.ordenes.cerrar', ['resultado' => 'ok', 'trabajo' => 'Cambio de pin de carga']],
]);

test('el aviso guarda número, cliente y equipo, queda sin leer y apunta al cambio de estado', function () {
    $o = noLista();

    $n = Notificacion::sole();
    $cambio = $o->historial()->where('estado_nuevo', 'listo_para_retirar')->sole();
    expect($n->datos)->toBe(['numero' => $o->numero, 'cliente' => 'Laura Gómez', 'equipo' => 'SAMSUNG Galaxy A13'])
        ->and($o->numero)->not->toBeEmpty()
        ->and($n->tipo)->toBe('orden_lista')
        ->and($n->orden_id)->toBe($o->id)
        ->and($n->historial_id)->toBe($cambio->id)
        ->and($n->leida_at)->toBeNull()
        ->and($n->created_at)->not->toBeNull();
});

test('las demás transiciones no avisan', function () {
    $vendedor = e17Usuario('vendedor');
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin);
    foreach (['en_reparacion', 'en_control_calidad', 'en_reparacion', 'sin_reparacion'] as $estado) {
        if ($o->fresh()->estado !== $estado) {
            noCambiar($o, $estado, $this->admin);
        }
    }

    expect($o->fresh()->estado)->toBe('sin_reparacion')
        // Solo la respuesta del cliente al presupuesto, que es un aviso aparte.
        ->and(Notificacion::query()->pluck('tipo')->unique()->all())->toBe(['presupuesto_aprobado'])
        ->and(noLatido($vendedor))->toBe(1);
});

test('una orden que ya estaba lista no genera avisos, y volver a marcarla tampoco los repite', function () {
    $anterior = noEnReparacion();
    $anterior->forceFill(['estado' => 'listo_para_retirar'])->save(); // como las órdenes previas a la migración

    noComo($this->admin)->post(route('panel.ordenes.estado', $anterior), ['estado' => 'listo_para_retirar'])->assertSessionHasErrors('estado');
    expect(Notificacion::count())->toBe(0);

    $o = noLista();
    noComo($this->admin)->post(route('panel.ordenes.lista', $o))->assertSessionHasErrors('estado');
    expect(noAvisados($o))->toBe([$this->admin->id]);
});

test('repetir el mismo cambio de estado no duplica avisos', function () {
    e17Usuario('vendedor');
    $o = noLista();
    $cambio = $o->historial()->where('estado_nuevo', 'listo_para_retirar')->sole();

    Notificaciones::alCambiarEstado($o, 'en_reparacion', $cambio, $this->admin);

    expect(Notificacion::count())->toBe(2);
    // La base también lo impide.
    $n = noAviso($this->admin, $o);
    expect(fn () => Notificacion::create(['user_id' => $n->user_id, 'tipo' => $n->tipo, 'orden_id' => $n->orden_id, 'historial_id' => $n->historial_id, 'datos' => []]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('los datos iniciales de la demo se cargan sin avisos', function () {
    $o = noEnReparacion();

    RegistroActividad::sinRegistro(fn () => noCambiar($o, 'listo_para_retirar', $this->admin));

    expect($o->fresh()->estado)->toBe('listo_para_retirar')->and(Notificacion::count())->toBe(0);
});

// ------------------------------------------------------------------ Salir de «Listo para retirar»

test('al dejar de estar lista, sus avisos pendientes pasan a leídos y los de otras órdenes no', function (string $ruta, array $datos, string $estado) {
    $vendedor = e17Usuario('vendedor');
    $o = noLista();
    $otra = noLista();
    $leidaAntes = now()->subDay()->startOfSecond();
    noAviso($vendedor, $o)->update(['leida_at' => $leidaAntes]);

    noComo($this->admin)->post(route($ruta, $o), $datos)->assertSessionHasNoErrors();

    expect($o->fresh()->estado)->toBe($estado)
        ->and(noAviso($this->admin, $o)->leida_at)->not->toBeNull()
        ->and(noAviso($vendedor, $o)->leida_at->equalTo($leidaAntes))->toBeTrue() // la ya leída conserva su fecha
        ->and(Notificacion::where('orden_id', $otra->id)->whereNull('leida_at')->count())->toBe(2)
        ->and(Notificacion::where('orden_id', $o->id)->count())->toBe(2); // salir no crea ni borra
})->with([
    'vuelta a reparación' => ['panel.ordenes.estado', ['estado' => 'en_reparacion'], 'en_reparacion'],
    'excepción administrativa' => ['panel.ordenes.estado', ['estado' => 'en_diagnostico', 'excepcion' => true], 'en_diagnostico'],
    'entrega' => ['panel.ordenes.entrega', ['retirado_por' => 'Laura Gómez', 'conformidad' => true, 'pagos' => [['importe' => '90000', 'medio' => 'efectivo']]], 'entregado'],
]);

test('si vuelve a reparación y queda lista otra vez, hay un aviso nuevo sin leer', function () {
    $vendedor = e17Usuario('vendedor');
    $o = noLista();
    $primero = noAviso($vendedor, $o);

    noCambiar($o, 'en_reparacion', $this->admin);
    noCambiar($o, 'listo_para_retirar', $this->admin);

    $segundo = noAviso($vendedor, $o);
    expect(noAvisados($o))->toBe([$this->admin->id, $this->admin->id, $vendedor->id, $vendedor->id])
        ->and($segundo->historial_id)->not->toBe($primero->historial_id)
        ->and($segundo->leida_at)->toBeNull()
        ->and($primero->fresh()->leida_at)->not->toBeNull()
        ->and(noLatido($vendedor))->toBe(1);
});

test('si reingresa por garantía y la misma orden queda lista otra vez, hay un aviso nuevo', function () {
    $vendedor = e17Usuario('vendedor');
    $o = noLista();
    noComo($this->admin)->post(route('panel.ordenes.entrega', $o), [
        'retirado_por' => 'Laura Gómez', 'conformidad' => true, 'garantia_dias' => 30, 'pagos' => [['importe' => '90000', 'medio' => 'efectivo']],
    ])->assertSessionHasNoErrors();
    $this->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'Dejó de cargar otra vez'])->assertSessionHasNoErrors();
    expect(Notificacion::whereNull('leida_at')->count())->toBe(0);

    $this->post(route('panel.ordenes.estado', $o), ['estado' => 'en_diagnostico'])->assertSessionHasNoErrors();
    $this->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de flex (garantía)'])->assertSessionHasNoErrors();

    expect(OrdenReparacion::count())->toBe(1)
        ->and($o->fresh()->estado)->toBe('listo_para_retirar')
        ->and(Notificacion::where('user_id', $vendedor->id)->count())->toBe(2)
        ->and(Notificacion::where('user_id', $vendedor->id)->whereNull('leida_at')->count())->toBe(1);
});

// ------------------------------------------------------------------ Fallos

test('un fallo del aviso se reporta y no frena la orden', function () {
    Exceptions::fake();
    $o = noEnReparacion();
    $historial = $o->historial()->count();
    noRomperAvisos('falla simulada');

    noComo($this->admin)->post(route('panel.ordenes.estado', $o), ['estado' => 'listo_para_retirar'])->assertSessionHasNoErrors();

    expect($o->fresh()->estado)->toBe('listo_para_retirar')
        ->and($o->historial()->count())->toBe($historial + 1)
        ->and(Notificacion::count())->toBe(0);
    Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getMessage(), 'falla simulada'));
});

test('un interbloqueo en el aviso se propaga y revierte todo el cambio', function () {
    $o = noEnReparacion();
    $historial = $o->historial()->count();
    $cargos = DB::table('cliente_movimientos')->count();
    noRomperAvisos('deadlock detected');

    expect(fn () => noCambiar($o, 'listo_para_retirar', $this->admin))->toThrow(DeadlockException::class);

    expect($o->fresh()->estado)->toBe('en_reparacion')
        ->and($o->historial()->count())->toBe($historial)
        ->and(DB::table('cliente_movimientos')->count())->toBe($cargos)
        ->and(Notificacion::count())->toBe(0);
});

test('un interbloqueo informado por PostgreSQL en español también revierte todo el cambio', function () {
    $o = noEnReparacion();
    $historial = $o->historial()->count();
    DB::listen(function ($consulta) {
        if (str_starts_with($consulta->sql, 'insert or ignore into "notificaciones"')) {
            $error = new class('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  se ha detectado un deadlock') extends PDOException
            {
                protected $code = '40P01';
            };
            throw new QueryException('pgsql', $consulta->sql, [], $error);
        }
    });

    expect(fn () => noCambiar($o, 'listo_para_retirar', $this->admin))->toThrow(QueryException::class, 'se ha detectado un deadlock');

    expect($o->fresh()->estado)->toBe('en_reparacion')
        ->and($o->historial()->count())->toBe($historial)
        ->and(Notificacion::count())->toBe(0);
});

test('el control de aislamiento del simulador no se silencia', function () {
    $o = noEnReparacion();
    DB::listen(function ($consulta) {
        if (str_starts_with($consulta->sql, 'insert or ignore into "notificaciones"')) {
            throw new AislamientoViolado('escritura bloqueada');
        }
    });

    expect(fn () => noCambiar($o, 'listo_para_retirar', $this->admin))->toThrow(AislamientoViolado::class, 'escritura bloqueada');

    expect($o->fresh()->estado)->toBe('en_reparacion')->and(Notificacion::count())->toBe(0);
});

test('si el fallo del aviso deshizo la transacción de la orden, se informa en lugar de darla por guardada', function () {
    // En la base demo: ahí la transacción es la de FlujoOrden, sin la que envuelve a cada test.
    PreparadorDemo::preparar();

    ModoDemo::usar(function () {
        $o = noEnReparacion();
        DB::unprepared("CREATE TRIGGER romper_todo BEFORE INSERT ON notificaciones BEGIN SELECT RAISE(ROLLBACK, 'transaccion perdida'); END");

        expect(fn () => noCambiar($o, 'listo_para_retirar', $this->admin))->toThrow(PDOException::class);

        expect($o->fresh()->estado)->toBe('en_reparacion');
    });
});

test('si el cambio de estado se revierte, no queda ningún aviso', function () {
    $o = noEnReparacion();

    expect(fn () => DB::transaction(function () use ($o) {
        noCambiar($o, 'listo_para_retirar', $this->admin);
        expect(Notificacion::count())->toBe(1); // dentro de la transacción ya estaba
        throw new RuntimeException('falla posterior');
    }))->toThrow(RuntimeException::class, 'falla posterior');

    expect($o->fresh()->estado)->toBe('en_reparacion')->and(Notificacion::count())->toBe(0);
});

// ------------------------------------------------------------------ Sin efectos sobre el resto

test('avisar no agrega ni cambia nada fuera de las notificaciones y no envía correos', function () {
    Mail::fake();
    Notification::fake();
    e17Usuario('vendedor');
    $conAviso = noEnReparacion();
    $sinAviso = noEnReparacion(); // control: el mismo cambio, sin la tabla de notificaciones
    $foto = fn () => collect(Schema::getTableListing(schemaQualified: false))->diff(['notificaciones'])
        ->mapWithKeys(fn ($t) => [$t => DB::table($t)->count()])->all()
        + ['$cuenta' => (float) DB::table('cliente_movimientos')->sum('importe'),
            '$caja' => (float) DB::table('caja_movimientos')->sum('importe'),
            '$stock' => (int) DB::table('articulos_inventario')->sum('stock')];
    $delta = function (OrdenReparacion $o) use ($foto) {
        $antes = $foto();
        noCambiar($o, 'listo_para_retirar', $this->admin);

        return array_filter(collect($foto())->map(fn ($v, $k) => $v - $antes[$k])->all());
    };

    $con = $delta($conAviso);
    expect(Notificacion::count())->toBe(2);
    noSinTabla();
    $sin = $delta($sinAviso);

    expect($con)->toBe($sin)
        ->and($con['orden_estados_historial'])->toBe(1) // exactamente una fila de historial
        ->and($con['$cuenta'])->toBe(90000.0) // el cargo del precio fijo, una sola vez
        ->and($con)->not->toHaveKeys(['caja_movimientos', 'orden_pagos', 'inventario_movimientos', '$stock']);
    Mail::assertNothingOutgoing();
    Notification::assertNothingSent();
});

// ------------------------------------------------------------------ Pantalla y JSON

test('el historial se pagina de a 20, del más nuevo al más viejo', function () {
    $vendedor = e17Usuario('vendedor');
    noVariosAvisos($vendedor, noEnReparacion(), 21);

    noComo($vendedor)->get(route('panel.notificaciones.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Notificaciones/Index')
            ->has('notificaciones.data', 20)->where('notificaciones.total', 21)->where('notificaciones.last_page', 2)
            ->where('notificaciones.data.0.numero', 'N-21')->where('sin_leer', 21)
            ->where('alcance', 'mias')->where('ve_todas', false));
    $this->get(route('panel.notificaciones.index', ['page' => 2]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->has('notificaciones.data', 1)->where('notificaciones.data.0.numero', 'N-1'));
});

test('la campanita recibe los 8 avisos más nuevos y el total sin leer, sin caché', function () {
    $vendedor = e17Usuario('vendedor');
    noVariosAvisos($vendedor, noEnReparacion(), 10);

    $r = noComo($vendedor)->getJson(route('panel.notificaciones.recientes'))->assertOk()->assertJsonPath('sin_leer', 10);

    expect($r->json('notificaciones.*.numero'))->toBe(['N-10', 'N-9', 'N-8', 'N-7', 'N-6', 'N-5', 'N-4', 'N-3'])
        ->and($r->headers->get('Cache-Control'))->toContain('no-store');
});

test('cada aviso se muestra con su orden, cliente, equipo y hora argentina', function () {
    $vendedor = e17Usuario('vendedor');
    $o = noEnReparacion();
    $this->travelTo(now()->setTimezone('UTC')->setDate(2027, 1, 10)->setTime(1, 30));
    noCambiar($o, 'listo_para_retirar', $this->admin);
    $n = noAviso($vendedor, $o);

    noComo($vendedor)->getJson(route('panel.notificaciones.recientes'))->assertOk()->assertExactJson([
        'notificaciones' => [[
            'id' => $n->id, 'orden_id' => $o->id, 'numero' => $o->numero, 'cliente' => 'Laura Gómez', 'equipo' => 'SAMSUNG Galaxy A13',
            'texto' => 'lista para retirar', 'leida' => false, 'fecha' => '09/01/2027 22:30', 'propia' => true, 'destinatario' => null,
        ]],
        'sin_leer' => 1,
    ]);
});

test('marcar una como leída devuelve las que quedan y repetirlo no cambia la fecha', function () {
    $vendedor = e17Usuario('vendedor');
    $o = noLista();
    $otra = noLista();
    $n = noAviso($vendedor, $o);

    noComo($vendedor)->postJson(route('panel.notificaciones.leida', $n->id))->assertOk()->assertExactJson(['sin_leer' => 1]);
    $leida = $n->fresh()->leida_at;
    expect($leida)->not->toBeNull()->and(noAviso($vendedor, $otra)->leida_at)->toBeNull();

    $this->travel(10)->minutes();
    $this->postJson(route('panel.notificaciones.leida', $n->id))->assertOk()->assertExactJson(['sin_leer' => 1]);
    expect($n->fresh()->leida_at->equalTo($leida))->toBeTrue();
});

test('marcar todas como leídas toca solo las propias, también para el programador', function (string $rol) {
    $usuario = e17Usuario($rol);
    $ajeno = e17Usuario('socio');
    noLista();
    noLista();

    noComo($usuario)->postJson(route('panel.notificaciones.leidas'))->assertOk()->assertExactJson(['sin_leer' => 0]);

    expect(Notificacion::where('user_id', $usuario->id)->whereNotNull('leida_at')->count())->toBe(2)
        ->and(Notificacion::whereIn('user_id', [$ajeno->id, $this->admin->id])->whereNull('leida_at')->count())->toBe(4);
})->with(['vendedor', 'admin_programador']);

test('el latido informa las pendientes propias de cada rol y baja al leerlas', function (string $rol) {
    $usuario = e17Usuario($rol);
    $o = noLista(['tecnico_id' => $usuario->id]);
    noLista(['tecnico_id' => $usuario->id]);
    expect(noLatido($usuario))->toBe(2);

    noComo($usuario)->postJson(route('panel.notificaciones.leida', noAviso($usuario, $o)->id))->assertOk();

    expect(noLatido($usuario))->toBe(1);
})->with(['admin_programador', 'socio', 'vendedor', 'asistente', 'tecnico']);

test('el aviso abre la ficha de la orden', function (string $rol) {
    $usuario = e17Usuario($rol);
    $o = noLista(['tecnico_id' => $usuario->id]);

    $id = noComo($usuario)->getJson(route('panel.notificaciones.recientes'))->assertOk()->json('notificaciones.0.orden_id');

    expect($id)->toBe($o->id);
    $this->get(route('panel.ordenes.show', $id))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Ordenes/Show')->where('orden.numero', $o->numero));
})->with(['admin_programador', 'socio', 'vendedor', 'asistente', 'tecnico']);

// ------------------------------------------------------------------ Permisos

test('un rol común no ve ni marca avisos ajenos, aunque pida los de todos', function (string $rol) {
    $usuario = e17Usuario($rol);
    $o = noLista(['tecnico_id' => $usuario->id]);
    $propio = noAviso($usuario, $o);
    $ajeno = noAviso($this->admin, $o);

    noComo($usuario)->get(route('panel.notificaciones.index', ['alcance' => 'todas']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('alcance', 'mias')->where('ve_todas', false)
            ->has('notificaciones.data', 1)->where('notificaciones.data.0.id', $propio->id));
    expect($this->getJson(route('panel.notificaciones.recientes'))->json('notificaciones.*.id'))->toBe([$propio->id]);
    $this->postJson(route('panel.notificaciones.leida', $ajeno->id))->assertNotFound();
    expect($ajeno->fresh()->leida_at)->toBeNull();
})->with(['socio', 'vendedor', 'asistente', 'tecnico']);

test('el programador consulta las de todos, con su destinatario, y puede marcar una ajena', function () {
    $vendedor = e17Usuario('vendedor', ['name' => 'Vera Vendedora']);
    $o = noLista();
    $ajena = noAviso($vendedor, $o);
    $propia = noAviso($this->admin, $o);

    noComo($this->admin)->get(route('panel.notificaciones.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('alcance', 'mias')->where('ve_todas', true)
            ->has('notificaciones.data', 1)->where('notificaciones.data.0.id', $propia->id));
    $r = $this->get(route('panel.notificaciones.index', ['alcance' => 'todas']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('alcance', 'todas')->where('notificaciones.total', 2)->where('sin_leer', 1));
    $filas = collect($r->viewData('page')['props']['notificaciones']['data'])->keyBy('id');
    expect($filas[$ajena->id])->toMatchArray(['propia' => false, 'destinatario' => 'Vera Vendedora'])
        ->and($filas[$propia->id])->toMatchArray(['propia' => true, 'destinatario' => null]);

    // Marca la ajena: su propio contador no cambia.
    $this->postJson(route('panel.notificaciones.leida', $ajena->id))->assertOk()->assertExactJson(['sin_leer' => 1]);
    expect($ajena->fresh()->leida_at)->not->toBeNull()->and($propia->fresh()->leida_at)->toBeNull();
});

test('con la vista de otro rol no se ofrecen las de los demás, pero el programador las sigue pudiendo ver y marcar', function () {
    $vendedor = e17Usuario('vendedor');
    $o = noLista();
    $ajena = noAviso($vendedor, $o);

    noComo($this->admin)->withSession(['vista_previa_rol' => 'socio'])->get(route('panel.notificaciones.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('alcance', 'mias')->where('ve_todas', false)
            ->has('notificaciones.data', 1)->where('notificaciones.data.0.id', noAviso($this->admin, $o)->id));
    $this->get(route('panel.notificaciones.index', ['alcance' => 'todas']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('notificaciones.total', 2));
    $this->postJson(route('panel.notificaciones.leida', $ajena->id))->assertOk();
    expect($ajena->fresh()->leida_at)->not->toBeNull();
});

test('marcar un aviso que no existe da 404', function () {
    noComo($this->admin)->postJson(route('panel.notificaciones.leida', 999))->assertNotFound();
});

test('sin sesión no se entra a las notificaciones', function () {
    $this->get(route('panel.notificaciones.index'))->assertRedirect(route('login'));
    $this->getJson(route('panel.notificaciones.recientes'))->assertUnauthorized();
    $this->postJson(route('panel.notificaciones.leidas'))->assertUnauthorized();
    $this->postJson(route('panel.notificaciones.leida', 1))->assertUnauthorized();
});

test('una cuenta sin rol recibe 403 en las notificaciones y 0 en el latido', function () {
    $sinRol = e17Usuario(null);
    noVariosAvisos($sinRol, noEnReparacion(), 1); // p. ej. de cuando tenía rol

    noComo($sinRol)->get(route('panel.notificaciones.index'))->assertForbidden();
    $this->getJson(route('panel.notificaciones.recientes'))->assertForbidden();
    $this->postJson(route('panel.notificaciones.leidas'))->assertForbidden();
    $this->postJson(route('panel.notificaciones.leida', Notificacion::sole()->id))->assertForbidden();
    expect(Notificacion::sole()->leida_at)->toBeNull()->and(noLatido($sinRol))->toBe(0);
});

// ------------------------------------------------------------------ Simulación

test('en simulación los avisos quedan en la demo y la base real no se toca', function () {
    $vendedor = e17Usuario('vendedor');
    PreparadorDemo::preparar();
    $this->admin->forceFill(['preferencias' => ['simulacion' => true]])->save();

    $numero = ModoDemo::usar(fn () => noLista()->numero);

    expect(Notificacion::count())->toBe(0)
        ->and(OrdenReparacion::count())->toBe(0)
        // Cuentas reales copiadas a la demo; los actores del simulador no reciben avisos.
        ->and(ModoDemo::usar(fn () => Notificacion::orderBy('user_id')->pluck('user_id')->all()))->toBe(noIds($this->admin, $vendedor));
    // El admin, en simulación, ve el de la demo. El vendedor, que trabaja en la real, ninguno.
    noComo($this->admin)->getJson(route('panel.notificaciones.recientes'))->assertOk()
        ->assertJsonCount(1, 'notificaciones')->assertJsonPath('notificaciones.0.numero', $numero);
    expect(noLatido($this->admin))->toBe(1)->and(noLatido($vendedor))->toBe(0);
});

test('un aviso real no aparece en simulación ni se marca desde ella', function () {
    PreparadorDemo::preparar();
    $o = noLista();
    $n = noAviso($this->admin, $o);
    $this->admin->forceFill(['preferencias' => ['simulacion' => true]])->save();

    noComo($this->admin)->getJson(route('panel.notificaciones.recientes'))->assertOk()->assertExactJson(['notificaciones' => [], 'sin_leer' => 0]);
    $this->postJson(route('panel.notificaciones.leida', $n->id))->assertNotFound();
    $this->postJson(route('panel.notificaciones.leidas'))->assertOk();

    expect($n->fresh()->leida_at)->toBeNull()
        ->and(ModoDemo::usar(fn () => Notificacion::count()))->toBe(0);
});

test('en la demo, una cuenta real todavía no copiada no recibe aviso ni frena la orden', function () {
    Exceptions::fake();
    PreparadorDemo::preparar();
    e17Usuario('vendedor'); // creada después de preparar la demo

    ModoDemo::usar(function () {
        $o = noLista();
        expect($o->estado)->toBe('listo_para_retirar')->and(noAvisados($o))->toBe([$this->admin->id]);
    });
    Exceptions::assertNothingReported();
});

// ------------------------------------------------------------------ Reseteo

test('el reseteo de órdenes cuenta y borra las notificaciones; el de ventas no las toca', function () {
    config(['reseteo.permitir_base_real' => true]);
    e17Usuario('vendedor');
    noLista();
    $fila = ['tabla' => 'notificaciones', 'cantidad' => 2];
    expect(ReseteoDatos::vistaPrevia(['ordenes']))->toContain($fila)
        ->and(ReseteoDatos::vistaPrevia(['ventas']))->not->toContain($fila);

    ReseteoDatos::ejecutar(['ventas'], $this->admin);
    expect(Notificacion::count())->toBe(2);

    $r = ReseteoDatos::ejecutar(['ordenes'], $this->admin);
    expect(Notificacion::count())->toBe(0)
        ->and($r['borrados']['notificaciones'])->toBe(2) // borradas de forma explícita, no por cascada
        ->and(OrdenReparacion::count())->toBe(0);
});

// ------------------------------------------------------------------ Sin la tabla

test('sin la tabla, la orden sigue su curso completo sin errores', function () {
    Exceptions::fake();
    $o = noEnReparacion();
    noSinTabla();

    noComo($this->admin)->post(route('panel.ordenes.lista', $o))->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar');
    $this->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura Gómez', 'conformidad' => true, 'pagos' => [['importe' => '90000', 'medio' => 'efectivo']]])
        ->assertSessionHasNoErrors();

    expect($o->fresh()->estado)->toBe('entregado');
    Exceptions::assertNothingReported();
});

test('sin la tabla, la campanita queda vacía y marcar da 404', function () {
    noSinTabla();

    expect(noLatido($this->admin))->toBe(0);
    $this->get(route('panel.notificaciones.index', ['alcance' => 'todas']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Notificaciones/Index')->has('notificaciones.data', 0)->where('notificaciones.total', 0)->where('sin_leer', 0));
    $this->getJson(route('panel.notificaciones.recientes'))->assertOk()->assertExactJson(['notificaciones' => [], 'sin_leer' => 0]);
    $this->postJson(route('panel.notificaciones.leidas'))->assertOk()->assertExactJson(['sin_leer' => 0]);
    $this->postJson(route('panel.notificaciones.leida', 1))->assertNotFound();
});

test('sin la tabla, el reseteo de órdenes funciona', function () {
    config(['reseteo.permitir_base_real' => true]);
    noEnReparacion();
    noSinTabla();

    ReseteoDatos::ejecutar(['ordenes'], $this->admin);

    expect(OrdenReparacion::count())->toBe(0);
});
