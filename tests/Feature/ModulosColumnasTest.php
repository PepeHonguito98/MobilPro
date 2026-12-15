<?php

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Inventario\CodigosTecnicos;
use App\Support\Inventario\ColumnasInventario;
use App\Support\Inventario\IntegridadInventario;
use App\Support\Inventario\NombreArticulo;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Listado de módulos: nombre desde el catálogo, columna "Modelos técnicos",
 * y columnas visibles con preferencias. (Activos: CompatibilidadesActivosTest.)
 */
beforeEach(function () {
    $this->user = User::factory()->create();
});

/** Dispositivo del catálogo con códigos (tipo => lista). */
function dispositivoCatalogo(string $marca, string $modelo, array $tecnicos = [], array $codenames = []): Dispositivo
{
    // Nace inactivo: "activo" es automático (ver CompatibilidadesActivosTest).
    $d = Dispositivo::create(['marca_id' => Marca::obtenerOCrear($marca)->id, 'modelo' => $modelo]);
    foreach ($tecnicos as $c) {
        $d->codigos()->create(['codigo' => $c, 'tipo' => 'tecnico']);
    }
    foreach ($codenames as $c) {
        // "tipo" no es asignable en masa (lo fija la importación): se fuerza para la prueba.
        $d->codigos()->make(['codigo' => $c])->forceFill(['tipo' => 'codename'])->save();
    }

    return $d;
}

/** Módulo del inventario compatible con los dispositivos dados. */
function modulo(array $dispositivos, array $datos = []): ArticuloInventario
{
    $a = ArticuloInventario::create(array_merge([
        'marca' => 'SAMSUNG', 'modelo' => 'A13/A23 ORIGINAL INTERNO', 'precio_venta' => 25000,
        'stock' => 4, 'stock_minimo' => 1, 'en_camino' => 0, 'activo' => true,
    ], $datos));
    $a->dispositivos()->attach(collect($dispositivos)->pluck('id')->all());

    return $a;
}

function cargado(ArticuloInventario $a): ArticuloInventario
{
    return $a->load(['dispositivos.marca', 'dispositivos.codigos', 'proveedores']);
}

function filasInventario($test, array $params = []): array
{
    return $test->actingAs($test->user)->get(route('panel.inventario', $params))->viewData('page')['props'];
}

// --- Nombre del artículo desde el catálogo -------------------------------------------------

test('el nombre se arma con la marca y el modelo comercial del catálogo, calidad y C/M', function () {
    $a13 = dispositivoCatalogo('SAMSUNG', 'Galaxy A13', ['SM-A135F']);
    $n = NombreArticulo::para(cargado(modulo([$a13], ['calidad' => 'OLED', 'con_marco' => true])));

    expect($n['texto'])->toBe('SAMSUNG Galaxy A13 OLED C/M')
        ->and($n['compatibles'][0]['marca'])->toBe('SAMSUNG')
        ->and($n['texto'])->not->toContain('SM-A135F') // nunca códigos técnicos en el nombre
        ->and($n['modelo_original'])->toBe('A13/A23 ORIGINAL INTERNO'); // el nombre interno no se pierde
});

test('con varios compatibles la marca se escribe una vez y el proveedor preferido va al final', function () {
    $a = modulo([dispositivoCatalogo('SAMSUNG', 'Galaxy A23'), dispositivoCatalogo('SAMSUNG', 'Galaxy A13')],
        ['calidad' => 'OLED', 'con_marco' => true, 'color' => 'azul']);
    $a->proveedores()->attach(Proveedor::firstOrCreate(['nombre' => 'ITECNICO'])->id, ['coste_usdt' => 10, 'preferido' => true]);

    expect(NombreArticulo::para(cargado($a))['texto'])->toBe('SAMSUNG Galaxy A13 / Galaxy A23 OLED C/M Azul · ITECNICO');
});

test('no repite la marca si el modelo ya la incluye y la repite al cambiar de marca', function () {
    $n = NombreArticulo::para(cargado(modulo([
        dispositivoCatalogo('REDMI', 'Redmi Note 8'),
        dispositivoCatalogo('XIAOMI', 'Mi 9'),
    ], ['marca' => 'XIAOMI'])));

    // Primero los compatibles de la marca del artículo (XIAOMI); "Redmi Note 8" ya dice su marca.
    expect($n['texto'])->toBe('XIAOMI Mi 9 / Redmi Note 8');
});

