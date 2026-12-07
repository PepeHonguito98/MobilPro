<?php

/**
 * Etapa 20 — Modo simple / avanzado: preferencia guardada por usuario, compartida con las
 * páginas, y que NUNCA cambia permisos (las mismas capacidades y los mismos 403 en los dos
 * modos).
 */

use App\Support\Permisos\Permisos;
use App\Support\Preferencias\ModoVista;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
});

test('el modo se guarda por usuario, conserva las otras preferencias y llega a las páginas', function () {
    $ana = e17Usuario('vendedor', ['preferencias' => ['simulacion' => false, 'vistas' => ['equipos' => 'extendida']]]);
    $beto = e17Usuario('vendedor');
    expect(ModoVista::de($ana))->toBe('avanzado'); // predeterminado: como se veía todo antes

    $this->actingAs($ana)->put(route('panel.preferencias.modo'), ['modo' => 'simple'])->assertSessionHasNoErrors()->assertRedirect();
    $ana->refresh();
    expect(ModoVista::de($ana))->toBe('simple')
        ->and($ana->preferencias['vistas']['equipos'])->toBe('extendida')
        ->and(ModoVista::de($beto->fresh()))->toBe('avanzado');

    $this->actingAs($ana)->get(route('panel'))->assertInertia(fn (Assert $p) => $p->where('modo', 'simple'));
    auth()->forgetGuards();
    $this->actingAs($beto->fresh())->get(route('panel'))->assertInertia(fn (Assert $p) => $p->where('modo', 'avanzado'));

    $this->actingAs($ana)->put(route('panel.preferencias.modo'), ['modo' => 'experto'])->assertSessionHasErrors('modo');
    expect(ModoVista::de($ana->fresh()))->toBe('simple');
});

test('el modo no cambia permisos: mismas capacidades y mismos 403 en simple y avanzado', function (string $rol) {
    $u = e17Usuario($rol);
    $antes = Permisos::capacidades($u);
    $rutas = ['panel.finanzas.caja', 'panel.contabilidad', 'panel.usuarios.index', 'panel.ajustes', 'panel.tablero', 'panel.rendimiento', 'panel.ventas.index'];
    $estados = fn () => collect($rutas)->mapWithKeys(fn ($r) => [$r => e17Estado($u, 'get', route($r))])->all();
    $enAvanzado = $estados();

    foreach (['simple', 'avanzado', 'simple'] as $modo) {
        ModoVista::guardar($u->fresh(), $modo);
        Permisos::olvidar($u);
        $u = $u->fresh();
        expect(Permisos::capacidades($u))->toBe($antes)
            ->and($estados())->toBe($enAvanzado);
    }
})->with(['socio', 'vendedor', 'tecnico', 'asistente']);

test('el modo simple no oculta datos del servidor: la página recibe lo mismo', function () {
    $socio = e17Usuario('socio');
    $props = function () use ($socio) {
        auth()->forgetGuards();
        $r = test()->actingAs($socio->fresh())->get(route('panel.finanzas.informes'));
        $r->assertOk();

        return array_keys($r->viewData('page')['props']);
    };
    $avanzado = $props();
    ModoVista::guardar($socio->fresh(), 'simple');
    expect($props())->toBe($avanzado);
});
