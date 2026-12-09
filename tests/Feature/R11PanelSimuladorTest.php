<?php

/**
 * R11 — Panel integral definitivo del simulador.
 *
 * El Centro (/panel/simulacion/centro) se organiza en nueve pestañas; la elegida viaja en
 * ?pestana= y el servidor la valida. El JSON del panel flotante (GET /panel/simulacion) no cambia.
 * Las pruebas de contenido leen el código fuente (como MejorasRecepcionTest): verifican que cada
 * pestaña monte los componentes existentes y que no queden títulos numerados.
 */

use App\Http\Controllers\Panel\Simulacion\CorridasController;
use App\Support\Demo\PreparadorDemo;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    PreparadorDemo::preparar();
});

function r11Admin(bool $simulacion = true)
{
    $u = e17Usuario('admin_programador');
    $u->forceFill(['preferencias' => ['simulacion' => $simulacion]])->save();

    return $u->fresh();
}

/** Corrida en curso con reloj virtual (como b3Corrida, sin depender de otro archivo). */
function r11Corrida(): void
{
    $semana = array_fill_keys(range(1, 5), ['apertura' => '09:00', 'cierre' => '18:00']) + [6 => null, 7 => null];
    \App\Support\Demo\ModoDemo::usar(fn () => \App\Support\Simulacion\Corridas\Corridas::iniciar(\App\Support\Simulacion\Corridas\Corridas::crear([
        'nombre' => 'R11', 'inicio' => '2026-12-07T09:00', 'escenario' => 'jornada', 'velocidad' => 1, 'operaciones_por_hora' => 1, 'ritmo' => 'tiempo',
        'fuera_de_horario' => false, 'calendario' => ['semana' => $semana, 'feriados' => [], 'especiales' => []],
    ])));
}

/** Rutas del simulador: todo lo que cuelga de panel/simulacion más el interruptor de Preferencias. */
function r11Rutas(): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($r) => str_starts_with($r->uri(), 'panel/simulacion') || $r->uri() === 'panel/ajustes/simulacion')
        ->values()->all();
}

test('sin el permiso simulacion.usar el Centro y el JSON del panel flotante responden 403', function () {
    $this->sinRolImplicito();
    $tecnico = e17Usuario('tecnico');
    $tecnico->forceFill(['preferencias' => ['simulacion' => true]])->save();

    $this->actingAs($tecnico)->get('/panel/simulacion/centro')->assertForbidden();
    $this->actingAs($tecnico)->getJson('/panel/simulacion')->assertForbidden();
});

test('con permiso y simulación activa el Centro se renderiza con sus props', function () {
    $this->sinRolImplicito();
    $this->actingAs(r11Admin())->get('/panel/simulacion/centro')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Simulacion/Centro', false)
            ->where('disponible', true)->where('activa', true)->where('motivo', null)->where('pestana', 'general'));
});

test('con permiso pero sin simulación el Centro avisa que está inactiva', function () {
    $this->sinRolImplicito();
    $this->actingAs(r11Admin(false))->get('/panel/simulacion/centro')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Simulacion/Centro', false)
            ->where('disponible', false)->where('activa', false)->where('motivo', 'inactiva'));
});

test('la pestaña viaja en ?pestana= y el servidor solo acepta las nueve conocidas', function () {
    $this->sinRolImplicito();
    $admin = r11Admin();
    expect(CorridasController::PESTANAS)->toBe(['general', 'empleados', 'clientes', 'escenarios', 'tiempo', 'espectador', 'estadisticas', 'historial', 'puntos']);

    foreach (CorridasController::PESTANAS as $clave) {
        $this->actingAs($admin)->get("/panel/simulacion/centro?pestana={$clave}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('pestana', $clave));
    }
    foreach (['inexistente', '', 'EMPLEADOS'] as $mala) {
        $this->actingAs($admin)->get('/panel/simulacion/centro?pestana='.urlencode($mala))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('pestana', 'general'));
    }
    $this->actingAs($admin)->get('/panel/simulacion/centro?pestana[]=empleados')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('pestana', 'general'));
});

test('el Centro declara las nueve pestañas en el mismo orden que el servidor y guarda la elegida en la URL', function () {
    $tsx = file_get_contents(resource_path('js/pages/Simulacion/Centro.tsx'));
    preg_match_all('/\{ clave: "([a-z]+)", texto: "([^"]+)"/', $tsx, $m);
    expect($m[1])->toBe(CorridasController::PESTANAS);
    expect($m[2])->toBe(['Panel general', 'Empleados', 'Clientes', 'Escenarios', 'Tiempo', 'Espectador', 'Estadísticas', 'Historial', 'Puntos de control']);
    expect($tsx)->toContain('role="tablist"')->toContain('role="tab"')->toContain('role="tabpanel"')
        ->toContain('url.searchParams.set("pestana", clave)')->toContain('window.history.replaceState');
});

test('no queda ningún título numerado en el Centro ni en sus componentes', function () {
    foreach (['pages/Simulacion/Centro.tsx', 'components/simulacion/Negocio.tsx', 'components/simulacion/Personal.tsx',
        'components/simulacion/Informes.tsx', 'components/simulacion/Espectador.tsx'] as $f) {
        expect(preg_match('/titulo="\d+\./', file_get_contents(resource_path("js/{$f}"))))->toBe(0, $f);
    }
});

