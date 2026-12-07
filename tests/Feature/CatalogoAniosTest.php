<?php

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Support\Catalogo\AuditoriaCatalogo;
use App\Support\Catalogo\Csv;
use App\Support\Catalogo\ExtractorAnio;
use App\Support\Catalogo\ParserInfoboxTelefono;
use App\Support\Catalogo\ParserWikipediaIphone;
use App\Support\Catalogo\PlanificadorAnios;
use App\Support\Catalogo\VerificadorRespaldo;
use App\Support\Inventario\IntegridadInventario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// --- Extracción del año ---------------------------------------------------------------

test('toma el año de lanzamiento y nunca el de anuncio', function () {
    expect(ExtractorAnio::deTexto('March 25, 2022', true, 2026)['anio'])->toBe(2022)
        ->and(ExtractorAnio::deTexto('2022 3 25', true, 2026)['anio'])->toBe(2022) // {{Start date|2022|3|25}}
        ->and(ExtractorAnio::deTexto('Announced: December 2021; released January 2022', true, 2026)['anio'])->toBeNull()
        ->and(ExtractorAnio::deTexto('TBA', true, 2026)['anio'])->toBeNull()
        ->and(ExtractorAnio::deTexto('', true, 2026)['anio'])->toBeNull();
});

test('un modelo con varias fechas toma la primera; varios modelos con años distintos quedan sin dato', function () {
    $texto = '16 GB: September 25, 2015; 32 GB: September 7, 2016';

    expect(ExtractorAnio::deTexto($texto, unSoloModelo: true, anioActual: 2026)['anio'])->toBe(2015)
        ->and(ExtractorAnio::deTexto($texto, unSoloModelo: false, anioActual: 2026)['anio'])->toBeNull()
        ->and(ExtractorAnio::deTexto('September 2027', true, 2026)['anio'])->toBeNull(); // futuro
});

// --- Fuentes -----------------------------------------------------------------------------

test('lee la ficha de Wikipedia respetando plantillas y enlaces anidados', function () {
    $wiki = <<<'WIKI'
Texto previo.
{{Infobox mobile phone
| name = Samsung Galaxy A13 / A13 LTE
| brand = [[Samsung Electronics|Samsung]]
| released = {{Start date|2022|03|25}}<ref>{{cite web|url=x|title=y}}</ref>
| announced = {{Start date|2022|03|04}}
}}
WIKI;

    $p = ParserInfoboxTelefono::parametros($wiki);

    expect(ParserInfoboxTelefono::texto($p['brand']))->toBe('Samsung')
        ->and(ParserInfoboxTelefono::texto($p['released']))->toBe('2022 03 25')
        ->and(PlanificadorAnios::nombresDeFicha($p['name']))->toBe(['Samsung Galaxy A13', 'A13 LTE'])
        ->and(ParserInfoboxTelefono::parametros('sin ficha'))->toBeNull();
});

test('los iPhone usan la fila Released (no Announced) y expanden colspan', function () {
    $wiki = <<<'WIKI'
{| class="wikitable"
!scope="col"|[[iPhone 15]] Plus
!scope="col"|[[iPhone 15]]
!scope="col"|[[iPhone 14]]
|-
!scope="row" {{rh}}|Announced
|colspan=2|September 12, 2023
|September 7, 2022
|-
!scope="row" {{rh}}|Released
|colspan=2|September 22, 2023
|September 16, 2022
|-
|}
WIKI;

    $r = ParserWikipediaIphone::lanzamientos($wiki)['lanzamientos'];

    expect(array_column($r, 'texto', 'modelo'))->toBe([
        'iPhone 15 Plus' => 'September 22, 2023',
        'iPhone 15' => 'September 22, 2023',
        'iPhone 14' => 'September 16, 2022',
    ]);
});

// --- Asociación con el catálogo -------------------------------------------------------------

function ficha(string $titulo, string $cuerpo, int $revid = 1): array
{
    return ['titulo' => $titulo, 'revid' => $revid, 'wikitext' => "{{Infobox mobile phone\n{$cuerpo}\n}}"];
}

