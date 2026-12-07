<?php

/**
 * Etapa 8 — inventario relacional: marca y modelos desde el catálogo, alta confirmada
 * de marcas/modelos, compatibilidades múltiples, búsqueda por cualquier compatible,
 * migración de los modelos escritos en los artículos y su reversión.
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\DispositivoCodigo;
use App\Models\Marca;
use App\Models\User;
use App\Support\Catalogo\Csv;
use App\Support\Catalogo\VerificadorRespaldo;
use App\Support\Inventario\IntegridadInventario;
use App\Support\Inventario\MigradorCompatibilidades;
use App\Support\Inventario\NombreArticulo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
});

/** Dispositivo del catálogo con su clave (como la importación). */
function dispositivoCat(string $marca, string $modelo, array $codigos = []): Dispositivo
{
    $m = Marca::obtenerOCrear($marca);
    $d = Dispositivo::create(['marca_id' => $m->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe($marca, $modelo)]);
    foreach ($codigos as $c) {
        DispositivoCodigo::forceCreate(['dispositivo_id' => $d->id, 'codigo' => $c, 'tipo' => 'tecnico']);
    }

    return $d;
}

function formularioArticulo(int $marcaId, ?int $principalId, array $adicionales = [], array $extra = []): array
{
    return array_merge([
        'marca_id' => $marcaId, 'dispositivo_principal_id' => $principalId, 'dispositivos' => $adicionales,
        'precio_venta' => 1000, 'stock' => 3, 'stock_minimo' => 1, 'en_camino' => 0, 'activo' => true,
        'con_marco' => false, 'calidad' => 'OLED', 'proveedores' => [],
    ], $extra);
}

function listado($test, array $params): array
{
    return collect($test->actingAs($test->user)->get(route('panel.inventario', $params))
        ->viewData('page')['props']['articulos']['data'])->pluck('id')->all();
}

// --- Formulario: marca y modelo del catálogo -----------------------------------------

test('el artículo se crea con marca y modelo principal del catálogo y compatibles de otra marca', function () {
    $a13 = dispositivoCat('SAMSUNG', 'Galaxy A13');
    $m10 = dispositivoCat('MOTOROLA', 'moto g10');

    $this->actingAs($this->user)
        ->post(route('panel.inventario.store'), formularioArticulo($a13->marca_id, $a13->id, [$m10->id]))
        ->assertSessionHasNoErrors();

    $a = ArticuloInventario::with('dispositivos')->sole();
    expect($a->marca_id)->toBe($a13->marca_id)
        ->and($a->marca)->toBeNull()->and($a->modelo)->toBeNull() // sin texto libre
        ->and($a->dispositivos->pluck('id')->sort()->values()->all())->toBe([$a13->id, $m10->id])
        ->and($a->dispositivos->where('pivot.principal', true)->pluck('id')->all())->toBe([$a13->id])
        // Los dos quedan activos: los usa un módulo.
        ->and($a13->fresh()->activo)->toBeTrue()
        ->and($m10->fresh()->activo)->toBeTrue();
});

test('marca y modelo principal son obligatorios, y el principal tiene que ser de esa marca', function () {
    $a13 = dispositivoCat('SAMSUNG', 'Galaxy A13');
    $g10 = dispositivoCat('MOTOROLA', 'moto g10');

    $this->actingAs($this->user)->post(route('panel.inventario.store'), formularioArticulo(0, null))
        ->assertSessionHasErrors(['marca_id', 'dispositivo_principal_id']);
    $this->actingAs($this->user)->post(route('panel.inventario.store'), formularioArticulo($a13->marca_id, $g10->id))
        ->assertSessionHasErrors('dispositivo_principal_id');

    expect(ArticuloInventario::count())->toBe(0);
});

test('un artículo migrado sin modelo principal (pendiente) se puede editar sin elegirlo', function () {
    $marca = Marca::obtenerOCrear('TECNO');
    $a = ArticuloInventario::create(['marca_id' => $marca->id, 'marca' => 'TECNO', 'modelo' => '10 PRO/20 PRO',
        'precio_venta' => 1, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0]);

    $this->actingAs($this->user)->put(route('panel.inventario.update', $a), formularioArticulo($marca->id, null, [], ['stock' => 8]))
        ->assertSessionHasNoErrors();

    expect($a->fresh()->stock)->toBe(8)
        ->and($a->fresh()->modelo)->toBe('10 PRO/20 PRO'); // el texto original no se toca
});