test('cada pestaña monta los componentes existentes que le corresponden', function () {
    $tsx = file_get_contents(resource_path('js/pages/Simulacion/Centro.tsx'));
    $esperado = [
        'general' => ['<SeccionMotor', '<SeccionCorrida', 'partes={["estado"]}'],
        'empleados' => ['<SeccionEmpleados', '<SeccionNomina'],
        'clientes' => ['partes={["clientes"]}'],
        'escenarios' => ['partes={["escenarios", "intervenciones"]}'],
        'tiempo' => ['<RelojSimulacion', '<SeccionCalendario', 'partes={["intervenciones"]}'],
        'espectador' => ['<SeccionEspectador'],
        'estadisticas' => ['<SeccionInformes'],
        'historial' => ['<SeccionHistorial', '<SeccionEventos'],
        'puntos' => ['<SeccionPuntos'],
    ];
    // Cada «case» del switch contiene sus componentes (hasta el break siguiente).
    foreach ($esperado as $clave => $piezas) {
        expect(preg_match('/case "'.$clave.'":(.*?)break;/s', $tsx, $bloque))->toBe(1, $clave);
        foreach ($piezas as $pieza) {
            expect($bloque[1])->toContain($pieza);
        }
    }
    expect(file_get_contents(resource_path('js/components/simulacion/Negocio.tsx')))->toContain('partes.includes("estado")')
        ->toContain('partes.includes("clientes")')->toContain('partes.includes("escenarios")')->toContain('partes.includes("intervenciones")');
});

test('el JSON del panel flotante sigue en GET /panel/simulacion y el panel enlaza al Centro', function () {
    $this->sinRolImplicito();
    $this->actingAs(r11Admin())->getJson('/panel/simulacion')->assertOk()
        ->assertJsonStructure(['motor', 'reloj', 'corrida', 'simulacion', 'escenarios', 'intervalos', 'eventos']);
    expect(route('panel.simulacion.estado', absolute: false))->toBe('/panel/simulacion');
    expect(file_get_contents(resource_path('js/components/simulacion/PanelSimulacion.tsx')))->toContain('route("panel.simulacion.centro")');
});

test('las 41 rutas del simulador exigen simulacion.usar y todas se usan desde la interfaz', function () {
    $rutas = r11Rutas();
    expect($rutas)->toHaveCount(41);
    $front = collect(\Illuminate\Support\Facades\File::allFiles(resource_path('js')))
        ->filter(fn ($f) => in_array($f->getExtension(), ['ts', 'tsx'], true) && ! str_contains($f->getPathname(), DIRECTORY_SEPARATOR.'actions'.DIRECTORY_SEPARATOR)
            && ! str_contains($f->getPathname(), DIRECTORY_SEPARATOR.'routes'.DIRECTORY_SEPARATOR))
        ->map(fn ($f) => $f->getContents())->implode("\n");
    $sinUso = [];
    foreach ($rutas as $r) {
        expect($r->gatherMiddleware())->toContain('can:simulacion.usar');
        $nombre = $r->getName();
        if (! str_contains($front, "\"{$nombre}\"") && ! str_contains($front, "'{$nombre}'")) {
            $sinUso[] = $nombre;
        }
    }
    // Ninguna ruta queda sin control: panel.ajustes.simulacion la usa Preferencias.tsx.
    expect($sinUso)->toBe([]);
});

test('el catálogo de condiciones entrega la clave en «valor» y un escenario armado con él se guarda (falla hallada en la prueba visual)', function () {
    $this->sinRolImplicito();
    $this->actingAs(r11Admin());
    r11Corrida();

    $cat = $this->getJson('/panel/simulacion/negocio')->assertOk()->json('catalogo.condiciones.condiciones');
    $claves = array_keys(\App\Support\Simulacion\Escenarios\CatalogoEscenarios::CONDICIONES);
    expect(array_column($cat, 'valor'))->toBe($claves);
    $porClave = collect($cat)->keyBy('valor');
    expect($porClave['promociones']['campo_valor'])->toBe('Descuento %');

    // Lo mismo que manda el formulario: el «valor» de cada opción elegida.
    $condiciones = collect(['temporada_alta', 'local_lleno', 'tipo_cambio', 'ausencia_empleados'])
        ->map(fn ($k) => ['tipo' => $porClave[$k]['valor'], 'intensidad' => 3, 'opcion' => $porClave[$k]['opciones'][0]['valor'] ?? null])->all();
    $this->postJson('/panel/simulacion/escenarios', ['nombre' => 'Combinado', 'condiciones' => $condiciones, 'prioridad' => 50, 'activo' => true])->assertOk();
});

test('el código de operación de un ciclo entra en la columna aunque la tarea tenga nombre largo (falla de PostgreSQL)', function () {
    $largo = 'empleado.control_calidad.inicio';
    expect(mb_strlen($largo))->toBeGreaterThan(30);
    expect(\App\Support\Simulacion\Motor\EjecutorCiclo::recortar($largo))->toBe('empleado.control_calidad.inici')
        ->and(\App\Support\Simulacion\Motor\EjecutorCiclo::recortar('empleado.venta'))->toBe('empleado.venta')
        ->and(\App\Support\Simulacion\Motor\EjecutorCiclo::recortar(null))->toBeNull();
    expect(file_get_contents(app_path('Support/Simulacion/Motor/EjecutorCiclo.php')))->toContain("'operacion' => self::recortar(");
});

test('el menú lateral tiene una entrada estable al Centro solo para quien tiene simulacion.usar', function () {
    $nav = file_get_contents(resource_path('js/layouts/admin/navigation.tsx'));
    expect(preg_match('/label: "Centro de simulación",\s*route: "panel\.simulacion\.centro",.*?capacidad: "simulacion\.usar"/s', $nav))->toBe(1);
});
