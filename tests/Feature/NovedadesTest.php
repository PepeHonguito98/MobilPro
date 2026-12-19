<?php

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Support\Novedades\Catalogo;
use App\Support\Novedades\Novedades;
use App\Support\Permisos\Permisos;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

const NOVEDAD_CAJAS = '2026-12-codigos-caja';

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador');
    $this->tecnico = e17Usuario('tecnico');
});

test('el catálogo es válido: claves únicas, imágenes existentes, sectores y capacidades conocidos', function () {
    $claves = array_column(Catalogo::todas(), 'clave');
    expect($claves)->toBe(array_unique($claves));

    $rutas = collect(Route::getRoutes()->getRoutesByName())->keys()->all();
    foreach (Catalogo::todas() as $n) {
        expect($n['clave'])->toMatch('/^[a-z0-9-]+$/')
            ->and($n['fecha'])->toMatch('/^\d{4}-\d{2}-\d{2}$/')
            ->and($n['pasos'])->not->toBeEmpty();
        foreach ($n['sector'] === 'inicio' ? [Novedades::RUTA_INICIO] : $n['sector'] as $sector) {
            expect(collect($rutas)->contains(fn ($r) => Str::is($sector, $r)))->toBeTrue("Sector sin rutas: {$sector}");
        }
        foreach ([...$n['capacidades'], ...collect($n['pasos'])->pluck('capacidades')->filter()->flatten()->all()] as $capacidad) {
            expect(array_key_exists($capacidad, Permisos::CAPACIDADES))->toBeTrue("Capacidad desconocida: {$capacidad}");
        }
        foreach ($n['pasos'] as $p) {
            expect(file_exists(public_path($p['imagen'])))->toBeTrue("Falta la captura {$p['imagen']}");
        }
    }
});

test('desactivada no se muestra; activada se muestra una vez y al reactivarla de nuevo', function () {
    expect(Novedades::pendientes($this->programador, 'panel.inventario'))->toBe([]);

    Novedades::cambiar(NOVEDAD_CAJAS, true, $this->programador);
    expect(array_column(Novedades::pendientes($this->programador, 'panel.inventario'), 'clave'))->toBe([NOVEDAD_CAJAS]);

    $this->travel(1)->minutes();
    Novedades::marcarVistas($this->programador, [NOVEDAD_CAJAS]);
    expect(Novedades::pendientes($this->programador->fresh(), 'panel.inventario'))->toBe([]);

    $this->travel(1)->minutes();
    Novedades::cambiar(NOVEDAD_CAJAS, false, $this->programador);
    Novedades::cambiar(NOVEDAD_CAJAS, true, $this->programador);
    expect(array_column(Novedades::pendientes($this->programador->fresh(), 'panel.inventario'), 'clave'))->toBe([NOVEDAD_CAJAS]);
});

test('se muestra solo en su sector y a quien tiene la capacidad; los pasos con capacidad propia se omiten', function () {
    Novedades::cambiar(NOVEDAD_CAJAS, true, $this->programador);

    expect(Novedades::pendientes($this->programador, 'panel'))->toBe([])
        ->and(Novedades::pendientes($this->programador, 'panel.inventario.edit'))->toHaveCount(1)
        ->and(Novedades::pendientes($this->programador, 'panel.inventario')[0]['pasos'])->toHaveCount(4)
        // El técnico ve el inventario, pero no edita: solo las capturas de la tabla.
        ->and(Novedades::pendientes($this->tecnico, 'panel.inventario')[0]['pasos'])->toHaveCount(2);
});

test('la página lleva las pendientes y al cerrarlas quedan vistas', function () {
    Novedades::cambiar(NOVEDAD_CAJAS, true, $this->programador);

    $this->actingAs($this->tecnico)->get(route('panel.inventario'))
        ->assertInertia(fn (Assert $p) => $p->has('novedades', 1)->where('novedades.0.clave', NOVEDAD_CAJAS));

    $this->actingAs($this->tecnico)->post(route('panel.novedades.vistas'), ['claves' => [NOVEDAD_CAJAS, 'otra-que-no-existe']])->assertRedirect();

    expect(array_keys($this->tecnico->fresh()->preferencias['novedades']))->toBe([NOVEDAD_CAJAS]);
    $this->actingAs($this->tecnico)->get(route('panel.inventario'))
        ->assertInertia(fn (Assert $p) => $p->has('novedades', 0));
});

test('solo con «ajustes.sistema» se activan, y queda en la auditoría', function () {
    $this->actingAs($this->tecnico)->put(route('panel.ajustes.novedades', NOVEDAD_CAJAS), ['activa' => true])->assertForbidden();

    $this->actingAs($this->programador)->put(route('panel.ajustes.novedades', NOVEDAD_CAJAS), ['activa' => true])->assertRedirect();
    $this->actingAs($this->programador)->put(route('panel.ajustes.novedades', 'no-existe'), ['activa' => true])->assertNotFound();

    expect(Ajuste::leer(Novedades::AJUSTE)[NOVEDAD_CAJAS]['activa'])->toBeTrue()
        ->and(Auditoria::where('accion', 'novedad.activada')->count())->toBe(1);

    // La entidad auditada tiene clave numérica (auditoria.entidad_id es bigint en PostgreSQL); la novedad va en los datos.
    $registro = Auditoria::where('accion', 'novedad.activada')->sole();
    expect($registro->entidad_tipo)->toBe($this->programador->getMorphClass())
        ->and((int) $registro->entidad_id)->toBe($this->programador->id)
        ->and($registro->despues['novedad'])->toBe(NOVEDAD_CAJAS)
        ->and($registro->despues['activa'])->toBeTrue();
});

test('el menú de usuario trae todas las activas que puede ver', function () {
    Novedades::cambiar(NOVEDAD_CAJAS, true, $this->programador);
    Novedades::marcarVistas($this->tecnico, [NOVEDAD_CAJAS]);

    $this->actingAs($this->tecnico)->getJson(route('panel.novedades'))
        ->assertOk()->assertJsonCount(1)->assertJsonPath('0.clave', NOVEDAD_CAJAS);
});