test('sin compatibilidades usa la marca y el nombre interno del artículo', function () {
    $a = ArticuloInventario::create(['marca' => 'HONOR', 'modelo' => 'X8B/200 LITE', 'precio_venta' => 1,
        'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0, 'calidad' => 'INCELL']);

    expect(NombreArticulo::para(cargado($a))['texto'])->toBe('HONOR X8B/200 LITE INCELL');
});

// --- Columna "Modelos técnicos" ------------------------------------------------------------

test('modelos técnicos: solo códigos técnicos de los compatibles, sin codenames ni repetidos', function () {
    $a13 = dispositivoCatalogo('SAMSUNG', 'Galaxy A13', ['SM-A135N', 'SM-A135F', 'SM-A135M'], ['a13']);
    $a23 = dispositivoCatalogo('SAMSUNG', 'Galaxy A23', ['SM-A235F'], ['a23']);
    dispositivoCatalogo('SAMSUNG', 'Galaxy A33', ['SM-A336B']); // no relacionado: no debe aparecer

    $codigos = CodigosTecnicos::de(cargado(modulo([$a13, $a23])), [$a13->id, $a23->id]);

    expect($codigos)->toBe(['SM-A135F', 'SM-A135M', 'SM-A135N', 'SM-A235F'])
        ->and($codigos)->not->toContain('A13')      // codename (se guarda en mayúsculas)
        ->and($codigos)->not->toContain('SM-A336B'); // de un dispositivo no relacionado
});

test('el listado trae los códigos en el orden del nombre (el buscado primero) y vacío si no hay', function () {
    $a13 = dispositivoCatalogo('SAMSUNG', 'Galaxy A13', ['SM-A135F']);
    $a23 = dispositivoCatalogo('SAMSUNG', 'Galaxy A23', ['SM-A235F']);
    modulo([$a13, $a23]);
    ArticuloInventario::create(['marca' => 'ZTE', 'modelo' => 'BLADE SIN CATALOGO', 'precio_venta' => 1,
        'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0]);

    $porId = fn ($props) => collect($props['articulos']['data'])->keyBy('marca');

    $r = $porId(filasInventario($this, ['buscar' => 'a23']));
    expect($r['SAMSUNG']['codigos_tecnicos'])->toBe(['SM-A235F', 'SM-A135F'])
        ->and($r['SAMSUNG']['nombre']['texto'])->toBe('SAMSUNG Galaxy A23 / Galaxy A13'); // los demás siguen visibles

    $r = $porId(filasInventario($this));
    expect($r['ZTE']['codigos_tecnicos'])->toBe([]); // la tabla muestra "—"
});

test('la columna se actualiza sola cuando cambian las compatibilidades o los códigos', function () {
    $a13 = dispositivoCatalogo('SAMSUNG', 'Galaxy A13', ['SM-A135F']);
    $a = modulo([$a13]);
    $codigos = fn () => filasInventario($this)['articulos']['data'][0]['codigos_tecnicos'];

    expect($codigos())->toBe(['SM-A135F']);

    $a13->codigos()->create(['codigo' => 'SM-A135M']);
    expect($codigos())->toBe(['SM-A135F', 'SM-A135M']);

    $a->dispositivos()->sync([dispositivoCatalogo('SAMSUNG', 'Galaxy A23', ['SM-A235F'])->id]);
    expect($codigos())->toBe(['SM-A235F']);
});

// --- Columnas visibles ------------------------------------------------------------------------

test('el listado ofrece las columnas disponibles y, sin preferencia guardada, las predeterminadas (más costo y ganancia, fijas)', function () {
    // El usuario sin rol actúa como Programador: ve costos, así que costo y ganancia se muestran siempre.
    $this->actingAs($this->user)->get(route('panel.inventario'))
        ->assertInertia(fn (Assert $p) => $p->component('Inventario/Index')
            ->where('columnas.obligatoria', 'articulo')
            ->where('columnas.visibles', ColumnasInventario::limpiar([...ColumnasInventario::PREDETERMINADAS, 'costo', 'ganancia']))
            ->where('columnas.disponibles', collect(ColumnasInventario::COLUMNAS)
                ->map(fn ($t, $c) => ['clave' => $c, 'titulo' => $t] + (in_array($c, ['costo', 'ganancia'], true) ? ['fija' => true] : []))
                ->values()->all()));
});

test('las columnas elegidas se guardan por usuario y se recuerdan en la próxima visita', function () {
    $this->actingAs($this->user)
        ->from(route('panel.inventario', ['buscar' => 'a13', 'page' => 1]))
        ->put(route('panel.preferencias.columnas-inventario'), ['columnas' => ['color', 'modelos_tecnicos', 'precio']])
        ->assertRedirect(route('panel.inventario', ['buscar' => 'a13', 'page' => 1])); // vuelve a la misma vista

    // Orden de la tabla y "articulo" siempre incluida.
    $esperadas = ['articulo', 'modelos_tecnicos', 'precio', 'color'];
    expect($this->user->fresh()->preferencias['columnas']['inventario'])->toBe($esperadas);

    // Se muestran las elegidas más costo y ganancia (fijas para quien ve costos).
    $this->actingAs($this->user)->get(route('panel.inventario'))
        ->assertInertia(fn (Assert $p) => $p->where('columnas.visibles', ['articulo', 'modelos_tecnicos', 'precio', 'costo', 'ganancia', 'color']));

    // Otro usuario no se ve afectado.
    $otro = User::factory()->create();
    $this->actingAs($otro)->get(route('panel.inventario'))
        ->assertInertia(fn (Assert $p) => $p->where('columnas.visibles', ColumnasInventario::limpiar([...ColumnasInventario::PREDETERMINADAS, 'costo', 'ganancia'])));
});

test('no se puede ocultar Artículo ni guardar columnas desconocidas; ocultar no toca los datos', function () {
    $a = modulo([dispositivoCatalogo('SAMSUNG', 'Galaxy A13')]);
    $huella = IntegridadInventario::huella();

    $this->actingAs($this->user)->put(route('panel.preferencias.columnas-inventario'), ['columnas' => []])
        ->assertSessionHasNoErrors();
    expect($this->user->fresh()->preferencias['columnas']['inventario'])->toBe(['articulo']);

    $this->actingAs($this->user)->put(route('panel.preferencias.columnas-inventario'), ['columnas' => ['precio', 'clave_mala']])
        ->assertSessionHasErrors('columnas.1');
    expect($this->user->fresh()->preferencias['columnas']['inventario'])->toBe(['articulo']);

    expect(IntegridadInventario::huella())->toBe($huella)
        ->and($a->dispositivos()->count())->toBe(1);
});

test('las columnas no alteran la búsqueda, los filtros ni la paginación', function () {
    foreach (range(1, 12) as $i) {
        modulo([dispositivoCatalogo('SAMSUNG', "Galaxy A{$i}0")], ['modelo' => "A{$i}0", 'stock' => $i % 2]);
    }
    ColumnasInventario::guardar($this->user, ['articulo']); // casi todo oculto

    $r = filasInventario($this, ['buscar' => 'galaxy', 'estado' => 'sin_stock', 'por_pagina' => 10, 'page' => 1]);

    expect($r['articulos']['total'])->toBe(6)
        ->and($r['articulos']['data'])->toHaveCount(6)
        ->and($r['articulos']['data'][0])->toHaveKeys(['precio', 'stock', 'codigos_tecnicos']) // los datos siguen llegando
        ->and($r['columnas']['visibles'])->toBe(['articulo', 'costo', 'ganancia']); // costo y ganancia no se ocultan

    $r = filasInventario($this, ['por_pagina' => 10, 'page' => 2]);
    expect($r['articulos']['current_page'])->toBe(2)->and($r['articulos']['data'])->toHaveCount(2);
});

test('un invitado no puede guardar preferencias', function () {
    $this->put(route('panel.preferencias.columnas-inventario'), ['columnas' => ['precio']])
        ->assertRedirect(route('login'));
});
