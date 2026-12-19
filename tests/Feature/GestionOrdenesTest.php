<?php

/**
 * Gestión de órdenes: buscador, «Orden abandonada», entrega del vendedor y toma de órdenes
 * (asistente y técnico sí, vendedor no).
 */

use App\Models\Cliente;
use App\Models\OrdenAsignacion;
use App\Models\OrdenReparacion;
use App\Support\Ordenes\TableroTaller;
use App\Support\Ordenes\Tecnicos;
use App\Support\Ordenes\VerificacionEquipo;
use App\Support\Permisos\Permisos;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->socio = e17Usuario('socio');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico');
    $this->asistente = e17Usuario('asistente');
});

/** Props de una pantalla vista por $u. */
function goProps($u, string $url): array
{
    auth()->forgetGuards();
    $props = [];
    test()->actingAs($u)->get($url)->assertOk()->assertInertia(function ($p) use (&$props) {
        $props = $p->toArray()['props'];
    });

    return $props;
}

/** Ids que devuelve el buscador de órdenes. */
function goBuscar($u, string $texto, array $filtros = []): array
{
    return array_column(goProps($u, route('panel.ordenes.index', ['buscar' => $texto] + $filtros))['ordenes']['data'], 'id');
}

function goPost($u, string $ruta, $orden, array $datos = [])
{
    auth()->forgetGuards();

    return test()->actingAs($u)->post(route($ruta, $orden), $datos);
}

function goEstado(OrdenReparacion $o, string $estado): OrdenReparacion
{
    $o->forceFill(['estado' => $estado])->save();

    return $o;
}

// ------------------------------------------------------------------ Buscador

test('el buscador encuentra por número, cliente, teléfono, modelo, IMEI y serie', function (string $texto) {
    $o = e17Orden($this->vendedor);
    $o->forceFill(['imei1' => '356789012345678', 'imei2' => '356789099999999', 'serie' => 'R58N30ABCDE'])->save();
    Cliente::query()->first()->contactos()->create(['tipo' => 'telefono', 'valor' => '11 2345-6789', 'principal' => true]);
    $texto = $texto === 'NUMERO' ? $o->numero : $texto;

    foreach ([$this->admin, $this->socio, $this->vendedor, $this->tecnico, $this->asistente] as $u) {
        expect(goBuscar($u, $texto))->toBe([$o->id]);
    }
})->with(['NUMERO', 'gómez', 'Laura Gómez', '1123456789', 'galaxy a13', 'samsung a13', '356789012345678', '356789099999999', 'r58n30']);

test('el buscador elige dónde buscar: por cliente, por orden o por equipo', function (string $texto, string $encuentra) {
    $o = e17Orden($this->vendedor);
    $o->forceFill(['imei1' => '356789012345678', 'serie' => 'R58N30ABCDE'])->save();
    Cliente::query()->first()->contactos()->create(['tipo' => 'telefono', 'valor' => '11 2345-6789', 'principal' => true]);
    $texto = $texto === 'NUMERO' ? $o->numero : $texto;

    foreach (['cliente', 'orden', 'equipo'] as $campo) {
        expect(goBuscar($this->vendedor, $texto, ['campo' => $campo]))->toBe($campo === $encuentra ? [$o->id] : []);
    }
    // «Todo» (y un valor desconocido) busca en las tres partes, como siempre.
    expect(goBuscar($this->vendedor, $texto, ['campo' => 'todo']))->toBe([$o->id])
        ->and(goBuscar($this->vendedor, $texto, ['campo' => 'cualquiera']))->toBe([$o->id]);
})->with([
    'número' => ['NUMERO', 'orden'],
    'apellido' => ['gómez', 'cliente'],
    'teléfono' => ['1123456789', 'cliente'],
    'modelo' => ['galaxy a13', 'equipo'],
    'IMEI' => ['356789012345678', 'equipo'],
    'serie' => ['r58n30', 'equipo'],
]);

test('buscando por número de orden alcanza con los últimos números', function () {
    $o = e17Orden($this->vendedor);
    $ultimo = (string) (int) substr($o->numero, -6);

    expect(goBuscar($this->vendedor, $ultimo, ['campo' => 'orden']))->toBe([$o->id])
        ->and(goProps($this->vendedor, route('panel.ordenes.index', ['buscar' => 'x', 'campo' => 'equipo']))['filtros']['campo'])->toBe('equipo');
});

test('las entregadas que coinciden se cuentan buscando en el mismo lugar', function () {
    goEstado(e17Orden($this->vendedor), 'entregado');

    $cuenta = fn (string $campo) => goProps($this->vendedor, route('panel.ordenes.index', ['buscar' => 'Galaxy', 'campo' => $campo]))['entregadas_coinciden'];
    expect($cuenta('equipo'))->toBe(1)->and($cuenta('cliente'))->toBe(0);
});

