<?php

/**
 * Estadísticas por persona: el Inicio de cada uno (solo lo suyo) y la comparación del equipo (todos los que tienen rol;
 * importes solo con analisis.ver). Reparadas por tipo de trabajo (cuántos ISP), períodos y acciones sin el simulador.
 */

use App\Ai\Tools\Clini\ConsultarDesempeno;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Ordenes\TrabajoTecnico;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\Tools\Request;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->tomas = e17Usuario('tecnico', ['name' => 'Tomás']);
    $this->teo = e17Usuario('tecnico', ['name' => 'Teo']);
});

/** Orden cerrada por $u con esos tipos de trabajo: reparada (OK) o sin reparación. */
function eeCerrada(User $u, array $tipos, bool $reparada = true, $cuando = null): OrdenReparacion
{
    $o = e17Orden();
    DB::table('orden_tipo_trabajo')->where('orden_id', $o->id)->delete();
    foreach ($tipos as $t) {
        DB::table('orden_tipo_trabajo')->insert(['orden_id' => $o->id, 'tipo_trabajo_id' => DB::table('tipos_trabajo')->where('nombre', $t)->value('id')]);
    }
    DB::table('orden_estados_historial')->insert(['orden_id' => $o->id, 'estado_anterior' => 'en_reparacion', 'estado_nuevo' => $reparada ? 'listo_para_retirar' : 'sin_reparacion',
        'user_id' => $u->id, 'observacion' => $reparada ? TrabajoTecnico::PREFIJO_OK.': hecho' : 'Placa en corto', 'created_at' => $cuando ?? now(), 'updated_at' => $cuando ?? now()]);

    return $o;
}

function eeEquipo(User $u, array $consulta = []): array
{
    auth()->forgetGuards();

    return test()->actingAs($u)->get(route('panel.estadisticas.equipo', $consulta))->assertOk()->viewData('page')['props'];
}

test('cuenta las reparadas de cada técnico por tipo de trabajo: cuántos ISP hizo cada uno', function () {
    eeCerrada($this->tomas, ['ISP']);
    eeCerrada($this->tomas, ['ISP', 'Cambio de módulo']);
    eeCerrada($this->tomas, ['Cambio de módulo']);
    eeCerrada($this->teo, ['ISP'], reparada: false); // sin reparación: no cuenta como ISP hecho

    $p = eeEquipo($this->tomas);
    $tomas = collect($p['datos']['personas'])->firstWhere('id', $this->tomas->id);
    $teo = collect($p['datos']['personas'])->firstWhere('id', $this->teo->id);
    expect($tomas['reparadas'])->toBe(3)->and($tomas['por_tipo'])->toBe(['ISP' => 2, 'Cambio de módulo' => 2])
        ->and($teo['reparadas'])->toBe(0)->and($teo['no_reparadas'])->toBe(1)->and($teo['por_tipo'])->toBe([])
        ->and($p['datos']['tipos'])->toBe(['ISP' => 2, 'Cambio de módulo' => 2])
        ->and($p['tipos_trabajo'])->toContain('ISP');
});

test('todos los que tienen rol ven la comparación; los importes, solo con analisis.ver', function () {
    $p = eeEquipo($this->tomas);
    expect($p['importes'])->toBeFalse()->and($p['indicadores'])->not->toHaveKey('vendido')->not->toHaveKey('cobrado')
        ->and(collect($p['datos']['personas'])->every(fn ($x) => ! array_key_exists('vendido', $x) && ! array_key_exists('ticket', $x) && ! array_key_exists('vendido', $x['anterior'])))->toBeTrue();

    $socio = eeEquipo(e17Usuario('socio'));
    expect($socio['importes'])->toBeTrue()->and($socio['indicadores'])->toHaveKey('vendido')
        ->and(collect($socio['datos']['personas'])->firstWhere('id', $this->tomas->id)['vendido'])->toBe('0.00');

    foreach (['vendedor', 'asistente'] as $rol) {
        eeEquipo(e17Usuario($rol));
    }
    $this->actingAs(e17Usuario(null))->get(route('panel.estadisticas.equipo'))->assertForbidden();
});

