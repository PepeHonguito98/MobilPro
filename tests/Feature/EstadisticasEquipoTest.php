<?php

/**
 * Estadísticas por persona: el Inicio de cada uno (solo lo suyo) y la comparación del equipo (todos los que tienen rol;
 * importes solo con analisis.ver). Reparadas por tipo de trabajo (cuántos ISP), períodos y acciones sin el simulador.
 */

use App\Ai\Tools\Clini\ConsultarDesempeno;
use App\Models\OrdenReparacion;
use App\Models\User;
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