test('una búsqueda sin coincidencias no devuelve órdenes', function () {
    e17Orden($this->vendedor);

    expect(goBuscar($this->vendedor, 'motorola edge'))->toBe([]);
});

test('el buscador, en «Todas», encuentra la orden en cualquier estado', function (string $estado) {
    $o = goEstado(e17Orden($this->vendedor), $estado);

    expect(goBuscar($this->vendedor, 'Galaxy', ['vista' => 'todas']))->toBe([$o->id]);
})->with(array_keys(OrdenReparacion::ESTADOS));

test('buscando en «En el taller» no salen las entregadas ni las abandonadas: se cuentan para verlas en el historial', function (string $estado) {
    goEstado(e17Orden($this->vendedor), $estado);
    $abierta = e17Orden($this->vendedor);

    $props = goProps($this->vendedor, route('panel.ordenes.index', ['buscar' => 'Galaxy']));
    expect(array_column($props['ordenes']['data'], 'id'))->toBe([$abierta->id])
        ->and($props['entregadas_coinciden'])->toBe(1)
        ->and(goProps($this->vendedor, route('panel.ordenes.index', ['buscar' => 'motorola']))['entregadas_coinciden'])->toBe(0);
})->with(['entregado', 'abandonada']);

test('el buscador respeta los filtros elegidos', function () {
    $o = goEstado(e17Orden($this->vendedor), 'listo_para_retirar');

    expect(goBuscar($this->vendedor, 'Galaxy', ['estado' => 'abandonada']))->toBe([])
        ->and(goBuscar($this->vendedor, 'Galaxy', ['grupo' => 'listos']))->toBe([$o->id]);
});

// ------------------------------------------------------------------ Orden abandonada

test('abandonar una orden la deja registrada y con historial', function () {
    $o = e17Orden($this->vendedor);
    goPost($this->tecnico, 'panel.ordenes.estado', $o, ['estado' => 'abandonada', 'observacion' => 'Equipo antiguo'])->assertSessionHasNoErrors();

    $paso = $o->historial()->reorder()->latest('id')->first();
    expect($o->fresh()->estado)->toBe('abandonada')
        ->and([$paso->estado_anterior, $paso->estado_nuevo, $paso->user_id, $paso->observacion])->toBe(['recibido', 'abandonada', $this->tecnico->id, 'Equipo antiguo'])
        ->and(OrdenReparacion::ESTADOS['abandonada'])->toBe('Orden abandonada');
    foreach ([$this->admin, $this->socio, $this->vendedor, $this->tecnico, $this->asistente] as $u) {
        expect(goProps($u, route('panel.ordenes.show', $o))['orden']['estado_texto'])->toBe('Orden abandonada')
            ->and(goProps($u, route('panel.ordenes.index', ['estado' => 'abandonada']))['ordenes']['total'])->toBe(1);
    }
});

test('una abandonada no cuenta como trabajo pendiente ni como lista para retirar', function () {
    $o = e17Orden($this->vendedor);
    $o->forceFill(['estado' => 'abandonada', 'fecha_estimada' => now()->subDays(5), 'tecnico_id' => $this->tecnico->id])->save();

    $lista = goProps($this->tecnico, route('panel.ordenes.index'));
    expect($lista['ordenes']['total'])->toBe(0)
        ->and(array_sum(array_column($lista['indicadores'], 'cantidad')))->toBe(0)
        ->and(array_sum(array_column($lista['cargos'], 'cantidad')))->toBe(0)
        ->and($lista['atrasadas'])->toBe(0)
        ->and(TableroTaller::consulta()->count())->toBe(0)
        ->and(TableroTaller::misOrdenes($this->tecnico)['finalizadas'])->toBe([]);
    $tablero = goProps($this->tecnico, route('panel.tablero'));
    expect(array_sum(array_map('count', $tablero['sectores'])))->toBe(0)->and($tablero['disponibles'])->toBe(0);
});

test('una abandonada no se toma, no se trabaja y no se entrega', function () {
    $o = goEstado(e17Orden($this->vendedor), 'abandonada');
    goPost($this->tecnico, 'panel.ordenes.tomar', $o)->assertSessionHasErrors('orden');
    goPost($this->tecnico, 'panel.ordenes.diagnostico', $o, ['diagnostico' => 'Pin dañado'])->assertSessionHasErrors('diagnostico');
    goPost($this->vendedor, 'panel.ordenes.entrega', $o, ['retirado_por' => 'Laura', 'conformidad' => true])->assertSessionHasErrors('retirado_por');
    goPost($this->vendedor, 'panel.ordenes.aprobar', $o)->assertSessionHasErrors('orden');

    expect($o->fresh()->estado)->toBe('abandonada')->and($o->entrega()->exists())->toBeFalse();
});

