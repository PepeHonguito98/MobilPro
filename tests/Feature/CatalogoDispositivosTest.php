<?php

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Support\Catalogo\ComparadorInventario;
use App\Support\Catalogo\ConstructorCatalogo;
use App\Support\Catalogo\Csv;
use App\Support\Catalogo\Normalizador;
use App\Support\Catalogo\ParserWikipediaIphone;
use App\Support\Inventario\IntegridadInventario;
use Illuminate\Support\Facades\Storage;

function filaGoogle(string $branding, string $marketing, string $device, string $model, int $fila = 2): array
{
    return compact('branding', 'marketing', 'device', 'model', 'fila');
}

/** Arma el comparador con un catálogo en memoria, igual que lo haría el CSV. */
function comparadorCon(array $filasGoogle, array $iphone = []): ComparadorInventario
{
    $c = new ConstructorCatalogo;
    $c->agregarGoogle($filasGoogle, '2026-12-02');
    $c->agregarWikipedia($iphone, 'revid 1');
    $r = $c->resultado();

    $modelos = array_map(fn ($f) => array_combine(['marca', 'modelo_comercial', 'clave', 'nombres_en_fuente', 'codenames', 'cantidad_codigos', 'fuente', 'fecha_fuente', 'estado', 'observaciones'], $f), $r['modelos']);
    $codigos = array_map(fn ($f) => array_combine(['marca', 'modelo_comercial', 'clave', 'codigo', 'region', 'estado', 'fuente', 'fila_origen', 'fecha_fuente'], $f), $r['codigos']);

    return new ComparadorInventario($modelos, $codigos);
}

// --- Normalizador ----------------------------------------------------------------

test('reconoce códigos técnicos y rechaza nombres comerciales o codenames', function () {
    expect(Normalizador::pareceCodigo('SM-A135F', 'Galaxy A13', 'a13', 'SAMSUNG'))->toBeTrue()
        ->and(Normalizador::pareceCodigo('JKM-LX1', 'HUAWEI Y9 2019', 'HWJKM-H', 'HUAWEI'))->toBeTrue()
        ->and(Normalizador::pareceCodigo('Redmi Note 8', 'Redmi Note 8', 'ginkgo', 'REDMI'))->toBeFalse()
        ->and(Normalizador::pareceCodigo('GINKGO', 'Redmi Note 8', 'ginkgo', 'REDMI'))->toBeFalse()
        ->and(Normalizador::pareceCodigo('moto g84 5G', 'moto g84 5G', 'bangkk', 'MOTOROLA'))->toBeFalse();
});

test('la clave une escrituras distintas del mismo modelo y quita la marca o serie', function () {
    expect(Normalizador::clave('REDMI', 'Redmi Note 8 pro'))->toBe(Normalizador::clave('REDMI', 'Redmi Note 8 Pro'))
        ->and(Normalizador::clave('SAMSUNG', 'Galaxy A13'))->toBe('a13')
        ->and(Normalizador::clave('SAMSUNG', 'A13'))->toBe('a13')
        ->and(Normalizador::clave('APPLE', 'IPHONE 11 PRO MAX'))->toBe(Normalizador::clave('APPLE', 'iPhone 11 Pro Max'))
        ->and(Normalizador::clave('MOTOROLA', 'Motorola'))->toBe('motorola'); // la marca sola no queda vacía
});

test('los alias de marca son explícitos y Redmi no se fusiona con Xiaomi', function () {
    expect(Normalizador::marca('LGE'))->toBe('LG')
        ->and(Normalizador::marca('TCT (Alcatel)'))->toBe('ALCATEL')
        ->and(Normalizador::marca('Redmi'))->toBe('REDMI')
        ->and(Normalizador::marca('Xiaomi'))->toBe('XIAOMI')
        ->and(Normalizador::marca('Marca Desconocida'))->toBeNull()
        ->and(Normalizador::marcaDeInventario('iphone'))->toBe('APPLE');
});