test('el formulario de edición manda marca, principal, adicionales y el texto original', function () {
    $a13 = dispositivoCat('SAMSUNG', 'Galaxy A13');
    $a23 = dispositivoCat('SAMSUNG', 'Galaxy A23');
    $a = ArticuloInventario::create(['marca_id' => $a13->marca_id, 'marca' => 'SAMSUNG', 'modelo' => 'A13/A23',
        'precio_venta' => 1, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0]);
    $a->guardarCompatibilidades($a13->id, [$a23->id]);

    $this->actingAs($this->user)->get(route('panel.inventario.edit', $a))
        ->assertInertia(fn (Assert $p) => $p->component('Inventario/Form')
            ->where('articulo.marca.nombre', 'SAMSUNG')
            ->where('articulo.principal.id', $a13->id)
            ->where('articulo.dispositivos.0.id', $a23->id)
            ->has('articulo.dispositivos', 1)
            ->where('articulo.texto_original', 'SAMSUNG A13/A23'));
});

test('agrega y quita varias compatibilidades sin duplicar y con un solo principal', function () {
    $a13 = dispositivoCat('SAMSUNG', 'Galaxy A13');
    $a23 = dispositivoCat('SAMSUNG', 'Galaxy A23');
    $a04 = dispositivoCat('SAMSUNG', 'Galaxy A04');
    $g10 = dispositivoCat('MOTOROLA', 'moto g10');
    $this->actingAs($this->user)->post(route('panel.inventario.store'),
        formularioArticulo($a13->marca_id, $a13->id, [$a23->id, $g10->id]));
    $a = ArticuloInventario::sole();

    // Cambia el principal a A23 (que estaba como adicional), quita g10 y agrega A04; el A13 repetido se ignora.
    $this->actingAs($this->user)->put(route('panel.inventario.update', $a),
        formularioArticulo($a13->marca_id, $a23->id, [$a13->id, $a04->id]))->assertSessionHasNoErrors();

    $filas = DB::table('articulo_dispositivo')->where('articulo_inventario_id', $a->id)->get();
    expect($filas->pluck('dispositivo_id')->sort()->values()->all())->toBe([$a13->id, $a23->id, $a04->id])
        ->and($filas->where('principal', true)->pluck('dispositivo_id')->all())->toBe([$a23->id])
        ->and($g10->fresh()->activo)->toBeFalse()  // ya no lo usa nadie
        ->and($a04->fresh()->activo)->toBeTrue();

    $this->actingAs($this->user)->post(route('panel.inventario.store'),
        formularioArticulo($a13->marca_id, $a13->id, [$a23->id, $a23->id]))->assertSessionHasErrors('dispositivos.0');
});

// --- Alta rápida de marcas y modelos (con confirmación en el formulario) -------------

test('crea una marca nueva y no la duplica por mayúsculas o espacios', function () {
    $this->actingAs($this->user)->postJson(route('panel.marcas.rapida'), ['nombre' => '  blu '])
        ->assertCreated()->assertJson(['nombre' => 'BLU', 'creado' => true]);
    $this->actingAs($this->user)->postJson(route('panel.marcas.rapida'), ['nombre' => 'Blu'])
        ->assertOk()->assertJson(['nombre' => 'BLU', 'creado' => false]);

    expect(Marca::where('nombre', 'BLU')->count())->toBe(1);
});