test('el socio y el programador recuperan una abandonada; los demás, no', function () {
    $o = e17Orden($this->vendedor);
    goPost($this->tecnico, 'panel.ordenes.estado', $o, ['estado' => 'abandonada'])->assertSessionHasNoErrors();

    goPost($this->tecnico, 'panel.ordenes.estado', $o, ['estado' => 'recibido'])->assertSessionHasErrors('estado');
    goPost($this->vendedor, 'panel.ordenes.estado', $o, ['estado' => 'recibido'])->assertForbidden();
    goPost($this->asistente, 'panel.ordenes.estado', $o, ['estado' => 'recibido'])->assertForbidden();
    expect($o->fresh()->estado)->toBe('abandonada')
        ->and(goProps($this->tecnico, route('panel.ordenes.show', $o))['orden']['transiciones'])->toBe([]);

    goPost($this->socio, 'panel.ordenes.estado', $o, ['estado' => 'recibido'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('recibido');
    goPost($this->admin, 'panel.ordenes.estado', $o, ['estado' => 'abandonada'])->assertSessionHasNoErrors();
    goPost($this->admin, 'panel.ordenes.estado', $o, ['estado' => 'recibido'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('recibido')->and($o->historial()->where('estado_nuevo', 'abandonada')->count())->toBe(2);
});

test('una abandonada que estaba lista vuelve a lista y se puede entregar', function () {
    $o = goEstado(e17Orden($this->vendedor), 'listo_para_retirar');
    VerificacionEquipo::confirmar($o, $this->tecnico);
    goPost($this->admin, 'panel.ordenes.estado', $o, ['estado' => 'abandonada'])->assertSessionHasNoErrors();
    goPost($this->admin, 'panel.ordenes.estado', $o, ['estado' => 'en_reparacion'])->assertSessionHasErrors('estado');
    goPost($this->admin, 'panel.ordenes.estado', $o, ['estado' => 'listo_para_retirar'])->assertSessionHasNoErrors();
    goPost($this->vendedor, 'panel.ordenes.entrega', $o, ['retirado_por' => 'Laura', 'conformidad' => true])->assertSessionHasNoErrors();

    expect($o->fresh()->estado)->toBe('entregado');
});

test('una orden entregada o cancelada no pasa a abandonada', function (string $estado) {
    $o = goEstado(e17Orden($this->vendedor), $estado);
    goPost($this->admin, 'panel.ordenes.estado', $o, ['estado' => 'abandonada'])->assertSessionHasErrors('estado');

    expect($o->fresh()->estado)->toBe($estado);
})->with(['entregado', 'cancelado']);

// ------------------------------------------------------------------ Vendedor

test('el vendedor ve las listas para retirar y accede a la orden', function () {
    $o = goEstado(e17Orden($this->admin), 'listo_para_retirar');
    $lista = goProps($this->vendedor, route('panel.ordenes.index', ['grupo' => 'listos']));
    $ficha = goProps($this->vendedor, route('panel.ordenes.show', $o))['orden'];

    expect(array_column($lista['ordenes']['data'], 'id'))->toBe([$o->id])
        ->and(array_column(goProps($this->vendedor, route('panel'))['panel']['bloques']['para_entregar'], 'id'))->toBe([$o->id])
        ->and($ficha['cliente'])->toContain('Gómez')->and($ficha['equipo'])->toContain('A13')
        ->and($ficha['entregable'])->toBeTrue()->and($ficha['puede_tomar'])->toBeFalse();
});

test('el vendedor entrega una sola vez y queda registrado quién entregó', function () {
    $o = goEstado(e17Orden($this->admin), 'listo_para_retirar');
    $datos = ['retirado_por' => 'Laura Gómez', 'conformidad' => true];
    goPost($this->vendedor, 'panel.ordenes.entrega', $o, $datos)->assertSessionHasNoErrors();
    goPost($this->vendedor, 'panel.ordenes.entrega', $o, $datos)->assertSessionHasErrors('retirado_por');

    expect($o->fresh()->estado)->toBe('entregado')
        ->and($o->entrega()->count())->toBe(1)
        ->and($o->entrega()->first()->entregado_por)->toBe($this->vendedor->id)
        ->and($o->historial()->where('estado_nuevo', 'entregado')->count())->toBe(1);
});

test('el vendedor no toma, no diagnostica, no repara ni queda como técnico', function () {
    $o = e17Orden($this->admin);
    foreach ([['panel.ordenes.tomar', []], ['panel.ordenes.estado', ['estado' => 'en_diagnostico']],
        ['panel.ordenes.diagnostico', ['diagnostico' => 'Pin dañado']], ['panel.ordenes.lista', []], ['panel.ordenes.cerrar', []]] as [$ruta, $datos]) {
        goPost($this->vendedor, $ruta, $o, $datos)->assertForbidden();
    }
    // Liberar y retomar llegan al servicio (el vendedor gestiona las órdenes): sin técnico ni pausa no hay nada que hacer.
    goPost($this->vendedor, 'panel.ordenes.liberar', $o, [])->assertSessionHasErrors('orden');
    goPost($this->vendedor, 'panel.ordenes.retomar', $o, [])->assertSessionHasErrors('orden');
    goPost($this->vendedor, 'panel.ordenes.diagnostico-precio', $o, ['diagnostico' => 'Pin dañado'])->assertSessionHasErrors('diagnostico');
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->patch(route('panel.ordenes.datos', $o), ['tecnico_id' => $this->vendedor->id])->assertSessionHasErrors('tecnico_id');
    expect(fn () => Tecnicos::tomar($o, $this->vendedor))->toThrow(ValidationException::class);

    expect($o->fresh()->only(['estado', 'tecnico_id']))->toBe(['estado' => 'recibido', 'tecnico_id' => null]);
});

test('la vista simulada no le da al vendedor el permiso de tomar', function () {
    $o = e17Orden($this->admin);
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->put(route('panel.vista-previa-rol'), ['rol' => 'tecnico'])->assertRedirect();
    $this->post(route('panel.ordenes.tomar', $o))->assertForbidden();

    expect($o->fresh()->tecnico_id)->toBeNull();
});

// ------------------------------------------------------------------ Tomar órdenes

test('asistente, técnico, socio y programador toman una orden y queda en el historial', function (string $rol) {
    $u = $this->{$rol};
    $o = e17Orden($this->vendedor);
    expect(goProps($u, route('panel.ordenes.show', $o))['orden']['puede_tomar'])->toBeTrue();
    goPost($u, 'panel.ordenes.tomar', $o)->assertSessionHasNoErrors();

    $a = OrdenAsignacion::query()->where('orden_id', $o->id)->sole();
    expect($o->fresh()->tecnico_id)->toBe($u->id)->and([$a->accion, $a->tecnico_id, $a->user_id])->toBe(['tomar', $u->id, $u->id]);
})->with(['asistente', 'tecnico', 'socio', 'admin']);

test('el asistente toma la orden sin empezar la reparación y conserva sus pantallas', function () {
    // Con precio fijo, un técnico pasaría directo a «En reparación».
    $o = e17Orden($this->vendedor);
    goPost($this->asistente, 'panel.ordenes.tomar', $o)->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('en_diagnostico');
    goPost($this->asistente, 'panel.ordenes.estado', $o, ['estado' => 'en_reparacion'])->assertForbidden();

    $mias = goProps($this->asistente, route('panel.tablero', ['vista' => 'mias']));
    expect($mias['es_tecnico'])->toBeFalse()->and($mias['puede_tomar'])->toBeTrue()
        ->and(array_column($mias['mias']['a_cargo'], 'id'))->toBe([$o->id]);

    $otra = e17Orden($this->vendedor);
    goPost($this->tecnico, 'panel.ordenes.tomar', $otra)->assertSessionHasNoErrors();
    expect($otra->fresh()->estado)->toBe('en_reparacion');
});

test('dos personas no toman la misma orden', function () {
    $o = e17Orden($this->vendedor);
    $vieja = $o->fresh(); // la segunda persona todavía la ve libre
    goPost($this->asistente, 'panel.ordenes.tomar', $o)->assertSessionHasNoErrors();
    expect($vieja->tecnico_id)->toBeNull()->and(fn () => Tecnicos::tomar($vieja, $this->tecnico))->toThrow(ValidationException::class);

    expect($o->fresh()->tecnico_id)->toBe($this->asistente->id)->and(OrdenAsignacion::query()->where('orden_id', $o->id)->count())->toBe(1);
});

test('el programador conserva todas las capacidades y el resto de los roles no pierde ninguna', function () {
    expect(array_diff(array_keys(Permisos::CAPACIDADES), Permisos::capacidades($this->admin)))->toBe([])
        ->and(Permisos::capacidades($this->socio))->toContain('ordenes.tomar', 'ordenes.trabajar', 'ordenes.supervisar')
        ->and(Permisos::capacidades($this->tecnico))->toContain('ordenes.tomar', 'ordenes.trabajar')
        ->and(Permisos::capacidades($this->asistente))->toContain('ordenes.tomar', 'ordenes.entregar')->not->toContain('ordenes.trabajar')
        ->and(Permisos::capacidades($this->vendedor))->toContain('ordenes.entregar', 'ordenes.cobrar')->not->toContain('ordenes.tomar', 'ordenes.trabajar');
});
