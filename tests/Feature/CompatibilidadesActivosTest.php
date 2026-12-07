<?php

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\User;
use App\Support\Catalogo\AuditoriaCatalogo;
use App\Support\Catalogo\Csv;
use App\Support\Inventario\IntegridadInventario;
use App\Support\Inventario\RevisorCompatibilidades;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Etapa 7: revisión de la propuesta de compatibilidades, "activo" automático
 * y filtros del catálogo (ocultar sin fecha, orden por año).
 */
beforeEach(function () {
    $this->user = User::factory()->create();
});

function disp(string $marca, string $modelo, ?int $anio = null, array $codigos = []): Dispositivo
{
    $d = Dispositivo::create(['marca_id' => Marca::obtenerOCrear($marca)->id, 'modelo' => $modelo,
        'clave' => Dispositivo::claveDe($marca, $modelo)]);
    if ($anio !== null) {
        $d->forceFill(['anio_lanzamiento' => $anio])->saveQuietly();
    }
    foreach ($codigos as $c) {
        $d->codigos()->create(['codigo' => $c]);
    }

    return $d;
}

function articuloCompat(string $marca = 'SAMSUNG', string $modelo = 'A13'): ArticuloInventario
{
    return ArticuloInventario::create(['marca_id' => Marca::obtenerOCrear($marca)->id, 'marca' => $marca, 'modelo' => $modelo,
        'precio_venta' => 100, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
}

/** Guarda el artículo desde el formulario con estas compatibilidades. */
function guardarCompatibles($test, ArticuloInventario $a, array $ids): void
{
    $test->actingAs($test->user)->put(route('panel.inventario.update', $a), [
        'marca_id' => $a->marca_id, 'precio_venta' => 100, 'stock' => 1,
        'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true, 'dispositivos' => $ids,
    ])->assertSessionHasNoErrors();
}

// =====================================================================================
// PARTE 1 — Revisión de compatibilidades (lógica, con un catálogo de prueba)
// =====================================================================================

test('cada dispositivo queda en su marca real (POCO M2, ALCATEL 3X, INFINIX SMART 7)', function () {
    $redmi9t = disp('REDMI', 'Redmi 9T');
    $pocoM2 = disp('POCO', 'POCO M2');
    $alcatel = disp('ALCATEL', 'Alcatel 3X');
    $tcl = disp('TCL', 'TCL 10 SE');
    $infinix = disp('INFINIX', 'Infinix SMART 7');
    disp('XIAOMI', 'Mi 9'); // "REDMI 9" nunca debe confundirse con el Mi 9

    $r = new RevisorCompatibilidades;
    $porTexto = fn ($modelos, $marca) => collect($r->revisarModelos($modelos, $marca))->keyBy('texto');

    $a = $porTexto(['REDMI 9T', 'POCO M2', 'REDMI 9'], 'REDMI');
    expect($a['REDMI 9T']['dispositivos'][0]['id'])->toBe($redmi9t->id)
        ->and($a['POCO M2']['marca'])->toBe('POCO')
        ->and($a['POCO M2']['dispositivos'][0]['id'])->toBe($pocoM2->id)
        ->and($a['REDMI 9']['dispositivos'])->toBe([])        // no existe: nunca el Mi 9
        ->and($a['REDMI 9']['estado'])->toBe('nuevo');

    $b = $porTexto(['10SE', 'ALCATEL 3X'], 'TCL');
    expect($b['10SE']['dispositivos'][0]['id'])->toBe($tcl->id)
        ->and($b['ALCATEL 3X']['dispositivos'][0]['id'])->toBe($alcatel->id);

    expect($r->resolver('INFINIX SMART 7', 'TECNO')['dispositivos'][0]['id'])->toBe($infinix->id);
});

test('completa modelos partidos con la serie del primero y marca ambiguos los dudosos', function () {
    $note9 = disp('REDMI', 'Redmi Note 9');
    $note9t = disp('REDMI', 'Redmi Note 9T');
    disp('REDMI', 'Redmi 9T');
    $edge40neo = disp('MOTOROLA', 'motorola edge 40 neo');
    disp('SAMSUNG', 'Galaxy A22 5G');

    $r = new RevisorCompatibilidades;
    $res = collect($r->revisarModelos(['REDMI NOTE 9', '9T'], 'REDMI'))->keyBy('texto');

    // "9T" puede ser Redmi 9T o Redmi Note 9T: no se elige, queda ambiguo.
    expect($res['REDMI NOTE 9']['dispositivos'][0]['id'])->toBe($note9->id)
        ->and($res['9T']['estado'])->toBe('ambiguo')
        ->and(collect($res['9T']['dispositivos'])->pluck('id')->all())->toContain($note9t->id);

    expect($r->resolver('40 NEO', 'MOTOROLA', 'EDGE 40')['dispositivos'][0]['id'])->toBe($edge40neo->id);

    // "A22" (4G) y "A22 5G" son teléfonos distintos: sin coincidencia exacta no se asume.
    expect($r->resolver('A22', 'SAMSUNG')['estado'])->toBe('ambiguo');
});

test('los proveedores no se toman como dispositivos ni como calidad', function () {
    $xs = disp('APPLE', 'iPhone XS');
    $r = new RevisorCompatibilidades;

    expect(RevisorCompatibilidades::limpiar('IPHONE XS GX'))->toBe('IPHONE XS')
        ->and(RevisorCompatibilidades::limpiar('A50 OLED C/M GOLD EDITION'))->toBe('A50')
        ->and($r->resolver('IPHONE XS GX', 'IPHONE')['dispositivos'][0]['id'])->toBe($xs->id)
        ->and(collect(RevisorCompatibilidades::proveedoresEn('A50 OLED C/M GOLD EDITION'))->pluck(0)->all())->toBe(['GOLD EDITION'])
        ->and(collect(RevisorCompatibilidades::proveedoresEn('IPHONE XS GX'))->pluck(0)->all())->toBe(['GX'])
        ->and(collect(RevisorCompatibilidades::proveedoresEn('S24 FE 5G OLED TECNICO'))->first()[2])->toBe('baja');
});

test('el comando revisa sin escribir en la base y genera los archivos', function () {
    Storage::fake();
    $redmi9t = disp('REDMI', 'Redmi 9T');
    $pocoM3 = disp('POCO', 'POCO M3');
    $pocoM2 = disp('POCO', 'POCO M2');
    $a = articuloCompat('REDMI', 'REDMI 9T/POCO M3 CROWN');
    $b = articuloCompat('SAMSUNG', 'A99 GOLD EDITION');
    Csv::escribir('migracion/propuesta-compatibilidades.csv',
        ['articulo_id', 'marca', 'modelo_original', 'dispositivos_propuestos', 'con_marco', 'color', 'calidad',
            'proveedor_detectado', 'compatibles_texto', 'notas_revision', 'estado', 'motivo'], [
                [$a->id, 'REDMI', 'REDMI 9T/POCO M3 CROWN', 'REDMI 9T | POCO M3', 'no', '', '', 'CROWN', 'POCO M2, NADA 77', '', 'auto', ''],
                [$b->id, 'SAMSUNG', 'A99 GOLD EDITION', 'A99', 'no', '', '', '', '', '', 'pendiente', 'palabra sin clasificar'],
            ]);
    $antes = AuditoriaCatalogo::instantanea();
    $huella = IntegridadInventario::huella();

    $this->artisan('inventario:revisar-compatibilidades')->assertSuccessful();

    $filas = collect(Csv::leer('migracion/propuesta-compatibilidades-revisada.csv'))->keyBy('articulo_id');
    expect($filas[$a->id]['estado'])->toBe('auto')
        ->and($filas[$a->id]['dispositivo_ids'])->toBe("{$redmi9t->id}|{$pocoM3->id}|{$pocoM2->id}") // + adicional confirmado
        ->and($filas[$a->id]['adicionales_ids'])->toBe((string) $pocoM2->id)
        ->and($filas[$a->id]['compatibles_texto'])->toBe('POCO M2, NADA 77') // texto original conservado
        ->and($filas[$b->id]['estado'])->toBe('revision_manual')               // A99 no existe en el catálogo
        ->and($filas[$b->id]['estado_original'])->toBe('pendiente')
        ->and(collect(Csv::leer('migracion/proveedores-detectados.csv'))->pluck('proveedor_detectado')->sort()->values()->all())
        ->toBe(['CROWN', 'GOLD EDITION'])
        ->and(collect(Csv::leer('migracion/compatibilidades-adicionales.csv'))->pluck('decision', 'referencia')->all())
        ->toBe(['POCO M2' => 'incorporada', 'NADA 77' => 'revision_manual'])
        ->and(Storage::exists('migracion/informe-revision-compatibilidades.md'))->toBeTrue()
        ->and(Storage::exists('migracion/pendientes-revision-manual.csv'))->toBeTrue();

    // Nada cambió en la base: ni artículos, ni relaciones, ni dispositivos.
    expect(AuditoriaCatalogo::diferencias($antes, AuditoriaCatalogo::instantanea()))->toBe([])
        ->and(IntegridadInventario::huella())->toBe($huella)
        ->and(DB::table('articulo_dispositivo')->count())->toBe(0);
});

// --- Los archivos REALES generados (se omiten si todavía no se generaron) ----------------

function csvReal(string $archivo): array
{
    $ruta = storage_path("app/private/migracion/{$archivo}");
    if (! is_file($ruta)) {
        test()->markTestSkipped("Falta {$archivo}: ejecutar inventario:revisar-compatibilidades.");
    }
    $texto = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($ruta));
    $lineas = array_map(fn ($l) => str_getcsv($l, ';', '"', ''), preg_split('/\r?\n/', trim($texto)));
    $columnas = array_shift($lineas);

    return array_map(fn ($l) => array_combine($columnas, $l), $lineas);
}

test('la propuesta revisada tiene los 489 artículos de la original, sin repetidos', function () {
    $original = csvReal('propuesta-compatibilidades.csv');
    $revisada = csvReal('propuesta-compatibilidades-revisada.csv');
    $ids = array_column($revisada, 'articulo_id');

    expect($revisada)->toHaveCount(489)
        ->and(array_unique($ids))->toHaveCount(489)
        ->and(collect($ids)->sort()->values()->all())->toBe(collect(array_column($original, 'articulo_id'))->sort()->values()->all());
});

test('los 50 pendientes fueron revisados y todos los estados son válidos', function () {
    $revisada = collect(csvReal('propuesta-compatibilidades-revisada.csv'));

    expect($revisada->where('estado_original', 'pendiente'))->toHaveCount(50)
        ->and($revisada->pluck('estado')->unique()->diff(['auto', 'revision_manual', 'no_identificado'])->all())->toBe([])
        ->and($revisada->where('estado', 'pendiente'))->toHaveCount(0);

    // Un "auto" siempre tiene dispositivos del catálogo.
    expect($revisada->where('estado', 'auto')->filter(fn ($f) => $f['dispositivo_ids'] === ''))->toHaveCount(0);
});

test('en los archivos reales los proveedores nunca aparecen como dispositivo ni calidad', function () {
    $revisada = collect(csvReal('propuesta-compatibilidades-revisada.csv'));

    foreach ($revisada as $f) {
        foreach (RevisorCompatibilidades::PROVEEDORES as $p) {
            expect(preg_match('/(^|\s)'.preg_quote($p, '/').'(\s|$)/', mb_strtoupper($f['dispositivos_catalogo'])))->toBe(0)
                ->and($f['calidad'])->not->toBe($p);
        }
    }
});

// =====================================================================================
// PARTE 2 — "activo" automático: activo ⇔ algún módulo lo usa
// =====================================================================================

test('un dispositivo nuevo (manual o importado) nace inactivo', function () {
    $this->actingAs($this->user)->post(route('panel.dispositivos.store'), [
        'marca_nueva' => 'Samsung', 'modelo' => 'Galaxy A99', 'activo' => true, // "activo" se ignora
    ])->assertSessionHasNoErrors();

    expect(Dispositivo::sole()->activo)->toBeFalse();
});

test('agregar una compatibilidad lo activa y quitarla lo desactiva', function () {
    $a13 = disp('SAMSUNG', 'Galaxy A13');
    $a23 = disp('SAMSUNG', 'Galaxy A23');
    $art = articuloCompat();

    guardarCompatibles($this, $art, [$a13->id, $a23->id]);
    expect($a13->fresh()->activo)->toBeTrue()->and($a23->fresh()->activo)->toBeTrue();

    guardarCompatibles($this, $art, [$a13->id]); // se quita el A23
    expect($a13->fresh()->activo)->toBeTrue()->and($a23->fresh()->activo)->toBeFalse();

    guardarCompatibles($this, $art, []); // se quitan todas
    expect($a13->fresh()->activo)->toBeFalse();
});

test('un dispositivo que sigue usado por otro módulo no se desactiva', function () {
    $a13 = disp('SAMSUNG', 'Galaxy A13');
    [$uno, $dos] = [articuloCompat(), articuloCompat('SAMSUNG', 'A13 OLED')];

    guardarCompatibles($this, $uno, [$a13->id]);
    guardarCompatibles($this, $dos, [$a13->id]);
    guardarCompatibles($this, $uno, []);

    expect($a13->fresh()->activo)->toBeTrue();
});

test('el estado activo no se puede cambiar a mano contra la regla', function () {
    $libre = disp('SAMSUNG', 'Galaxy A13');

    expect(fn () => $libre->forceFill(['activo' => true])->save())->toThrow(LogicException::class)
        ->and($libre->fresh()->activo)->toBeFalse();
});

test('sincronizar-activos deja activos solo los usados, registra cambios y no toca otra cosa', function () {
    Storage::fake(); // el registro JSON no debe ir al storage real
    $usado = disp('SAMSUNG', 'Galaxy A13', 2022, ['SM-A135F']);
    $libre = disp('SAMSUNG', 'Galaxy A99');
    articuloCompat()->dispositivos()->attach($usado->id);
    // Estado desfasado a propósito (como el catálogo antes de esta etapa: todo activo, o el usado inactivo).
    DB::table('dispositivos')->where('id', $libre->id)->update(['activo' => true]);
    $huella = IntegridadInventario::huella();
    $antes = AuditoriaCatalogo::instantanea(['activo', 'updated_at']);

    $this->artisan('inventario:sincronizar-activos', ['--dry-run' => true])->assertSuccessful();
    expect($libre->fresh()->activo)->toBeTrue(); // la simulación no escribe

    $this->artisan('inventario:sincronizar-activos')
        ->expectsOutputToContain('Activados: 1 · Desactivados: 1')
        ->assertSuccessful();

    expect($usado->fresh()->activo)->toBeTrue()
        ->and($libre->fresh()->activo)->toBeFalse()
        ->and($usado->fresh()->anio_lanzamiento)->toBe(2022)
        ->and(Dispositivo::count())->toBe(2)
        ->and(DB::table('articulo_dispositivo')->count())->toBe(1)
        ->and(IntegridadInventario::huella())->toBe($huella)
        ->and(AuditoriaCatalogo::diferencias($antes, AuditoriaCatalogo::instantanea(['activo', 'updated_at'])))->toBe([]);
});

test('sin ninguna compatibilidad, todos quedan inactivos', function () {
    Storage::fake(); // el registro JSON no debe ir al storage real
    disp('SAMSUNG', 'Galaxy A13');
    disp('MOTOROLA', 'moto g84 5G');
    DB::table('dispositivos')->update(['activo' => true]);

    $this->artisan('inventario:sincronizar-activos')->assertSuccessful();

    expect(Dispositivo::where('activo', true)->count())->toBe(0);
});

test('aplicar la propuesta revisada usa los ids del catálogo, no crea dispositivos y activa los usados', function () {
    Storage::fake();
    $redmi9t = disp('REDMI', 'Redmi 9T');
    $pocoM3 = disp('POCO', 'POCO M3');
    $art = articuloCompat('REDMI', 'REDMI 9T/POCO M3');
    $columnas = ['articulo_id', 'marca', 'modelo_original', 'dispositivos_propuestos', 'dispositivo_ids',
        'con_marco', 'color', 'calidad', 'estado'];
    Csv::escribir('migracion/revisada.csv', $columnas, [
        [$art->id, 'REDMI', 'REDMI 9T/POCO M3', 'REDMI 9T | POCO M3', "{$redmi9t->id}|{$pocoM3->id}", 'no', '', '', 'auto'],
    ]);

    $this->artisan('inventario:aplicar-compatibilidades', ['archivo' => 'migracion/revisada.csv'])->assertSuccessful();

    expect($art->dispositivos()->pluck('dispositivos.id')->sort()->values()->all())->toBe([$redmi9t->id, $pocoM3->id])
        ->and(Dispositivo::count())->toBe(2)                                   // no creó nada
        ->and($pocoM3->fresh()->activo)->toBeTrue()
        ->and($pocoM3->fresh()->marca->nombre)->toBe('POCO');                 // marca real
});

// =====================================================================================
// PARTES 3, 4 y 5 — Ocultar sin fecha, orden por año, integración con el calendario
// =====================================================================================

/** 2019, 2021, 2021, 2024 y dos sin año. */
function catalogoOrden(): void
{
    disp('SAMSUNG', 'Galaxy A10', 2019);
    disp('SAMSUNG', 'Galaxy A52', 2021);
    disp('MOTOROLA', 'moto g60', 2021);
    disp('SAMSUNG', 'Galaxy A25', 2024);
    disp('SAMSUNG', 'Galaxy Viejo');
    disp('MOTOROLA', 'moto Raro');
}

function modelosListado($test, array $params): array
{
    return collect($test->actingAs($test->user)->get(route('panel.dispositivos.index', $params))
        ->viewData('page')['props']['dispositivos']['data'])->pluck('modelo')->all();
}

test('"Ocultar modelos sin fecha" oculta los Unknown y al desactivarlo vuelven', function () {
    catalogoOrden();

    expect(modelosListado($this, ['sin_fecha' => '1']))->toHaveCount(4)
        ->and(modelosListado($this, ['sin_fecha' => '1']))->not->toContain('Galaxy Viejo')
        ->and(modelosListado($this, []))->toHaveCount(6)
        ->and(Dispositivo::count())->toBe(6); // no borra nada
});

test('más nuevos primero y más antiguos primero, con Unknown siempre al final y orden estable', function () {
    catalogoOrden();

    // Mismo año (2021): desempate por marca y modelo (MOTOROLA antes que SAMSUNG).
    expect(modelosListado($this, ['orden' => 'nuevos']))
        ->toBe(['Galaxy A25', 'moto g60', 'Galaxy A52', 'Galaxy A10', 'moto Raro', 'Galaxy Viejo'])
        ->and(modelosListado($this, ['orden' => 'antiguos']))
        ->toBe(['Galaxy A10', 'moto g60', 'Galaxy A52', 'Galaxy A25', 'moto Raro', 'Galaxy Viejo'])
        // Volver al predeterminado (marca y modelo, Unknown al final).
        ->and(modelosListado($this, []))
        ->toBe(['moto g60', 'Galaxy A10', 'Galaxy A25', 'Galaxy A52', 'moto Raro', 'Galaxy Viejo'])
        ->and(modelosListado($this, ['orden' => 'cualquiera']))->toBe(modelosListado($this, []));
});

test('ocultar sin fecha tiene prioridad sobre el calendario y todo se combina', function () {
    catalogoOrden();
    $samsung = Marca::where('nombre', 'SAMSUNG')->value('id');

    // Calendario desde 2021 + ocultar: solo 2021 en adelante, sin Unknown.
    expect(modelosListado($this, ['desde' => 2021, 'sin_fecha' => '1', 'orden' => 'antiguos']))
        ->toBe(['moto g60', 'Galaxy A52', 'Galaxy A25']);

    // "Solo Unknown" + ocultar: gana ocultar (se ignora "unknown").
    $props = $this->actingAs($this->user)->get(route('panel.dispositivos.index', ['desde' => 'unknown', 'sin_fecha' => '1']))
        ->viewData('page')['props'];
    expect($props['filtros']['desde'])->toBe('')
        ->and(collect($props['dispositivos']['data'])->pluck('anio')->contains(null))->toBeFalse();

    // Búsqueda + marca + estado + calendario + orden.
    expect(modelosListado($this, ['buscar' => 'galaxy', 'marca' => $samsung, 'estado' => 'inactivos',
        'desde' => 2021, 'orden' => 'nuevos']))->toBe(['Galaxy A25', 'Galaxy A52', 'Galaxy Viejo']);
});

test('la paginación conserva el orden y los filtros', function () {
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    foreach (range(2001, 2012) as $anio) {
        disp('SAMSUNG', "Galaxy Año {$anio}", $anio);
    }
    disp('SAMSUNG', 'Galaxy Sin Año');

    $pagina = fn ($n) => $this->actingAs($this->user)->get(route('panel.dispositivos.index',
        ['orden' => 'nuevos', 'por_pagina' => 10, 'page' => $n]))->viewData('page')['props']['dispositivos'];

    $p1 = $pagina(1);
    $p2 = $pagina(2);
    expect($p1['total'])->toBe(13)
        ->and(collect($p1['data'])->pluck('anio')->all())->toBe(range(2012, 2003))
        ->and(collect($p2['data'])->pluck('anio')->all())->toBe([2002, 2001, null]) // Unknown al final de todo
        ->and($p2['prev_page_url'])->toContain('orden=nuevos');

    $oculto = $this->actingAs($this->user)->get(route('panel.dispositivos.index',
        ['sin_fecha' => '1', 'por_pagina' => 10, 'page' => 2]))->viewData('page')['props']['dispositivos'];
    expect($oculto['total'])->toBe(12)->and($oculto['data'])->toHaveCount(2)
        ->and($oculto['prev_page_url'])->toContain('sin_fecha=1');
});