test('asocia solo por clave exacta, informa conflictos y deja Unknown lo que no encuentra', function () {
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $apple = Marca::obtenerOCrear('APPLE');
    $nuevo = fn ($marca, $modelo, $clave) => Dispositivo::create(['marca_id' => $marca->id, 'modelo' => $modelo, 'clave' => $clave]);
    $a13 = $nuevo($samsung, 'Galaxy A13', 'a13');
    $a135g = $nuevo($samsung, 'Galaxy A13 5G', 'a135g');
    $s21 = $nuevo($samsung, 'Galaxy S21', 's21');
    $iphone11 = $nuevo($apple, 'iPhone 11', '11');

    $p = new PlanificadorAnios(anioActual: 2026);
    $p->agregarIphone([['modelo' => 'iPhone 11', 'texto' => 'September 20, 2019', 'tabla' => 1]], 99);
    $p->agregarFichas([
        ficha('Samsung Galaxy A13', "| name = Samsung Galaxy A13\n| brand = Samsung\n| released = {{Start date|2022|3|25}}"),
        // Dos artículos que dicen años distintos para el S21 → conflicto.
        ficha('Samsung Galaxy S21', "| brand = Samsung\n| released = January 29, 2021", 2),
        ficha('Samsung Galaxy S21 (smartphone)', "| brand = Samsung\n| released = 2020", 3),
    ]);
    $plan = collect($p->planificar()['dispositivos'])->keyBy('id');

    expect($plan[$a13->id]['anio'])->toBe(2022)
        ->and($plan[$a13->id]['estado'])->toBe('confirmado')
        ->and($plan[$a13->id]['fuente'])->toBe('wikipedia:Samsung Galaxy A13#rev=1')
        ->and($plan[$a135g->id]['anio'])->toBeNull() // "A13" no se asigna al "A13 5G"
        ->and($plan[$a135g->id]['estado'])->toBe('sin_dato')
        ->and($plan[$s21->id]['estado'])->toBe('conflicto')
        ->and($plan[$s21->id]['anio'])->toBeNull()
        ->and($plan[$iphone11->id]['anio'])->toBe(2019)
        ->and($plan[$iphone11->id]['fuente'])->toBe('wikipedia:List of iPhone models#rev=99');
});

test('una ficha con fechas por variante asigna a cada modelo la suya; las capacidades no son modelos', function () {
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $apple = Marca::obtenerOCrear('APPLE');
    $a13 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy A13', 'clave' => 'a13']);
    $a135g = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy A13 5G', 'clave' => 'a135g']);
    $se = Dispositivo::create(['marca_id' => $apple->id, 'modelo' => 'iPhone 6s', 'clave' => '6s']);

    $p = new PlanificadorAnios(anioActual: 2026);
    $p->agregarFichas([
        ficha('Samsung Galaxy A13', "| name = Samsung Galaxy A13 / A13 5G\n| brand = Samsung\n| released = 5G: December 3, 2021; LTE: March 25, 2022"),
        // "16 GB" / "32 GB" no son variantes de modelo: un solo modelo → primera fecha.
        ficha('iPhone 6s', "| brand = Apple\n| released = 16 GB: September 25, 2015; 32 GB: September 7, 2016", 2),
    ]);
    $plan = collect($p->planificar()['dispositivos'])->keyBy('id');

    expect($plan[$a13->id]['anio'])->toBe(2022)
        ->and($plan[$a135g->id]['anio'])->toBe(2021)
        ->and($plan[$a13->id]['fuente'])->toContain('[variante]')
        ->and($plan[$se->id]['anio'])->toBe(2015);
});

test('no cruza modelos entre marcas ni por diferencias de guiones', function () {
    $xiaomi = Marca::obtenerOCrear('XIAOMI');
    $redmi = Marca::obtenerOCrear('REDMI');
    $nokia = Marca::obtenerOCrear('NOKIA');
    $mi8 = Dispositivo::create(['marca_id' => $xiaomi->id, 'modelo' => 'Mi 8', 'clave' => '8']);
    $redmi8 = Dispositivo::create(['marca_id' => $redmi->id, 'modelo' => 'Redmi 8', 'clave' => '8']);
    $c200 = Dispositivo::create(['marca_id' => $nokia->id, 'modelo' => 'Nokia C200', 'clave' => 'c200']);

    $p = new PlanificadorAnios(anioActual: 2026);
    $p->agregarFichas([
        // Ficha de Redmi fabricada por Xiaomi, con etiquetas sueltas "8:" / "8A:".
        ficha('Redmi 8', "| name = Redmi 8 / Redmi 8A\n| brand = Redmi\n| manufacturer = Xiaomi\n| released = '''8:''' 2019 09 25 ; '''8A:''' 2020 10 12"),
        // "C2-00" y "C200" dan la misma clave, pero son teléfonos distintos.
        ficha('Nokia C2-00', "| brand = Nokia\n| released = June 2011", 2),
    ]);
    $plan = collect($p->planificar()['dispositivos'])->keyBy('id');

    expect($plan[$redmi8->id]['anio'])->toBe(2019)
        ->and($plan[$mi8->id]['anio'])->toBeNull()   // el "8" del Redmi no es el Mi 8
        ->and($plan[$c200->id]['anio'])->toBeNull(); // C2-00 (2011) no es el C200
});

// --- Comando completo (sobre SQLite de prueba) -----------------------------------------------