test('tablets, TV y relojes se separan, los teléfonos no', function () {
    expect(Normalizador::esNoTelefono('Galaxy Tab A'))->toBeTrue()
        ->and(Normalizador::esNoTelefono('MatePad 11'))->toBeTrue()
        ->and(Normalizador::esNoTelefono('Galaxy Watch Ultra'))->toBeTrue()
        ->and(Normalizador::esNoTelefono('Galaxy A13'))->toBeFalse()
        ->and(Normalizador::esNoTelefono('Redmi Note 8 Pro'))->toBeFalse();
});

// --- Constructor del catálogo ---------------------------------------------------------

test('agrupa variantes, separa no-teléfonos e incompletos y marca códigos en conflicto', function () {
    $c = new ConstructorCatalogo;
    $c->agregarGoogle([
        filaGoogle('samsung', 'Galaxy A13', 'a13', 'SM-A135F'),
        filaGoogle('samsung', 'Galaxy A13', 'a13', 'SM-A135M'),
        filaGoogle('samsung', 'Galaxy Tab A', 'gta', 'SM-T290'),
        filaGoogle('Redmi', 'Redmi Note 8', 'ginkgo', 'Redmi Note 8'),
        filaGoogle('Redmi', '', 'x', 'M1908C3JG'),
        filaGoogle('Huawei', 'HUAWEI Y9 2019', 'HWJKM-H', 'JKM-LX1'),
        filaGoogle('Huawei', 'HUAWEI Y8s', 'HWJKM-H', 'JKM-LX1'),
        filaGoogle('Marca X', 'Phone 1', 'p1', 'P-001'),
    ], '2026-12-02');
    $r = $c->resultado();

    $a13 = collect($r['modelos'])->firstWhere(2, 'a13');
    $y9 = collect($r['modelos'])->firstWhere(2, 'y92019');

    expect($a13[5])->toBe(2)->and($a13[8])->toBe('ok')
        ->and($y9[8])->toBe('dudoso')
        ->and($r['no_telefonos'])->toHaveCount(1)
        ->and(collect($r['incompletos'])->pluck(6)->all())->toContain('sin nombre comercial', 'el campo Model no parece un código técnico (no se usa)')
        ->and(collect($r['duplicados'])->firstWhere(0, 'codigo_en_conflicto')[2])->toBe('JKM-LX1')
        ->and($r['totales']['fuera_de_alcance'])->toBe(1);
});

test('el parser de Wikipedia asigna los números de modelo a su columna', function () {
    $wiki = <<<'WIKI'
{| class="wikitable"
!scope="colgroup" colspan=3|Model
!scope="col"|[[iPhone 11 Pro]] Max
!scope="col"|[[iPhone SE (2nd generation)|iPhone SE<br /><small>(2nd generation)</small>]]
|-
!scope="row" colspan=2 {{rh}}|Model number
|A2161<br />A2218<br />A2220
|A2275<br />A2296<br />A2298
|-
|}
WIKI;

    $r = ParserWikipediaIphone::parsear($wiki);

    expect($r['avisos'])->toBe([])
        ->and($r['modelos'][0]['modelo'])->toBe('iPhone 11 Pro Max')
        ->and($r['modelos'][0]['codigos'])->toBe(['A2161', 'A2218', 'A2220'])
        ->and($r['modelos'][1]['modelo'])->toBe('iPhone SE (2nd generation)');
});

test('el parser de Wikipedia no adivina si faltan celdas', function () {
    $wiki = "{|\n!scope=\"col\"|[[iPhone 7]]\n!scope=\"col\"|[[iPhone 8]]\n|-\n!scope=\"row\"|Model number\n|A1660\n|-\n|}";

    $r = ParserWikipediaIphone::parsear($wiki);

    expect($r['modelos'])->toBe([])->and($r['avisos'])->toHaveCount(1);
});

// --- Comparación -----------------------------------------------------------------------

