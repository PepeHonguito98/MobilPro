<?php

/**
 * Pantalla Dispositivos: vista compacta / extendida, columnas de la tabla extendida
 * (preferencias por usuario) y separación del inventario comercial de equipos:
 * stock y precio van vacíos (null) y nunca salen de los módulos.
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\DispositivoCodigo;
use App\Models\Marca;
use App\Models\User;
use App\Support\Dispositivos\PreferenciasDispositivos;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
});

function dispositivoVista(string $marca, string $modelo, array $codigos = [], ?int $anio = null): Dispositivo
{
    $m = Marca::obtenerOCrear($marca);
    $d = Dispositivo::create(['marca_id' => $m->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe($marca, $modelo)]);
    $d->forceFill(['anio_lanzamiento' => $anio])->save(); // el año no es asignable en masa
    foreach ($codigos as $c) {
        DispositivoCodigo::forceCreate(['dispositivo_id' => $d->id, 'codigo' => $c, 'tipo' => 'tecnico']);
    }

    return $d;
}

test('por defecto la vista es compacta y la tabla extendida muestra todas las columnas', function () {
    dispositivoVista('SAMSUNG', 'Galaxy A13');

    $this->actingAs($this->user)->get(route('panel.dispositivos.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('preferencias.vista', 'compacta')
            ->where('preferencias.columnas.obligatoria', 'modelo')
            ->where('preferencias.columnas.visibles', ['marca', 'modelo', 'codigos', 'articulos', 'estado']));
});

test('cada fila trae el nombre con su marca y el stock comercial vacío, aunque tenga módulos con stock y precio', function () {
    $a13 = dispositivoVista('SAMSUNG', 'Galaxy A13', ['SM-A135F'], 2022);
    dispositivoVista('REDMI', 'Redmi Note 8');
    dispositivoVista('APPLE', 'iPhone 11');

    // Un módulo compatible con stock y precio: NO debe usarse como stock ni precio del equipo.
    $modulo = ArticuloInventario::create(['marca_id' => $a13->marca_id, 'precio_venta' => 25000, 'stock' => 7, 'stock_minimo' => 1, 'en_camino' => 3]);
    $modulo->guardarCompatibilidades($a13->id, []);

    $filas = collect($this->actingAs($this->user)->get(route('panel.dispositivos.index'))
        ->viewData('page')['props']['dispositivos']['data'])->keyBy('modelo');

    expect($filas['Galaxy A13']['nombre'])->toBe('SAMSUNG Galaxy A13')
        ->and($filas['Redmi Note 8']['nombre'])->toBe('Redmi Note 8') // ya dice la marca
        ->and($filas['iPhone 11']['nombre'])->toBe('iPhone 11')
        ->and($filas['Galaxy A13']['stock'])->toBeNull()
        ->and($filas['Galaxy A13']['stock_minimo'])->toBeNull()
        ->and($filas['Galaxy A13']['precio'])->toBeNull()
        // Los datos técnicos siguen completos (vista extendida).
        ->and($filas['Galaxy A13']['marca'])->toBe('SAMSUNG')
        ->and($filas['Galaxy A13']['anio'])->toBe(2022)
        ->and($filas['Galaxy A13']['codigos'])->toEqual(['SM-A135F'])
        ->and($filas['Galaxy A13']['activo'])->toBeTrue()
        ->and($filas['Galaxy A13']['articulos'])->toBe(1);
});

test('la vista elegida se guarda por usuario y se respeta en la próxima visita', function () {
    $this->actingAs($this->user)->from(route('panel.dispositivos.index', ['marca' => 1]))
        ->put(route('panel.preferencias.dispositivos'), ['vista' => 'extendida'])
        ->assertRedirect(route('panel.dispositivos.index', ['marca' => 1])); // vuelve con los mismos filtros

    $this->actingAs($this->user->fresh())->get(route('panel.dispositivos.index'))
        ->assertInertia(fn (Assert $page) => $page->where('preferencias.vista', 'extendida'));

    // Otro usuario sigue con la predeterminada.
    expect(PreferenciasDispositivos::vista(User::factory()->create()))->toBe('compacta');
});

test('la configuración de tabla guarda las columnas, siempre con el modelo, y no pisa la vista', function () {
    $this->actingAs($this->user)->put(route('panel.preferencias.dispositivos'), ['vista' => 'extendida']);
    $this->actingAs($this->user->fresh())->put(route('panel.preferencias.dispositivos'), ['columnas' => ['estado', 'marca']]);

    $u = $this->user->fresh();
    expect(PreferenciasDispositivos::columnas($u))->toBe(['marca', 'modelo', 'estado'])
        ->and(PreferenciasDispositivos::vista($u))->toBe('extendida')
        // Las columnas del inventario (Módulos) no se tocan.
        ->and($u->preferencias['columnas']['inventario'] ?? null)->toBeNull();
});

test('rechaza vistas y columnas desconocidas', function () {
    $this->put(route('panel.preferencias.dispositivos'), ['vista' => 'compacta'])->assertRedirect(route('login'));
    $this->actingAs($this->user)->put(route('panel.preferencias.dispositivos'), ['vista' => 'otra'])->assertSessionHasErrors('vista');
    $this->actingAs($this->user)->put(route('panel.preferencias.dispositivos'), ['columnas' => ['precio_modulo']])->assertSessionHasErrors('columnas.0');
});

test('búsqueda y filtros funcionan igual con cualquier vista, sin modificar dispositivos', function () {
    $a13 = dispositivoVista('SAMSUNG', 'Galaxy A13', ['SM-A135F'], 2022);
    dispositivoVista('MOTOROLA', 'moto g10', ['XT2127-2'], 2021);
    $antes = Dispositivo::with('codigos')->orderBy('id')->get()->toJson();

    foreach (['compacta', 'extendida'] as $vista) {
        $this->actingAs($this->user)->put(route('panel.preferencias.dispositivos'), ['vista' => $vista]);
        $this->user = $this->user->fresh();

        $ids = fn (array $p) => collect($this->actingAs($this->user)->get(route('panel.dispositivos.index', $p))
            ->viewData('page')['props']['dispositivos']['data'])->pluck('id')->all();

        expect($ids(['buscar' => 'SM-A135']))->toBe([$a13->id])
            ->and($ids(['marca' => $a13->marca_id]))->toBe([$a13->id])
            ->and($ids(['desde' => 2022]))->toBe([$a13->id]);
    }

    expect(Dispositivo::with('codigos')->orderBy('id')->get()->toJson())->toBe($antes);
});