test('crea un modelo nuevo en la marca y no duplica denominaciones equivalentes', function () {
    $a13 = dispositivoCat('SAMSUNG', 'Galaxy A13');
    $marca = $a13->marca_id;

    // "A13", "galaxy a13" y "A-13" son el Galaxy A13: se devuelve el existente.
    foreach (['A13', 'galaxy  a13', 'A-13'] as $texto) {
        $this->actingAs($this->user)->postJson(route('panel.dispositivos.rapido'), ['marca_id' => $marca, 'modelo' => $texto])
            ->assertOk()->assertJson(['id' => $a13->id, 'creado' => false]);
    }
    $q6 = dispositivoCat('LG', 'LG Q6+');
    $this->actingAs($this->user)->postJson(route('panel.dispositivos.rapido'), ['marca_id' => $q6->marca_id, 'modelo' => 'Q6 Plus'])
        ->assertOk()->assertJson(['id' => $q6->id, 'creado' => false]);

    $nuevo = $this->actingAs($this->user)->postJson(route('panel.dispositivos.rapido'), ['marca_id' => $marca, 'modelo' => 'Galaxy A07'])
        ->assertCreated()->assertJson(['marca' => 'SAMSUNG', 'modelo' => 'Galaxy A07', 'creado' => true])->json('id');

    expect(Dispositivo::where('marca_id', $marca)->count())->toBe(2)
        ->and(Dispositivo::find($nuevo)->activo)->toBeFalse(); // nace inactivo hasta que un módulo lo use
});

