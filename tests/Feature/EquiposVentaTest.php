<?php

/**
 * Etapa 10 — inventario comercial de equipos (equipos_venta), independiente de los
 * módulos. También la prioridad de búsqueda del catálogo técnico (modelo antes que código).
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\DispositivoCodigo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Catalogo\Csv;
use App\Support\Catalogo\VerificadorRespaldo;
use App\Support\Equipos\ImportadorEquipos;
use App\Support\Equipos\PreferenciasEquipos;
use App\Support\Inventario\IntegridadInventario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
});

function dispositivoEquipo(string $marca, string $modelo, array $codigos = []): Dispositivo
{
    $m = Marca::obtenerOCrear($marca);
    $d = Dispositivo::create(['marca_id' => $m->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe($marca, $modelo)]);
    foreach ($codigos as $c) {
        DispositivoCodigo::forceCreate(['dispositivo_id' => $d->id, 'codigo' => $c, 'tipo' => 'tecnico']);
    }

    return $d;
}

function equipo(Dispositivo $d, array $datos = []): EquipoVenta
{
    return EquipoVenta::create(['dispositivo_id' => $d->id] + $datos);
}

function filasEquipos($test, array $params = []): array
{
    return $test->actingAs($test->user)->get(route('panel.equipos.index', $params))->viewData('page')['props']['equipos']['data'];
}

// --- Estructura y formulario -------------------------------------------------------

test('dos variantes del mismo modelo, nuevas y usadas, con precios distintos, conviven sin fusionarse', function () {
    $a57 = dispositivoEquipo('SAMSUNG', 'Galaxy A57 5G');

    foreach ([
        ['condicion' => 'nuevo', 'almacenamiento_gb' => 128, 'ram_gb' => 8, 'precio_venta' => 700000],
        ['condicion' => 'nuevo', 'almacenamiento_gb' => 256, 'ram_gb' => 8, 'precio_venta' => 800000],
        ['condicion' => 'usado', 'almacenamiento_gb' => 128, 'ram_gb' => 8, 'precio_venta' => 450000, 'bateria_porcentaje' => 88, 'estado_fisico' => 'Marcas leves'],
    ] as $datos) {
        $this->actingAs($this->user)->post(route('panel.equipos.store'), ['dispositivo_id' => $a57->id] + $datos)->assertSessionHasNoErrors();
    }

    expect(EquipoVenta::where('dispositivo_id', $a57->id)->count())->toBe(3);

    $filas = collect(filasEquipos($this))->keyBy(fn ($f) => $f['variante']);
    expect($filas->keys()->sort()->values()->all())->toBe(['128 GB · 8 GB RAM · Nuevo', '128 GB · 8 GB RAM · Usado', '256 GB · 8 GB RAM · Nuevo'])
        ->and($filas['256 GB · 8 GB RAM · Nuevo']['precio'])->toBe(800000.0)
        ->and($filas['128 GB · 8 GB RAM · Usado']['bateria'])->toBe(88)
        // Marca y modelo salen del catálogo técnico.
        ->and($filas['128 GB · 8 GB RAM · Nuevo']['nombre'])->toBe('SAMSUNG Galaxy A57 5G')
        ->and($filas['128 GB · 8 GB RAM · Nuevo']['marca'])->toBe('SAMSUNG');
});

test('no deja duplicar una variante nueva, pero sí registrar dos usados iguales', function () {
    $d = dispositivoEquipo('SAMSUNG', 'Galaxy A54 5G');
    $datos = ['dispositivo_id' => $d->id, 'condicion' => 'nuevo', 'almacenamiento_gb' => 256, 'ram_gb' => 8];
    $this->actingAs($this->user)->post(route('panel.equipos.store'), $datos)->assertSessionHasNoErrors();
    $this->actingAs($this->user)->post(route('panel.equipos.store'), $datos)->assertSessionHasErrors('dispositivo_id');

    $usado = ['condicion' => 'usado'] + $datos;
    $this->actingAs($this->user)->post(route('panel.equipos.store'), $usado)->assertSessionHasNoErrors();
    $this->actingAs($this->user)->post(route('panel.equipos.store'), $usado)->assertSessionHasNoErrors();

    expect(EquipoVenta::count())->toBe(3);
});

test('solo el modelo es obligatorio: lo demás queda vacío (sin informar), y stock vacío no es 0', function () {
    $d = dispositivoEquipo('MOTOROLA', 'moto g85');

    $this->actingAs($this->user)->post(route('panel.equipos.store'), [
        'dispositivo_id' => $d->id, 'condicion' => '', 'ram_gb' => '', 'almacenamiento_gb' => '', 'precio_venta' => '', 'stock' => '', 'stock_minimo' => '',
    ])->assertSessionHasNoErrors();
    $this->actingAs($this->user)->post(route('panel.equipos.store'), [])->assertSessionHasErrors('dispositivo_id');

    $e = EquipoVenta::sole();
    expect($e->stock)->toBeNull()->and($e->condicion)->toBeNull()->and($e->precio_venta)->toBeNull()->and($e->origen)->toBe('formulario')
        ->and($e->estadoStock())->toBe('sin_cargar');
});

test('colores del stock: verde, amarillo, rojo y gris (sin cargar ≠ 0), y sus filtros', function () {
    $d = dispositivoEquipo('APPLE', 'iPhone 13');
    $verde = equipo($d, ['almacenamiento_gb' => 128, 'stock' => 5, 'stock_minimo' => 2]);
    $amarillo = equipo($d, ['almacenamiento_gb' => 256, 'stock' => 2, 'stock_minimo' => 2]);
    $rojo = equipo($d, ['almacenamiento_gb' => 512, 'stock' => 0, 'stock_minimo' => 1]);
    $gris = equipo($d, ['almacenamiento_gb' => 64]);
    $verdeSinMinimo = equipo($d, ['almacenamiento_gb' => 1024, 'stock' => 1]);

    $estados = collect(filasEquipos($this))->pluck('estado', 'id');
    expect($estados[$verde->id])->toBe('disponible')
        ->and($estados[$amarillo->id])->toBe('bajo')
        ->and($estados[$rojo->id])->toBe('sin_stock')
        ->and($estados[$gris->id])->toBe('sin_cargar')
        ->and($estados[$verdeSinMinimo->id])->toBe('disponible');

    $ids = fn ($estado) => collect(filasEquipos($this, ['estado' => $estado]))->pluck('id')->sort()->values()->all();
    expect($ids('sin_cargar'))->toBe([$gris->id])
        ->and($ids('sin_stock'))->toBe([$rojo->id])
        ->and($ids('bajo'))->toBe([$amarillo->id])
        ->and($ids('disponible'))->toBe([$verde->id, $verdeSinMinimo->id]);
});

test('búsqueda por marca, modelo y marca + modelo, con el modelo comercial antes que el código', function () {
    $a13 = equipo(dispositivoEquipo('SAMSUNG', 'Galaxy A13'), ['precio_venta' => 2]);
    $viejo = equipo(dispositivoEquipo('APPLE', 'iPhone 5', ['A1303']), ['precio_venta' => 1]);
    $g85 = equipo(dispositivoEquipo('MOTOROLA', 'moto g85'));

    $ids = fn (array $p) => collect(filasEquipos($this, $p))->pluck('id')->all();
    expect($ids(['buscar' => 'A13', 'orden' => 'precio']))->toBe([$a13->id, $viejo->id])
        ->and($ids(['buscar' => 'motorola']))->toBe([$g85->id])
        ->and($ids(['buscar' => 'samsung a13']))->toBe([$a13->id]);
});

test('ficha y edición: el formulario recibe el equipo y lo actualiza', function () {
    $d = dispositivoEquipo('XIAOMI', 'Xiaomi 14T');
    $e = equipo($d, ['almacenamiento_gb' => 256, 'precio_venta' => 900000, 'requiere_revision' => true, 'motivo_revision' => 'Falta: nuevo/usado.']);

    $this->actingAs($this->user)->get(route('panel.equipos.edit', $e))
        ->assertInertia(fn (Assert $page) => $page->component('Equipos/Form')
            ->where('equipo.dispositivo.modelo', 'Xiaomi 14T')
            ->where('equipo.marca.nombre', 'XIAOMI')
            ->where('equipo.precio_venta', 900000)
            ->where('equipo.stock', null));

    $this->actingAs($this->user)->put(route('panel.equipos.update', $e), [
        'dispositivo_id' => $d->id, 'almacenamiento_gb' => 256, 'condicion' => 'nuevo', 'precio_venta' => 950000, 'stock' => 3, 'stock_minimo' => 1,
        'requiere_revision' => false, 'motivo_revision' => 'viejo', 'volver' => '/panel/equipos?buscar=xiaomi',
    ])->assertRedirect('/panel/equipos?buscar=xiaomi');

    $e->refresh();
    expect($e->condicion)->toBe('nuevo')->and((float) $e->precio_venta)->toBe(950000.0)->and($e->stock)->toBe(3)
        ->and($e->requiere_revision)->toBeFalse()->and($e->motivo_revision)->toBeNull();
});

test('vista compacta por defecto; la vista y las columnas se guardan por usuario', function () {
    $this->actingAs($this->user)->get(route('panel.equipos.index'))
        ->assertInertia(fn (Assert $page) => $page->where('preferencias.vista', 'compacta')
            ->where('preferencias.columnas.visibles', array_keys(PreferenciasEquipos::COLUMNAS)));

    $this->actingAs($this->user)->put(route('panel.preferencias.equipos'), ['vista' => 'extendida', 'columnas' => ['precio', 'stock']]);

    $this->actingAs($this->user->fresh())->get(route('panel.equipos.index'))
        ->assertInertia(fn (Assert $page) => $page->where('preferencias.vista', 'extendida')
            ->where('preferencias.columnas.visibles', ['modelo', 'precio', 'stock']));
});

test('cargar y editar equipos no toca módulos, compatibilidades ni el catálogo', function () {
    $d = dispositivoEquipo('SAMSUNG', 'Galaxy A13', ['SM-A135F']);
    $modulo = ArticuloInventario::create(['marca_id' => $d->marca_id, 'precio_venta' => 25000, 'stock' => 7, 'stock_minimo' => 1, 'en_camino' => 0]);
    $modulo->guardarCompatibilidades($d->id, []);
    $antes = [IntegridadInventario::huella(), DB::table('articulo_dispositivo')->get()->toJson(), Dispositivo::with('codigos')->get()->toJson()];

    $this->actingAs($this->user)->post(route('panel.equipos.store'), ['dispositivo_id' => $d->id, 'stock' => 2, 'precio_venta' => 300000]);

    expect([IntegridadInventario::huella(), DB::table('articulo_dispositivo')->get()->toJson(), Dispositivo::with('codigos')->get()->toJson()])->toBe($antes)
        // El equipo no hereda stock ni precio del módulo.
        ->and(EquipoVenta::sole()->stock)->toBe(2);
});

// --- Carga inicial --------------------------------------------------------------------

test('el importador interpreta capacidades, precios y condición sin inventar', function () {
    expect(ImportadorEquipos::capacidadGb('256GB'))->toBe(256)
        ->and(ImportadorEquipos::capacidadGb('1 TB'))->toBe(1024)
        ->and(ImportadorEquipos::capacidadGb(''))->toBeNull()
        ->and(ImportadorEquipos::precio('$ 450.000'))->toBe(450000.0)
        ->and(ImportadorEquipos::precio('450.000,50'))->toBe(450000.5)
        ->and(ImportadorEquipos::precio('1250000'))->toBe(1250000.0)
        ->and(ImportadorEquipos::precio(''))->toBeNull()
        ->and(ImportadorEquipos::condicion('Usado'))->toBe('usado')
        // La batería solo sale de "batería NN%" (nunca stock ni precio); "EN CAJA" va a accesorios.
        ->and(ImportadorEquipos::bateria('batería 73%'))->toBe(73)
        ->and(ImportadorEquipos::bateria('batería 100% · Detalle'))->toBe(100)
        ->and(ImportadorEquipos::bateria('Detalle'))->toBeNull()
        ->and(ImportadorEquipos::bateria('73%'))->toBeNull()
        ->and(ImportadorEquipos::accesorios('EN CAJA'))->toBe('EN CAJA')
        ->and(ImportadorEquipos::accesorios('Detalle'))->toBeNull()
        ->and(ImportadorEquipos::condicion(''))->toBeNull();
});

test('carga inicial: unifica repetidos, deja stock sin cargar, marca a revisar y propone modelos faltantes', function () {
    Storage::fake();
    $a54 = dispositivoEquipo('SAMSUNG', 'Galaxy A54 5G');
    $redmi = dispositivoEquipo('REDMI', 'Redmi Note 14');
    Marca::obtenerOCrear('XIAOMI');
    $iphone = dispositivoEquipo('APPLE', 'iPhone 15');
    $antes = IntegridadInventario::huella();

    Csv::escribir('equipos/lista-propietario.csv', ImportadorEquipos::COLUMNAS, [
        ['SAMSUNG', 'A54 5G', '256', '8', '$ 650.000', '', ''],
        ['Samsung', 'Galaxy A54 5G', '256GB', '8GB', '650.000', '', 'repetida'],
        ['XIAOMI', 'Redmi Note 14', '128', '6', '400000', 'nuevo', ''],
        ['APPLE', 'iPhone 15', '128', '', '1.500.000', 'nuevo', 'batería 87% · EN CAJA'],
        ['VIVO', 'Y99 Inexistente', '128', '4', '300000', '', ''],
        ['', 'sin marca', '', '', '', '', ''],
    ]);
    app()->instance(VerificadorRespaldo::class, new class extends VerificadorRespaldo
    {
        public function verificar(?string $ruta): array
        {
            return [];
        }
    });
    Marca::obtenerOCrear('VIVO');

    // Simulación: no guarda nada.
    $this->artisan('equipos:importar', ['--dry-run' => true])->assertSuccessful();
    expect(EquipoVenta::count())->toBe(0);
    Storage::assertExists('equipos/carga-inicial/simulacion/equipos.csv');

    // Sin --confirmar no guarda.
    $this->artisan('equipos:importar')->assertFailed();

    $this->artisan('equipos:importar', ['--confirmar' => true, '--respaldo' => 'x.dump'])->assertSuccessful();

    $equipos = EquipoVenta::orderBy('id')->get();
    expect($equipos)->toHaveCount(3)
        ->and($equipos->pluck('stock')->unique()->all())->toBe([null]) // cantidades pendientes
        ->and($equipos->pluck('stock_minimo')->unique()->all())->toBe([null])
        ->and($equipos->pluck('origen')->unique()->all())->toBe(['lista-propietario:lista-propietario.csv']);

    // A54 repetido con el mismo precio: UNO solo, a revisar.
    $e54 = $equipos->firstWhere('dispositivo_id', $a54->id);
    expect((float) $e54->precio_venta)->toBe(650000.0)
        ->and($e54->condicion)->toBeNull() // no se inventa nuevo/usado
        ->and($e54->requiere_revision)->toBeTrue()
        ->and($e54->motivo_revision)->toContain('Aparece 2 veces')->toContain('mismo precio')->toContain('nuevo/usado');

    // XIAOMI "Redmi Note 14" → catálogo REDMI (marca relacionada, un solo candidato).
    $eRedmi = $equipos->firstWhere('dispositivo_id', $redmi->id);
    expect($eRedmi->condicion)->toBe('nuevo')->and($eRedmi->requiere_revision)->toBeFalse();

    // iPhone sin RAM: se carga igual (la RAM no es obligatoria) y no queda a revisar.
    // Batería y accesorios solo porque la lista los dice; la observación se conserva igual.
    $eIphone = $equipos->firstWhere('dispositivo_id', $iphone->id);
    expect($eIphone->ram_gb)->toBeNull()
        ->and($eIphone->bateria_porcentaje)->toBe(87)
        ->and($eIphone->accesorios)->toBe('EN CAJA')
        ->and($eIphone->observaciones)->toBe('batería 87% · EN CAJA')
        ->and($eIphone->stock)->toBeNull()
        ->and((float) $eIphone->precio_venta)->toBe(1500000.0);
    expect($equipos->firstWhere('dispositivo_id', $a54->id)->bateria_porcentaje)->toBeNull();

    // Modelo inexistente: no se carga, se propone; no se crean dispositivos.
    $propuestos = Csv::leer('equipos/carga-inicial/modelos-a-crear.csv');
    expect($propuestos)->toHaveCount(1)->and($propuestos[0]['modelo_lista'])->toBe('Y99 Inexistente')->and($propuestos[0]['accion'])->toBe('investigar')
        ->and(Dispositivo::where('modelo', 'like', '%Y99%')->exists())->toBeFalse()
        ->and(Csv::leer('equipos/carga-inicial/duplicados.csv')[0]['mismo_precio'])->toBe('sí')
        ->and(Csv::leer('equipos/carga-inicial/errores.csv'))->toHaveCount(1)
        ->and(IntegridadInventario::huella())->toBe($antes);

    // Correrlo de nuevo no duplica.
    $this->artisan('equipos:importar', ['--confirmar' => true, '--respaldo' => 'x.dump'])->assertSuccessful();
    expect(EquipoVenta::count())->toBe(3);
});

// --- Catálogo técnico: prioridad de búsqueda -----------------------------------------

test('en Dispositivos, buscar A13 muestra primero los modelos A13 y después los encontrados solo por código', function () {
    $iphone = dispositivoEquipo('APPLE', 'iPhone 3G', ['A1303']);
    $a13 = dispositivoEquipo('SAMSUNG', 'Galaxy A13', ['SM-A135F']);
    $a13_5g = dispositivoEquipo('SAMSUNG', 'Galaxy A13 5G', ['SM-A136B']);

    $ids = collect($this->actingAs($this->user)->get(route('panel.dispositivos.index', ['buscar' => 'A13']))
        ->viewData('page')['props']['dispositivos']['data'])->pluck('id')->all();
    expect($ids)->toBe([$a13->id, $a13_5g->id, $iphone->id]);

    // El buscador de los selectores, igual.
    $json = $this->actingAs($this->user)->getJson(route('panel.dispositivos.buscar', ['q' => 'a13']))->json();
    expect(array_column($json, 'id'))->toBe([$a13->id, $a13_5g->id, $iphone->id]);

    // La búsqueda por código sigue funcionando.
    $json = $this->actingAs($this->user)->getJson(route('panel.dispositivos.buscar', ['q' => 'A1303']))->json();
    expect(array_column($json, 'id'))->toBe([$iphone->id]);
});

test('la resolución de modelos vincula solo si id y nombre coinciden, y deja los demás para crear o revisar', function () {
    $spark = dispositivoEquipo('TECNO', 'TECNO SPARK 30 5G');
    Marca::obtenerOCrear('ZTE');
    $filas = [
        ['marca' => 'TECNO', 'modelo' => 'TECNO SPARC 30 5G', 'almacenamiento' => '256', 'ram' => '8', 'precio' => '150.000', 'condicion' => '', 'observaciones' => ''],
        ['marca' => 'ZTE', 'modelo' => 'ZTE BLADE A75', 'almacenamiento' => '128', 'ram' => '4', 'precio' => '110.000', 'condicion' => '', 'observaciones' => ''],
    ];
    $resoluciones = [
        ['marca' => 'TECNO', 'modelo_lista' => 'tecno  sparc 30 5g', 'dispositivo_id' => (string) $spark->id, 'modelo_catalogo' => 'TECNO SPARK 30 5G', 'accion' => 'vincular', 'justificacion' => 'Tipeo'],
        ['marca' => 'ZTE', 'modelo_lista' => 'ZTE BLADE A75', 'dispositivo_id' => '', 'modelo_catalogo' => '', 'accion' => 'revisar', 'justificacion' => '4G o 5G'],
    ];

    $plan = (new ImportadorEquipos)->planificar($filas, $resoluciones);
    expect($plan['crear'])->toHaveCount(1)
        ->and($plan['crear'][0]['dispositivo_id'])->toBe($spark->id)
        ->and($plan['crear'][0]['regla'])->toBe('resolución')
        ->and($plan['modelos_a_crear'][0]['accion'])->toBe('revisar')
        ->and($plan['modelos_a_crear'][0]['motivo'])->toBe('4G o 5G');

    // Un id que no corresponde al nombre declarado se rechaza (no se vincula a ciegas).
    $resoluciones[0]['modelo_catalogo'] = 'Otro modelo';
    expect(fn () => (new ImportadorEquipos)->planificar($filas, $resoluciones))->toThrow(RuntimeException::class);
});

test('el equipo guarda su proveedor: se elige al cargarlo, se ve en el listado y se filtra por él', function () {
    $prov = Proveedor::create(['nombre' => 'IMPORTADORA SUR', 'activo' => true]);
    $d = dispositivoEquipo('Samsung', 'Galaxy A15');

    $this->actingAs($this->user)->post(route('panel.equipos.store'), ['dispositivo_id' => $d->id, 'stock' => 2, 'proveedor_id' => $prov->id])
        ->assertSessionHasNoErrors();
    $conProveedor = EquipoVenta::query()->latest('id')->firstOrFail();
    expect($conProveedor->proveedor_id)->toBe($prov->id);
    $sinProveedor = equipo($d, ['stock' => 1, 'almacenamiento_gb' => 64]);

    $this->actingAs($this->user)->get(route('panel.equipos.edit', $conProveedor))
        ->assertInertia(fn (Assert $p) => $p->where('equipo.proveedor', ['id' => $prov->id, 'nombre' => 'IMPORTADORA SUR'])->where('con_proveedor', true));

    $filas = collect(filasEquipos($this, ['proveedor' => $prov->id]));
    expect($filas->pluck('id')->all())->toBe([$conProveedor->id])->and($filas[0]['proveedor'])->toBe('IMPORTADORA SUR')
        ->and(collect(filasEquipos($this))->pluck('id')->all())->toContain($sinProveedor->id);

    // Quitarlo deja el equipo sin proveedor; uno que no existe no se acepta.
    $this->actingAs($this->user)->put(route('panel.equipos.update', $conProveedor), ['dispositivo_id' => $d->id, 'proveedor_id' => 999999])
        ->assertSessionHasErrors('proveedor_id');
    $this->actingAs($this->user)->put(route('panel.equipos.update', $conProveedor), ['dispositivo_id' => $d->id, 'proveedor_id' => ''])
        ->assertSessionHasNoErrors();
    expect($conProveedor->fresh()->proveedor_id)->toBeNull();
});

test('buscar y dar de alta proveedores desde el formulario de equipos es de quien carga equipos', function () {
    $this->sinRolImplicito();
    $vendedor = e17Usuario('vendedor');
    $this->actingAs($vendedor)->getJson(route('panel.equipos.proveedores', ['q' => 'imp']))->assertForbidden();
    $this->actingAs($vendedor)->postJson(route('panel.equipos.proveedor_nuevo'), ['nombre' => 'NUEVO'])->assertForbidden();
});