/** Arma fuentes falsas en storage y un catálogo + inventario chicos. */
function prepararAnios(): array
{
    Storage::fake();
    $iphone = json_encode(['parse' => ['revid' => 5, 'wikitext' => "{|\n!scope=\"col\"|[[iPhone 11]]\n|-\n!scope=\"row\" {{rh}}|Released\n|September 20, 2019\n|-\n|}"]]);
    $fichas = json_encode([ficha('Samsung Galaxy A13', "| brand = Samsung\n| released = March 25, 2022")]);
    Storage::put('catalogo-dispositivos/original/iphone.json', $iphone);
    Storage::put('catalogo-dispositivos/original/fichas.json', $fichas);
    Storage::put('catalogo-dispositivos/original/checksums.json', json_encode([
        'wikipedia_iphone' => ['archivo' => 'catalogo-dispositivos/original/iphone.json', 'sha256' => hash('sha256', $iphone)],
        'wikipedia_infobox' => ['archivo' => 'catalogo-dispositivos/original/fichas.json', 'sha256' => hash('sha256', $fichas)],
    ]));

    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $apple = Marca::obtenerOCrear('APPLE');
    $a13 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy A13', 'clave' => 'a13']);
    $a13->codigos()->create(['codigo' => 'SM-A135F']);
    Dispositivo::create(['marca_id' => $apple->id, 'modelo' => 'iPhone 11', 'clave' => '11']);
    Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy Raro', 'clave' => 'raro']);

    $articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13 OLED', 'precio_venta' => 1000,
        'stock' => 3, 'stock_minimo' => 1, 'en_camino' => 0, 'activo' => true]);
    $articulo->dispositivos()->attach($a13->id);
    $articulo->proveedores()->attach(Proveedor::firstOrCreate(['nombre' => 'ITECNICO'])->id, ['coste_usdt' => 9.5]);

    app()->instance(VerificadorRespaldo::class, new class extends VerificadorRespaldo
    {
        public function verificar(?string $ruta): array
        {
            return [];
        }
    });

    return [$a13, $articulo];
}

test('la simulación no escribe nada en la base', function () {
    prepararAnios();
    $antes = AuditoriaCatalogo::instantanea();

    $this->artisan('catalogo:anios', ['--dry-run' => true])->assertSuccessful();

    expect(AuditoriaCatalogo::instantanea())->toBe($antes)
        ->and(Dispositivo::whereNotNull('anio_lanzamiento')->count())->toBe(0)
        ->and(Csv::leer('catalogo-dispositivos/anios/propuesta-anios.csv'))->toHaveCount(3);
});

test('guardar exige --confirmar', function () {
    prepararAnios();

    $this->artisan('catalogo:anios')->assertFailed();
    expect(Dispositivo::whereNotNull('anio_verificado_at')->count())->toBe(0);
});

test('guarda años y NULL, sin duplicar ni tocar artículos, compatibilidades, proveedores ni códigos', function () {
    [$a13, $articulo] = prepararAnios();
    $huella = IntegridadInventario::huella();
    $antes = AuditoriaCatalogo::instantanea();

    $this->artisan('catalogo:anios', ['--confirmar' => true, '--respaldo' => 'x.dump'])->assertSuccessful();
    $this->artisan('catalogo:anios', ['--confirmar' => true, '--respaldo' => 'x.dump'])->assertSuccessful(); // idempotente

    $anios = Dispositivo::pluck('anio_lanzamiento', 'modelo')->all();

    expect($anios)->toBe(['Galaxy A13' => 2022, 'iPhone 11' => 2019, 'Galaxy Raro' => null])
        ->and(Dispositivo::where('modelo', 'Galaxy A13')->value('anio_fuente'))->toBe('wikipedia:Samsung Galaxy A13#rev=1')
        ->and(Dispositivo::whereNull('anio_verificado_at')->count())->toBe(0) // también los Unknown quedan verificados
        ->and(Dispositivo::count())->toBe(3)
        ->and(AuditoriaCatalogo::duplicados())->toBe(['por_nombre' => 0, 'por_clave' => 0])
        ->and(AuditoriaCatalogo::diferencias($antes, AuditoriaCatalogo::instantanea()))->toBe([])
        ->and(IntegridadInventario::huella())->toBe($huella)
        ->and($articulo->dispositivos()->pluck('dispositivos.id')->all())->toBe([$a13->id])
        ->and($a13->codigos()->pluck('codigo')->all())->toBe(['SM-A135F'])
        ->and((float) $articulo->proveedores()->first()->pivot->coste_usdt)->toBe(9.5);
});

test('si algo fuera del año cambia durante la escritura, se deshace todo', function () {
    prepararAnios();

    // Simula un cambio indebido: al actualizar un dispositivo, alguien toca un precio.
    DB::listen(function ($q) {
        static $hecho = false;
        if (! $hecho && str_starts_with(strtolower($q->sql), 'update "dispositivos"')) {
            $hecho = true;
            DB::table('articulos_inventario')->update(['precio_venta' => 1]);
        }
    });

    $this->artisan('catalogo:anios', ['--confirmar' => true, '--respaldo' => 'x.dump'])->assertFailed();

    expect(Dispositivo::whereNotNull('anio_lanzamiento')->count())->toBe(0)
        ->and((float) ArticuloInventario::value('precio_venta'))->toBe(1000.0);
});