test('el período filtra por fecha y compara con el anterior; las acciones del simulador no cuentan', function () {
    eeCerrada($this->tomas, ['ISP'], cuando: now()->subMonths(2));
    eeCerrada($this->tomas, ['FRP']);
    DB::table('actividades')->insert([
        ['user_id' => $this->tomas->id, 'actor' => 'Tomás', 'modulo' => 'ordenes', 'accion' => 'x', 'nivel' => 'info', 'titulo' => 'Real', 'simulada' => false, 'solo_admin' => false, 'created_at' => now()],
        ['user_id' => $this->tomas->id, 'actor' => 'Tomás', 'modulo' => 'ordenes', 'accion' => 'x', 'nivel' => 'info', 'titulo' => 'Simulada', 'simulada' => true, 'solo_admin' => false, 'created_at' => now()],
    ]);

    $mes = collect(eeEquipo($this->tomas)['datos']['personas'])->firstWhere('id', $this->tomas->id);
    expect($mes['reparadas'])->toBe(1)->and($mes['por_tipo'])->toBe(['FRP' => 1])->and($mes['acciones'])->toBe(1)->and($mes['por_modulo'])->toBe(['ordenes' => 1]);

    $rango = ['desde' => now('America/Argentina/Buenos_Aires')->subMonths(3)->format('Y-m-d'), 'hasta' => now('America/Argentina/Buenos_Aires')->format('Y-m-d')];
    $todo = eeEquipo($this->tomas, $rango);
    expect(collect($todo['datos']['personas'])->firstWhere('id', $this->tomas->id)['por_tipo'])->toBe(['ISP' => 1, 'FRP' => 1])
        ->and($todo['filtros']['agrupar'])->toBe('mes');
});

test('el Inicio muestra a cada uno solo lo suyo: hoy, semana y mes', function () {
    eeCerrada($this->tomas, ['ISP']);
    eeCerrada($this->teo, ['Cambio de batería']);

    $b = $this->actingAs($this->tomas)->get(route('panel'))->assertOk()->viewData('page')['props']['panel']['bloques']['mis_estadisticas'];
    expect($b['hoy']['reparadas'])->toBe(1)->and($b['semana']['reparadas'])->toBe(1)->and($b['mes']['reparadas'])->toBe(1)
        ->and($b['tipos_mes'])->toBe(['ISP' => 1])->and($b['taller'])->toBeTrue()->and($b['hoy'])->not->toHaveKey('vendido')
        ->and(collect($b['serie'])->flatMap(fn ($s) => array_keys($s['valores']['reparadas'] ?? []))->unique()->values()->all())->toBe([$this->tomas->id]);

    auth()->forgetGuards();
    $v = $this->actingAs(e17Usuario('vendedor'))->get(route('panel'))->assertOk()->viewData('page')['props']['panel']['bloques']['mis_estadisticas'];
    expect($v['ventas'])->toBeTrue()->and($v['taller'])->toBeFalse()->and($v['hoy']['vendido'])->toBe('0.00')->and($v['mes']['reparadas'])->toBe(0);
});

test('la migración del tipo ISP no lo duplica', function () {
    (include database_path('migrations/2027_01_23_100000_tipo_trabajo_isp.php'))->up();
    expect(DB::table('tipos_trabajo')->where('nombre', 'ISP')->count())->toBe(1)
        ->and(DB::table('tipos_trabajo')->where('nombre', 'ISP')->value('grupo'))->toBe('software');
});

