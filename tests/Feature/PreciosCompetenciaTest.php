<?php

/**
 * Precios de la competencia: Clini lee la lista (simulada), cada producto se cruza con el inventario, la lista queda con
 * su fecha, la diferencia se calcula solo en pesos y lo que no se encontró se corrige a mano. Permisos por capacidad.
 */

use App\Ai\Agents\LectorCargas;
use App\Ai\Tools\Clini\CompararCompetencia;
use App\Models\ArticuloInventario;
use App\Models\Competidor;
use App\Models\Dispositivo;
use App\Models\ListaCompetencia;
use App\Models\Marca;
use App\Models\PrecioCompetencia;
use Laravel\Ai\Tools\Request;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->socio = e17Usuario('socio');
    $a15 = Dispositivo::create(['marca_id' => Marca::obtenerOCrear('Samsung')->id, 'modelo' => 'Galaxy A15', 'clave' => Dispositivo::claveDe('Samsung', 'Galaxy A15')]);
    $this->nuestro = ArticuloInventario::create(['categoria' => 'modulo', 'marca' => 'Samsung', 'modelo' => 'A15', 'calidad' => 'OLED', 'precio_venta' => 40000,
        'stock' => 3, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
    $this->nuestro->dispositivos()->attach($a15->id, ['principal' => true]);
});

function pcLeido(array $cambios): array
{
    return $cambios + ['texto' => 'Modulo A15 OLED', 'marca' => 'Samsung', 'modelo' => 'A15', 'nombre' => null, 'categoria' => 'modulo', 'calidad' => 'OLED',
        'con_marco' => null, 'color' => null, 'cantidad' => null, 'costo' => '36000', 'moneda' => 'ARS'];
}

function pcSubir(array $renglones, array $datos = []): ListaCompetencia
{
    LectorCargas::fake([['proveedor' => null, 'comprobante' => null, 'renglones' => $renglones]])->preventStrayPrompts();
    test()->actingAs(test()->socio)->post(route('panel.competencia.store'), $datos + ['competidor' => 'Celu Centro', 'texto' => 'Modulo A15 OLED $36.000'])
        ->assertSessionHasNoErrors()->assertRedirect();

    return ListaCompetencia::query()->latest('id')->firstOrFail();
}

test('la lista se lee, se cruza con el inventario y muestra la diferencia en pesos', function () {
    $l = pcSubir([pcLeido([]), pcLeido(['texto' => 'Bateria iPhone 11', 'marca' => 'Apple', 'modelo' => 'iPhone 11', 'categoria' => 'bateria', 'calidad' => null, 'costo' => '15000']),
        pcLeido(['texto' => 'Modulo A15 OLED (dolares)', 'costo' => '30', 'moneda' => 'USD'])], ['fecha' => '2026-12-20']);
    expect($l->fecha->format('Y-m-d'))->toBe('2026-12-20')->and(Competidor::query()->sole()->nombre)->toBe('Celu Centro');
    LectorCargas::assertPrompted(fn ($p) => str_contains($p->prompt, 'lista de precios de venta de un comercio de la competencia'));

    $r = $this->actingAs($this->socio)->get(route('panel.competencia.show', $l))->assertOk();
    $precios = $r->viewData('page')['props']['precios'];
    expect($precios[0]['articulo']['id'])->toBe($this->nuestro->id)->and($precios[0]['diferencia'])->toBe('-10.0') // ellos 10 % más baratos
        ->and($precios[1]['coincidencia'])->toBe('nuevo')->and($precios[1]['diferencia'])->toBeNull()
        ->and($precios[2]['diferencia'])->toBeNull(); // en dólares no se compara

    // Otra lista del mismo competidor (sin distinguir mayúsculas) queda aparte, con su fecha.
    pcSubir([pcLeido(['costo' => '42000'])], ['competidor' => 'CELU CENTRO']);
    expect(Competidor::query()->count())->toBe(1)->and(ListaCompetencia::query()->count())->toBe(2);
});

test('lo que no se encontró se corrige a mano, y la lista se puede eliminar sin tocar el inventario', function () {
    $l = pcSubir([pcLeido(['texto' => 'Pantalla Samsung A15 original', 'modelo' => null, 'nombre' => 'Pantalla A15', 'calidad' => null])]);
    $p = PrecioCompetencia::query()->sole();
    $this->actingAs($this->socio)->put(route('panel.competencia.elegir', $p), ['articulo_id' => $this->nuestro->id])->assertSessionHasNoErrors();
    expect($p->fresh()->only(['articulo_inventario_id', 'coincidencia']))->toBe(['articulo_inventario_id' => $this->nuestro->id, 'coincidencia' => 'manual']);
    $this->actingAs($this->socio)->put(route('panel.competencia.elegir', $p), ['articulo_id' => null])->assertSessionHasNoErrors();
    expect($p->fresh()->coincidencia)->toBe('nuevo');

    $this->actingAs($this->socio)->delete(route('panel.competencia.destroy', $l))->assertRedirect(route('panel.competencia.index'));
    expect(ListaCompetencia::query()->count())->toBe(0)->and(PrecioCompetencia::query()->count())->toBe(0)
        ->and($this->nuestro->fresh()->only(['stock', 'precio_venta']))->toBe(['stock' => 3, 'precio_venta' => $this->nuestro->precio_venta]);
});

test('permisos: la ven quienes ven precios de venta; la cargan y corrigen quienes usan Clini', function () {
    $l = pcSubir([pcLeido([])]);
    $p = PrecioCompetencia::query()->sole();
    foreach (['vendedor', 'tecnico'] as $rol) {
        $u = e17Usuario($rol);
        $this->actingAs($u)->get(route('panel.competencia.index'))->assertOk();
        $this->actingAs($u)->get(route('panel.competencia.show', $l))->assertOk();
        $this->actingAs($u)->post(route('panel.competencia.store'), ['competidor' => 'X', 'texto' => 'y'])->assertForbidden();
        $this->actingAs($u)->put(route('panel.competencia.elegir', $p), ['articulo_id' => null])->assertForbidden();
        $this->actingAs($u)->delete(route('panel.competencia.destroy', $l))->assertForbidden();
    }
    $asistente = e17Usuario('asistente');
    $this->actingAs($asistente)->get(route('panel.competencia.index'))->assertForbidden();
    $this->actingAs($asistente)->get(route('panel.competencia.show', $l))->assertForbidden();
});

test('Clini compara con la lista más reciente de cada competidor', function () {
    pcSubir([pcLeido(['costo' => '50000'])], ['fecha' => '2026-12-01']);
    pcSubir([pcLeido([])], ['fecha' => '2026-12-20']);
    $r = (string) (new CompararCompetencia($this->socio, false))->handle(new Request(['buscar' => 'a15']));
    expect($r)->toContain('Celu Centro (lista del 20/12/2026)')->toContain('ARS 36000.00')->toContain('diferencia -10.0 %')->not->toContain('50000');
    expect((string) (new CompararCompetencia(e17Usuario('asistente'), false))->handle(new Request([])))->toContain('no tiene permiso');
});