test('las altas rápidas exigen sesión y datos válidos', function () {
    $this->postJson(route('panel.marcas.rapida'), ['nombre' => 'X'])->assertUnauthorized();
    $this->actingAs($this->user)->postJson(route('panel.dispositivos.rapido'), ['marca_id' => 999, 'modelo' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors(['marca_id', 'modelo']);
});

test('el buscador de modelos puede limitarse a una marca', function () {
    dispositivoCat('SAMSUNG', 'Galaxy A10');
    dispositivoCat('MOTOROLA', 'moto a10 fake');
    $samsung = Marca::where('nombre', 'SAMSUNG')->value('id');

    $this->actingAs($this->user)->getJson(route('panel.dispositivos.buscar', ['q' => 'a10', 'marca_id' => $samsung]))
        ->assertJsonCount(1)->assertJsonPath('0.modelo', 'Galaxy A10');
});

// --- Listado: nombre y búsqueda desde las relaciones ----------------------------------

test('el nombre sale del catálogo con el principal primero y la búsqueda encuentra cualquier compatible', function () {
    $a13 = dispositivoCat('SAMSUNG', 'Galaxy A13', ['SM-A135F']);
    $a23 = dispositivoCat('SAMSUNG', 'Galaxy A23');
    $m10 = dispositivoCat('MOTOROLA', 'moto g10');
    $a = ArticuloInventario::create(['marca_id' => $a13->marca_id, 'marca' => 'SAMSUNG', 'modelo' => 'TEXTO VIEJO',
        'precio_venta' => 1, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0, 'calidad' => 'OLED', 'con_marco' => true, 'color' => 'Azul']);
    $a->guardarCompatibilidades($a23->id, [$a13->id, $m10->id]);
    ArticuloInventario::create(['marca_id' => $m10->marca_id, 'precio_venta' => 1, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0]);

    $fila = collect($this->actingAs($this->user)->get(route('panel.inventario'))->viewData('page')['props']['articulos']['data'])
        ->firstWhere('id', $a->id);
    expect($fila['nombre']['texto'])->toBe('SAMSUNG Galaxy A23 / Galaxy A13 / MOTOROLA moto g10 OLED C/M Azul')
        ->and($fila['marca'])->toBe('SAMSUNG');

    // Por modelo secundario, por código técnico, por marca del catálogo.
    expect(listado($this, ['buscar' => 'galaxy a13']))->toBe([$a->id])
        ->and(listado($this, ['buscar' => 'sm-a135']))->toBe([$a->id])
        ->and(listado($this, ['buscar' => 'moto g10']))->toBe([$a->id])
        ->and(listado($this, ['buscar' => 'samsung']))->toBe([$a->id]);

    // Filtro de marca: también aparece en MOTOROLA porque tiene un compatible de esa marca.
    expect(listado($this, ['marca' => 'MOTOROLA']))->toHaveCount(2)
        ->and(listado($this, ['marca' => 'SAMSUNG']))->toBe([$a->id]);
});

// --- Pantalla de dispositivos: Todos / Activos / Inactivos -----------------------------

test('la pantalla de dispositivos cuenta y filtra activos e inactivos', function () {
    $usado = dispositivoCat('SAMSUNG', 'Galaxy A13');
    dispositivoCat('SAMSUNG', 'Galaxy A99');
    $a = ArticuloInventario::create(['marca_id' => $usado->marca_id, 'precio_venta' => 1, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0]);
    $a->guardarCompatibilidades($usado->id, []);

    $props = fn ($estado) => $this->actingAs($this->user)->get(route('panel.dispositivos.index', ['estado' => $estado]))
        ->viewData('page')['props'];

    expect($props('')['conteo'])->toBe(['todos' => 2, 'activos' => 1, 'inactivos' => 1])
        ->and(collect($props('activos')['dispositivos']['data'])->pluck('modelo')->all())->toBe(['Galaxy A13'])
        ->and(collect($props('inactivos')['dispositivos']['data'])->pluck('modelo')->all())->toBe(['Galaxy A99'])
        ->and($props('')['dispositivos']['total'])->toBe(2);
});

// --- Migración de los modelos escritos en los artículos -------------------------------

/** Catálogo, artículos "originales", propuesta y datos curados de prueba. */
function escenarioMigracion(): array
{
    Storage::fake();
    $a13 = dispositivoCat('SAMSUNG', 'Galaxy A13');
    $a33 = dispositivoCat('SAMSUNG', 'Galaxy A33 5G');
    $a10 = dispositivoCat('SAMSUNG', 'Galaxy A10', ['SM-A105F', 'SM-A105M']);
    $m2 = dispositivoCat('POCO', 'POCO M2');
    dispositivoCat('REDMI', 'Redmi 9T');
    dispositivoCat('REDMI', 'Redmi Note 9T'); // "9T" en "NOTE 9/9T" es ambiguo
    Marca::obtenerOCrear('IPHONE'); // no se usa: IPHONE es APPLE en el catálogo
    $apple = Marca::obtenerOCrear('APPLE');

    $base = ['precio_venta' => 1500, 'stock' => 4, 'stock_minimo' => 1, 'en_camino' => 2, 'activo' => true];
    $articulos = [
        ArticuloInventario::create($base + ['marca' => 'SAMSUNG', 'modelo' => 'A13/A33 OLED C/M', 'descripcion' => 'Compatibles: A105F | Byte X']),
        ArticuloInventario::create($base + ['marca' => 'REDMI', 'modelo' => 'REDMI 9/POCO M2', 'descripcion' => 'Byte Y']),
        ArticuloInventario::create($base + ['marca' => 'REDMI', 'modelo' => 'REDMI NOTE 9/9T', 'descripcion' => null]),
    ];
    $fila = fn ($a, $modelos, $calidad, $marco, $compat) => [
        'articulo_id' => $a->id, 'marca' => $a->marca, 'modelo_original' => $a->modelo, 'dispositivos_propuestos' => $modelos,
        'con_marco' => $marco, 'color' => '', 'calidad' => $calidad, 'proveedor_detectado' => '', 'compatibles_texto' => $compat,
        'notas_revision' => '', 'estado' => 'auto', 'motivo' => '',
    ];
    Csv::escribir('migracion/propuesta-compatibilidades.csv', array_keys($fila($articulos[0], '', '', '', '')), [
        $fila($articulos[0], 'A13|A33', 'OLED', 'si', 'A105F'),
        $fila($articulos[1], 'REDMI 9|POCO M2', '', 'no', ''),
        $fila($articulos[2], 'REDMI NOTE 9|9T', '', 'no', ''),
    ]);

    // Datos curados: un modelo nuevo (Redmi 9) y una equivalencia (A33 = Galaxy A33 5G).
    $carpeta = 'storage/framework/testing/etapa8-'.uniqid();
    File::ensureDirectoryExists(base_path($carpeta));
    File::put(base_path("{$carpeta}/dispositivos-nuevos.csv"), "marca;modelo;articulos;motivo\nREDMI;Redmi 9;{$articulos[1]->id};Modelo comercial oficial\n");
    File::put(base_path("{$carpeta}/equivalencias.csv"),
        "marca_inventario;texto;articulo_id;dispositivo_id;marca_destino;modelo_destino;motivo\nSAMSUNG;A33;;{$a33->id};SAMSUNG;Galaxy A33 5G;Solo existe en 5G\n");

    app()->instance(VerificadorRespaldo::class, new class extends VerificadorRespaldo
    {
        public function verificar(?string $ruta): array
        {
            return [];
        }
    });

    return compact('a13', 'a33', 'a10', 'm2', 'articulos', 'carpeta', 'apple');
}

test('migrar-compatibilidades crea las relaciones seguras, deja pendientes las dudosas y no toca datos comerciales', function () {
    $e = escenarioMigracion();
    $huella = IntegridadInventario::huella();

    $this->artisan('inventario:migrar-compatibilidades', ['--dry-run' => true, '--datos' => $e['carpeta']])->assertSuccessful();
    expect(DB::table('articulo_dispositivo')->count())->toBe(0)       // la simulación no guarda
        ->and(Dispositivo::where('modelo', 'Redmi 9')->exists())->toBeFalse();

    $this->artisan('inventario:migrar-compatibilidades', ['--confirmar' => true, '--respaldo' => 'x.dump', '--datos' => $e['carpeta']])
        ->assertSuccessful();

    [$samsung, $redmi, $ambiguo] = array_map(fn ($a) => $a->fresh('dispositivos'), $e['articulos']);
    $redmi9 = Dispositivo::where('modelo', 'Redmi 9')->sole();

    expect($samsung->dispositivos->pluck('id')->sort()->values()->all())->toBe([$e['a13']->id, $e['a33']->id, $e['a10']->id])
        ->and($samsung->dispositivos->firstWhere('pivot.principal', true)->id)->toBe($e['a13']->id)
        ->and($samsung->dispositivos->firstWhere('id', $e['a10']->id)->pivot->origen)->toBe('descripcion') // A105F = SM-A105F
        ->and($samsung->dispositivos->firstWhere('id', $e['a33']->id)->pivot->origen)->toBe('equivalencia')
        ->and($samsung->calidad)->toBe('OLED')->and($samsung->con_marco)->toBeTrue()
        ->and($samsung->marca_id)->toBe(Marca::where('nombre', 'SAMSUNG')->value('id'))
        // REDMI 9 (nuevo) es el principal; POCO M2 queda en su marca real.
        ->and($redmi->dispositivos->firstWhere('pivot.principal', true)->id)->toBe($redmi9->id)
        ->and($redmi->dispositivos->pluck('id')->sort()->values()->all())->toBe([$e['m2']->id, $redmi9->id])
        // NOTE 9 no existe y 9T es ambiguo: sin relaciones ni principal.
        ->and($ambiguo->dispositivos)->toHaveCount(0)
        // Datos comerciales, descripción y texto original intactos.
        ->and(IntegridadInventario::huella())->toBe($huella)
        ->and(Dispositivo::where('activo', true)->count())->toBe(5)
        ->and(DB::table('compatibilidad_lotes')->value('estado'))->toBe('aplicado');

    $pendientes = Csv::leer('migracion/etapa8/pendientes-compatibilidades.csv');
    expect(collect($pendientes)->where('articulo_id', (string) $ambiguo->id)->pluck('modelo_dudoso')->all())->toBe(['REDMI NOTE 9', '9T'])
        ->and(collect($pendientes)->firstWhere('modelo_dudoso', '9T')['posibles_candidatos'])->toContain('Redmi Note 9T');

    // Repetirla no duplica nada.
    $this->artisan('inventario:migrar-compatibilidades', ['--confirmar' => true, '--respaldo' => 'x.dump', '--datos' => $e['carpeta']])
        ->assertSuccessful();
    expect(DB::table('articulo_dispositivo')->count())->toBe(5)
        ->and(Dispositivo::where('modelo', 'Redmi 9')->count())->toBe(1);

    File::deleteDirectory(base_path($e['carpeta']));
});

test('sin --confirmar y respaldo no aplica nada', function () {
    $e = escenarioMigracion();
    app()->forgetInstance(VerificadorRespaldo::class);

    $this->artisan('inventario:migrar-compatibilidades', ['--datos' => $e['carpeta']])->assertFailed();
    $this->artisan('inventario:migrar-compatibilidades', ['--confirmar' => true, '--datos' => $e['carpeta']])->assertFailed();
    expect(DB::table('articulo_dispositivo')->count())->toBe(0);

    File::deleteDirectory(base_path($e['carpeta']));
});

test('revertir el lote quita sus relaciones, los dispositivos que creó y recalcula activos', function () {
    $e = escenarioMigracion();
    $huella = IntegridadInventario::huella();
    $this->artisan('inventario:migrar-compatibilidades', ['--confirmar' => true, '--respaldo' => 'x.dump', '--datos' => $e['carpeta']]);
    $lote = DB::table('compatibilidad_lotes')->value('id');

    // Una compatibilidad cargada a mano después NO se revierte.
    $manual = dispositivoCat('SAMSUNG', 'Galaxy A04');
    $e['articulos'][0]->guardarCompatibilidades(null, [...$e['articulos'][0]->dispositivos()->pluck('dispositivos.id')->all(), $manual->id]);

    $this->artisan('inventario:revertir-compatibilidades', ['lote' => $lote])->assertSuccessful(); // simulación
    expect(DB::table('articulo_dispositivo')->count())->toBe(6);

    $this->artisan('inventario:revertir-compatibilidades', ['lote' => $lote, '--confirmar' => true])->assertSuccessful();

    expect(DB::table('articulo_dispositivo')->pluck('dispositivo_id')->all())->toBe([$manual->id])
        ->and(Dispositivo::where('modelo', 'Redmi 9')->exists())->toBeFalse()
        ->and(Dispositivo::where('activo', true)->pluck('id')->all())->toBe([$manual->id])
        ->and($e['articulos'][0]->fresh()->calidad)->toBeNull()
        ->and($e['articulos'][0]->fresh()->marca_id)->toBeNull()
        ->and(IntegridadInventario::huella())->toBe($huella)
        ->and(DB::table('compatibilidad_lotes')->value('estado'))->toBe('revertido');

    File::deleteDirectory(base_path($e['carpeta']));
});

test('los archivos curados reales están bien formados', function () {
    $nuevos = MigradorCompatibilidades::leerDatos('dispositivos-nuevos.csv');
    $equivalencias = MigradorCompatibilidades::leerDatos('equivalencias.csv');

    expect($nuevos)->not->toBeEmpty()->and($equivalencias)->not->toBeEmpty();
    foreach ($nuevos as $n) {
        expect($n['marca'])->not->toBe('')->and($n['modelo'])->not->toBe('')->and($n['motivo'])->not->toBe('');
    }
    // Ningún modelo nuevo repetido por clave dentro de su marca.
    $claves = collect($nuevos)->map(fn ($n) => $n['marca'].'|'.Dispositivo::claveDe($n['marca'], $n['modelo']));
    expect($claves->duplicates()->all())->toBe([]);
    foreach ($equivalencias as $e) {
        expect($e['texto'])->not->toBe('')->and($e['motivo'])->not->toBe('')
            ->and($e['dispositivo_id'] !== '' || $nuevos !== [])->toBeTrue();
    }
});

test('un artículo pendiente sin relaciones no repite calidad ni C/M que ya dice su texto original', function () {
    $a = ArticuloInventario::create(['marca_id' => Marca::obtenerOCrear('LG')->id, 'marca' => 'LG', 'modelo' => 'K8 C/M',
        'precio_venta' => 1, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0, 'con_marco' => true, 'calidad' => 'OLED']);

    $n = NombreArticulo::para($a->load(['marcaCatalogo', 'dispositivos.marca', 'dispositivos.codigos', 'proveedores']));

    expect($n['texto'])->toBe('LG K8 C/M OLED')
        ->and($n['extras'])->toBe(['OLED']);
});

test('ordenar por modelo deja al final los artículos sin modelo principal', function () {
    $a13 = dispositivoCat('SAMSUNG', 'Galaxy A13');
    $z = dispositivoCat('SAMSUNG', 'Galaxy Z');
    $base = ['marca_id' => $a13->marca_id, 'precio_venta' => 1, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0];
    $conA13 = ArticuloInventario::create($base);
    $conA13->guardarCompatibilidades($a13->id, []);
    $conZ = ArticuloInventario::create($base);
    $conZ->guardarCompatibilidades($z->id, []);
    $pendiente = ArticuloInventario::create($base + ['marca' => 'SAMSUNG', 'modelo' => 'AAA']);

    expect(listado($this, ['orden' => 'modelo', 'dir' => 'asc']))->toBe([$conA13->id, $conZ->id, $pendiente->id])
        ->and(listado($this, ['orden' => 'modelo', 'dir' => 'desc']))->toBe([$conZ->id, $conA13->id, $pendiente->id]);
});