test('clasifica en segura, probable o no encontrada sin forzar coincidencias', function () {
    $comparador = comparadorCon([
        filaGoogle('samsung', 'Galaxy A13', 'a13', 'SM-A135F'),
        filaGoogle('POCO', 'POCO C65', 'c65', '2310FPCA4G'),
    ], [['modelo' => 'iPhone 11', 'codigos' => ['A2111'], 'tabla' => 1]]);

    $segura = $comparador->comparar('SAMSUNG', 'A13');
    $flex = $comparador->comparar('SAMSUNG', 'A13 4G');
    $relacionada = $comparador->comparar('REDMI', 'POCO C65');
    $pendiente = $comparador->comparar('SAMSUNG', 'A13', articuloPendiente: true);

    expect($segura['categoria'])->toBe('segura')
        ->and($segura['codigos'])->toBe(['SM-A135F'])
        ->and($comparador->comparar('IPHONE', 'IPHONE 11')['codigos'])->toBe(['A2111'])
        ->and($flex['categoria'])->toBe('probable')
        ->and($flex['codigos'])->toBe([]) // solo las seguras llevan códigos
        ->and($relacionada['categoria'])->toBe('probable')
        ->and($pendiente['categoria'])->toBe('probable')
        ->and($comparador->comparar('SAMSUNG', 'Z99')['categoria'])->toBe('no_encontrada');
});

test('los comandos generan los archivos y no escriben en la base de datos', function () {
    Storage::fake();
    ArticuloInventario::create([
        'marca' => 'SAMSUNG', 'modelo' => 'A13/A23 OLED', 'precio_venta' => 1000,
        'stock' => 3, 'stock_minimo' => 1, 'en_camino' => 0, 'activo' => true,
    ]);
    $antes = IntegridadInventario::huella();

    $csv = "Retail Branding,Marketing Name,Device,Model\nsamsung,Galaxy A13,a13,SM-A135F\nsamsung,Galaxy Tab A,gta,SM-T290\n";
    $google = "\xFF\xFE".mb_convert_encoding($csv, 'UTF-16LE', 'UTF-8');
    $wiki = json_encode(['parse' => ['revid' => 1, 'wikitext' => '']]);
    Storage::put('catalogo-dispositivos/original/g.csv', $google);
    Storage::put('catalogo-dispositivos/original/w.json', $wiki);
    Storage::put('catalogo-dispositivos/original/checksums.json', json_encode([
        'google_play' => ['archivo' => 'catalogo-dispositivos/original/g.csv', 'sha256' => hash('sha256', $google), 'last_modified' => 'Wed, 02 Dec 2026 10:00:00 GMT'],
        'wikipedia_iphone' => ['archivo' => 'catalogo-dispositivos/original/w.json', 'sha256' => hash('sha256', $wiki), 'revid' => 1],
    ]));

    $this->artisan('catalogo:normalizar')->assertSuccessful();
    $this->artisan('catalogo:comparar-inventario')->assertSuccessful();

    $comparacion = collect(Csv::leer('catalogo-dispositivos/comparacion-inventario.csv'));

    expect(Csv::leer('catalogo-dispositivos/no-telefonos.csv'))->toHaveCount(1)
        ->and($comparacion->firstWhere('modelo_buscado', 'A13')['categoria'])->toBe('segura')
        ->and($comparacion->firstWhere('modelo_buscado', 'A23')['categoria'])->toBe('no_encontrada')
        ->and(Dispositivo::count())->toBe(0)
        ->and(IntegridadInventario::huella())->toBe($antes);
});

test('normalizar se niega a trabajar si un original cambió después de descargarlo', function () {
    Storage::fake();
    Storage::put('catalogo-dispositivos/original/g.csv', 'alterado');
    Storage::put('catalogo-dispositivos/original/checksums.json', json_encode([
        'google_play' => ['archivo' => 'catalogo-dispositivos/original/g.csv', 'sha256' => str_repeat('0', 64)],
    ]));

    $this->artisan('catalogo:normalizar')->assertFailed();
});