test('Clini responde el desempeño individual y del equipo, con los permisos de quien pregunta', function () {
    eeCerrada($this->tomas, ['ISP']);
    eeCerrada($this->tomas, ['ISP', 'Cambio de módulo']);
    eeCerrada($this->teo, ['FRP']);
    $socio = e17Usuario('socio');
    $preguntar = fn (User $u, array $datos) => (string) (new ConsultarDesempeno($u, false))->handle(new Request($datos));

    $isp = $preguntar($socio, ['tipo_trabajo' => 'isp']);
    expect($isp)->toContain('- Tomás: 2')->toContain('- Teo: 0')->toContain('estadisticas-equipo');

    $tomas = $preguntar($socio, ['persona' => 'tomás']);
    expect($tomas)->toContain('Tomás (Técnico): Reparadas: 2 (0)')->toContain('ISP 2, Cambio de módulo 1')->not->toContain('Teo')
        ->and($preguntar($socio, ['persona' => 'nadie']))->toContain('No hay ningún empleado');

    // Sin «analisis.ver» no salen importes; sin Clini, no hay herramienta.
    expect((new ConsultarDesempeno(e17Usuario('tecnico'), false))->permitida())->toBeFalse()
        ->and($preguntar(e17Usuario('tecnico'), []))->toContain('no tiene permiso');
});

// ------------------------------------------------------------------ Sectores, detalle auditable, facturado y margen

/** Venta registrada por $u hoy, con una línea de $unidades a ese costo unitario (null = sin costo). */
function eeVenta(User $u, string $total, int $unidades = 1, ?string $costo = null): int
{
    $id = DB::table('ventas')->insertGetId(['numero' => 'VT-'.fake()->unique()->numerify('#####'), 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d H:i:s'),
        'user_id' => $u->id, 'subtotal' => $total, 'total' => $total, 'estado' => 'pagada', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('venta_detalles')->insert(['venta_id' => $id, 'producto_tipo' => 'articulo', 'producto_id' => 1, 'descripcion' => 'Funda',
        'cantidad' => $unidades, 'precio_unitario' => $total, 'subtotal' => $total, 'costo_unitario' => $costo]);

    return $id;
}

/** Entrega hoy de una orden reparada por $tecnico, con ese importe final. */
function eeEntregada(User $tecnico, string $importe): OrdenReparacion
{
    $o = e17Orden();
    $o->forceFill(['tecnico_id' => $tecnico->id, 'estado' => 'entregado'])->save();
    DB::table('orden_entregas')->insert(['orden_id' => $o->id, 'fecha' => now(), 'entregado_por' => $tecnico->id, 'retirado_por' => 'Cliente',
        'estado_final' => 'Reparado', 'importe_final' => $importe, 'importe_pagado' => $importe, 'saldo_pendiente' => 0, 'created_at' => now(), 'updated_at' => now()]);

    return $o;
}

function eeDetalle(User $u, array $consulta): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u)->getJson(route('panel.estadisticas.equipo.detalle', $consulta));
}

test('cada persona trae su sector y el estado del taller: pendientes, pendientes del período y listas de hoy', function () {
    $vendedora = e17Usuario('vendedor', ['name' => 'Vera']);
    $abierta = e17Orden();
    $abierta->forceFill(['tecnico_id' => $this->tomas->id, 'estado' => 'en_reparacion'])->save();
    $vieja = e17Orden();
    $vieja->forceFill(['tecnico_id' => $this->tomas->id, 'estado' => 'pendiente_reparacion', 'fecha_ingreso' => now()->subMonths(3)])->save();
    eeCerrada($this->tomas, ['ISP']); // pasó hoy a «Listo para retirar»
    eeVenta($vendedora, '1000.00', 3);

    $p = eeEquipo($this->tomas, ['sector' => 'tecnicos']);
    $personas = collect($p['datos']['personas'])->keyBy('id');
    expect($p['filtros']['sector'])->toBe('tecnicos')
        ->and($personas[$this->tomas->id])->toMatchArray(['sectores' => ['tecnicos'], 'pendientes' => 2, 'pendientes_periodo' => 1, 'listas_hoy' => 1])
        ->and($personas[$vendedora->id])->toMatchArray(['sectores' => ['vendedores'], 'ventas' => 1, 'unidades' => 3]);
});

test('el detalle de un número muestra exactamente los registros contados, con enlace a la orden', function () {
    $a = eeCerrada($this->tomas, ['ISP']);
    $b = eeCerrada($this->tomas, ['FRP']);
    eeCerrada($this->teo, ['ISP']);
    $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');

    $d = eeDetalle($this->tomas, ['indicador' => 'reparadas', 'desde' => $hoy, 'hasta' => $hoy, 'personas' => [$this->tomas->id]])->assertOk()->json();
    $persona = collect(eeEquipo($this->tomas)['datos']['personas'])->firstWhere('id', $this->tomas->id);
    expect($d['total'])->toBe($persona['reparadas'])->toBe(2)
        ->and(collect($d['filas'])->pluck('referencia.url')->sort()->values()->all())->toBe([route('panel.ordenes.show', $a->id), route('panel.ordenes.show', $b->id)])
        ->and($d['como'])->toContain('Reparación finalizada');

    // Los importes, solo con analisis.ver; sin rol, nada; un indicador inexistente, 404.
    eeDetalle($this->tomas, ['indicador' => 'vendido'])->assertForbidden();
    eeDetalle($this->tomas, ['indicador' => 'facturado_ordenes'])->assertForbidden();
    eeDetalle(e17Usuario(null), ['indicador' => 'reparadas'])->assertForbidden();
    eeDetalle($this->tomas, ['indicador' => 'inventado'])->assertNotFound();
});

test('lo facturado cuenta las órdenes al técnico que las reparó y el margen se calcula por persona', function () {
    $socio = e17Usuario('socio');
    $vendedora = e17Usuario('vendedor', ['name' => 'Vera']);
    eeEntregada($this->tomas, '30000.00');
    eeVenta($vendedora, '10000.00', 2, '3000.00');
    eeVenta($vendedora, '5000.00', 1); // sin costo: se informa, no se estima

    $p = eeEquipo($socio);
    $personas = collect($p['datos']['personas'])->keyBy('id');
    expect(Dinero::normalizar($personas[$this->tomas->id]['facturado_ordenes']))->toBe('30000.00')
        ->and(Dinero::normalizar($personas[$vendedora->id]['vendido']))->toBe('15000.00')
        ->and($p['datos']['margenes']['ordenes'][$this->tomas->id]['margen'])->toBe('30000.00')
        ->and($p['datos']['margenes']['ventas'][$vendedora->id])->toMatchArray(['ingreso' => '15000.00', 'costo' => '6000.00', 'margen' => '9000.00', 'cantidad' => 2])
        ->and($p['datos']['margenes']['sin_costo'])->toBe(1);

    $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
    $d = eeDetalle($socio, ['indicador' => 'facturado_ordenes', 'desde' => $hoy, 'hasta' => $hoy])->assertOk()->json();
    expect($d['total'])->toBe(1)->and(Dinero::normalizar((string) $d['suma']))->toBe('30000.00');

    // Sin analisis.ver no llegan ni lo facturado ni el margen.
    $t = eeEquipo($this->tomas);
    expect($t['datos']['margenes'])->toBeNull()
        ->and(collect($t['datos']['personas'])->every(fn ($x) => ! array_key_exists('facturado_ordenes', $x)))->toBeTrue();
});

test('los presupuestos aceptados llevan a su orden en el detalle', function () {
    $socio = e17Usuario('socio');
    $o = e17Orden();
    $cot = DB::table('orden_cotizaciones')->insertGetId(['orden_id' => $o->id, 'version' => 1, 'fecha' => now()->toDateString(), 'user_id' => $socio->id, 'estado' => 'aprobada', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('orden_autorizaciones')->insert(['cotizacion_id' => $cot, 'decision' => 'aprobada', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d H:i:s'), 'medio' => 'presencial', 'user_id' => $socio->id, 'created_at' => now(), 'updated_at' => now()]);
    $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');

    $d = eeDetalle($socio, ['indicador' => 'aceptados', 'desde' => $hoy, 'hasta' => $hoy])->assertOk()->json();
    expect($d['total'])->toBe(1)->and($d['filas'][0]['referencia']['url'])->toBe(route('panel.ordenes.show', $o->id))
        ->and(collect(eeEquipo($socio)['datos']['personas'])->firstWhere('id', $socio->id)['aceptados'])->toBe(1);
});
