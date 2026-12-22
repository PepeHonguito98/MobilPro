<?php

/** Planillas de Google para clientes (una de repuestos y otra de equipos): qué datos salen, cuándo se envía y qué pasa si Google falla. Google siempre simulado. */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Support\Demo\ModoDemo;
use App\Support\Inventario\Planilla\LanzadorPlanilla;
use App\Support\Inventario\Planilla\ListaClientes;
use App\Support\Inventario\Planilla\ModelosDelTexto;
use App\Support\Inventario\Planilla\Sincronizador;
use App\Support\Inventario\Stock;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    Http::preventStrayRequests();
    $this->admin = e17Usuario('admin_programador');

    // Carpeta propia: la clave de prueba nunca toca la de la cuenta de servicio verdadera.
    $this->almacen = sys_get_temp_dir().'/mobilpro-planilla-'.uniqid();
    File::ensureDirectoryExists($this->almacen.'/app/private/google');
    $this->almacenReal = storage_path();
    app()->useStoragePath($this->almacen);
    File::put($this->almacen.'/openssl.cnf', "[req]\ndistinguished_name=dn\n[dn]\n");
    $clave = openssl_pkey_new(['private_key_bits' => 2048, 'config' => $this->almacen.'/openssl.cnf']);
    openssl_pkey_export($clave, $privada, null, ['config' => $this->almacen.'/openssl.cnf']);
    $this->publica = openssl_pkey_get_details($clave)['key'];
    File::put($this->almacen.'/app/private/google/clave.json', json_encode(['client_email' => 'prueba@ejemplo.test', 'private_key' => $privada]));
    config(['services.google_sheets' => ['planilla' => 'https://docs.google.com/spreadsheets/d/PLANILLA-1/edit#gid=0', 'planilla_equipos' => 'PLANILLA-2', 'clave' => 'clave.json']]);

    LanzadorPlanilla::$lanzamientosFingidos = 0;

    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $this->dispositivo = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy A13']);
    $this->modulo = ArticuloInventario::create(['categoria' => 'modulo', 'marca_id' => $samsung->id, 'precio_venta' => '25000.50', 'stock' => 7341,
        'stock_minimo' => 2, 'en_camino' => 8652, 'activo' => true, 'calidad' => 'OLED', 'descripcion' => 'nota interna secreta']);
    $this->modulo->guardarCompatibilidades($this->dispositivo->id, []);
    $this->modulo->proveedores()->attach(Proveedor::create(['nombre' => 'PROVEEDOR RESERVADO'])->id, ['coste_usdt' => '6.27', 'preferido' => true]);
});

afterEach(function () {
    app()->useStoragePath($this->almacenReal);
    File::deleteDirectory($this->almacen);
});

/**
 * Google simulado. $hojas: las que ya tiene el documento de repuestos (con su formato); $a1: lo que dice su primera celda;
 * $hoja1: lo escrito en la «Hoja 1» del documento de equipos.
 *
 * @param  list<array{0: int, 1: string, 2?: array<string, mixed>}>  $hojas
 */
function pcGoogle(array $hojas = [[0, 'Hoja 1']], int $estado = 200, int $estadoEquipos = 200, string $a1 = 'Actualizado: 01/12/2026 10:00', array $hoja1 = []): void
{
    $lista = fn (array $h) => ['sheets' => array_map(fn ($x) => ['properties' => ['sheetId' => $x[0], 'title' => $x[1]]] + ($x[2] ?? []), $h)];
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'permiso-x', 'expires_in' => 3600]),
        '*/PLANILLA-1/values/*' => Http::response(['values' => [[$a1]]]),
        '*/PLANILLA-1?*' => Http::response($lista($hojas), $estado),
        '*/PLANILLA-1:batchUpdate' => Http::response([], $estado),
        '*/PLANILLA-2/values/*' => Http::response($hoja1 === [] ? [] : ['values' => $hoja1]),
        '*/PLANILLA-2?*' => Http::response($lista([[0, 'Hoja 1']]), $estadoEquipos),
        '*/PLANILLA-2:batchUpdate' => Http::response([], $estadoEquipos),
    ]);
}

/** Pedidos del último envío a un documento (1 = repuestos, 2 = equipos). */
function pcEnviado(int $documento = 1): array
{
    $r = Http::recorded(fn (Request $r) => str_ends_with($r->url(), "PLANILLA-{$documento}:batchUpdate"))->last();

    return $r === null ? [] : $r[0]->data()['requests'];
}

function pcEnvios(int $documento = 1): int
{
    return Http::recorded(fn (Request $r) => str_ends_with($r->url(), "PLANILLA-{$documento}:batchUpdate"))->count();
}

/** Celdas de una hoja del último envío, buscada por su título. */
function pcFilas(string $titulo, int $documento = 1): array
{
    return collect(pcEnviado($documento))->pluck('updateCells.rows')->filter()
        ->first(fn ($f) => $f[0]['values'][0]['userEnteredValue']['stringValue'] === $titulo);
}

/** Un color de la API, en hexadecimal. */
function pcColor(array $estilo): string
{
    $c = $estilo['rgbColor'];

    return sprintf('%02X%02X%02X', round($c['red'] * 255), round($c['green'] * 255), round($c['blue'] * 255));
}

/** Filas de una hoja de la lista, sin agrupar. */
function pcLista(string $documento, string $hoja): array
{
    return array_merge(...array_column(ListaClientes::documentos()[$documento][$hoja]['grupos'], 'filas'));
}

function pcLibre(string $nombre, array $cambios = []): ArticuloInventario
{
    return ArticuloInventario::create($cambios + ['categoria' => 'otro', 'modelo' => $nombre, 'precio_venta' => '100', 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
}

test('la lista lleva disponibilidad y precio, sin cantidades, costos, proveedor ni notas', function () {
    $documentos = ListaClientes::documentos();

    expect($documentos['repuestos']['Módulos'])->toBe(['titulo' => 'LISTA DE MÓDULOS', 'grupos' => [
        ['marca' => 'SAMSUNG', 'filas' => [['GALAXY A13 OLED', '25000.50', 'DISPONIBLE']]],
    ]])
        ->and(json_encode($documentos))->not->toContain('7341')->not->toContain('8652')->not->toContain('6.27')
        ->not->toContain('PROVEEDOR RESERVADO')->not->toContain('secreta')->not->toContain('SECRETA');
});

test('cada lista va en su documento, con una hoja por tipo de repuesto', function () {
    $documentos = ListaClientes::documentos();

    expect(array_keys($documentos['repuestos']))->toBe(['Módulos', 'Glass', 'Baterías', 'Subplacas', 'Tapas', 'Refaccionados', 'Insumos, accesorios y otros'])
        ->and(array_keys($documentos['equipos']))->toBe(['Equipos']);
});

/** Artículo vinculado al catálogo: «MARCA modelo» del principal y de los demás compatibles. */
function pcVinculado(array $modelos, array $cambios = []): ArticuloInventario
{
    $dispositivos = array_map(fn (array $m) => Dispositivo::firstOrCreate(['marca_id' => Marca::obtenerOCrear($m[0])->id, 'modelo' => $m[1]]), $modelos);
    $a = ArticuloInventario::create($cambios + ['categoria' => 'glass', 'marca_id' => $dispositivos[0]->marca_id, 'precio_venta' => '10', 'stock' => 1,
        'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
    $a->guardarCompatibilidades($dispositivos[0]->id, array_map(fn ($d) => $d->id, array_slice($dispositivos, 1)));

    return $a;
}

test('hay un renglón por modelo compatible, cada uno debajo de su marca y sin repetirla', function () {
    pcVinculado([['APPLE', 'iPhone 11']]);
    pcVinculado([['ZZMARCA', 'Zzmarca Uno']]);
    pcVinculado([['MOTOROLA', 'motorola edge 30'], ['MOTOROLA', 'moto g(20)'], ['SAMSUNG', 'Galaxy A13']], ['con_marco' => true]);

    expect(ListaClientes::documentos()['repuestos']['Glass']['grupos'])->toBe([
        ['marca' => 'SAMSUNG', 'filas' => [['GALAXY A13 C/M', '10.00', 'DISPONIBLE']]],
        ['marca' => 'MOTOROLA', 'filas' => [['MOTO G(20) C/M', '10.00', 'DISPONIBLE'], ['EDGE 30 C/M', '10.00', 'DISPONIBLE']]],
        ['marca' => 'IPHONE', 'filas' => [['IPHONE 11', '10.00', 'DISPONIBLE']]],
        ['marca' => 'ZZMARCA', 'filas' => [['UNO', '10.00', 'DISPONIBLE']]],
    ]);
});

test('un modelo con varios repuestos queda en un renglón: el disponible más caro', function (array $repuestos, array $esperado) {
    foreach ($repuestos as [$precio, $stock]) {
        pcVinculado([['SAMSUNG', 'Galaxy A22 5G']], ['precio_venta' => $precio, 'stock' => $stock]);
    }

    expect(pcLista('repuestos', 'Glass'))->toBe([['GALAXY A22 5G', ...$esperado]]);
})->with([
    'todos disponibles' => [[['9000', 2], ['18000', 3], ['17000', 9]], ['18000.00', 'DISPONIBLE']],
    'el más caro sin stock' => [[['19500', 0], ['18000', 8]], ['18000.00', 'DISPONIBLE']],
    'ninguno disponible' => [[['16000', 0], ['17000', 0]], ['17000.00', 'SIN STOCK']],
    'uno sin precio' => [[['0', 5], ['17000', 1]], ['17000.00', 'DISPONIBLE']],
    'ninguno con precio' => [[['0', 0], ['0', 1]], [null, 'DISPONIBLE']],
]);

test('ordena por familia y número, como la lista del local', function () {
    foreach (['Galaxy S20', 'Galaxy J6', 'Galaxy A13', 'Galaxy Note20', 'Galaxy A05s', 'Galaxy M10', 'Galaxy A9'] as $m) {
        pcVinculado([['SAMSUNG', $m]]);
    }

    expect(array_column(pcLista('repuestos', 'Glass'), 0))
        ->toBe(['GALAXY A05S', 'GALAXY A9', 'GALAXY A13', 'GALAXY M10', 'GALAXY S20', 'GALAXY NOTE20', 'GALAXY J6']);
});

test('sin compatibilidades cargadas separa los modelos que dice el texto', function (string $texto, array $modelos) {
    expect(ModelosDelTexto::separar($texto))->toBe($modelos);
})->with([
    'código al final' => ['A02S/A03S (HQ50S-SLC50)', ['A02S (HQ50S-SLC50)', 'A03S (HQ50S-SLC50)']],
    'código sin paréntesis' => ['A15/A15 5G BA156', ['A15 BA156', 'A15 5G BA156']],
    'con marco no separa' => ['K8 C/M', ['K8 C/M']],
    'con marco vale para todos' => ['K22/K22+ C/M', ['K22 C/M', 'K22+ C/M']],
    'línea escrita una vez' => ['IPHONE 12/12 PRO FOXCONN', ['IPHONE 12 FOXCONN', 'IPHONE 12 PRO FOXCONN']],
    'línea Note' => ['REDMI NOTE 10 4G/NOTE 10S/11T', ['REDMI NOTE 10 4G', 'REDMI NOTE 10S', 'REDMI NOTE 11T']],
    'otra marca' => ['REDMI 14C/POCO C75 (BN5X)', ['REDMI 14C (BN5X)', 'POCO C75 (BN5X)']],
    'un código no es un modelo' => ['40 SE/TLP049C8', ['40 SE/TLP049C8']],
]);

test('un modelo de otra marca escrito en el texto va debajo de esa marca', function () {
    ArticuloInventario::create(['categoria' => 'bateria', 'marca_id' => Marca::obtenerOCrear('REDMI')->id, 'modelo' => 'REDMI 14C/POCO C75', 'precio_venta' => '10',
        'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);

    expect(ListaClientes::documentos()['repuestos']['Baterías']['grupos'])->toBe([
        ['marca' => 'REDMI', 'filas' => [['REDMI 14C', '10.00', 'DISPONIBLE']]],
        ['marca' => 'POCO', 'filas' => [['POCO C75', '10.00', 'DISPONIBLE']]],
    ]);
});

test('distingue sin stock, precio sin cargar, artículos inactivos y equipos con stock sin cargar', function () {
    pcLibre('Alcohol', ['stock' => 0]);
    pcLibre('Cinta', ['precio_venta' => '0']);
    pcLibre('Retirado', ['activo' => false]);
    EquipoVenta::create(['dispositivo_id' => $this->dispositivo->id, 'condicion' => 'usado', 'ram_gb' => 4, 'almacenamiento_gb' => 128, 'precio_venta' => '150000', 'stock' => null]);

    expect(pcLista('repuestos', 'Insumos, accesorios y otros'))->toBe([['ALCOHOL', '100.00', 'SIN STOCK'], ['CINTA', null, 'DISPONIBLE']])
        ->and(pcLista('equipos', 'Equipos'))->toBe([['GALAXY A13 · 4 GB / 128 GB · USADO', '150000.00', 'CONSULTAR']]);
});

test('crea las hojas que faltan, reutiliza las existentes y ajusta su tamaño a la lista', function () {
    pcGoogle([[0, 'Hoja 1'], [1, 'Glass']]);

    $this->artisan('inventario:planilla')->expectsOutputToContain('Repuestos: planilla actualizada')->assertSuccessful();

    $pedidos = collect(pcEnviado());
    expect($pedidos->pluck('addSheet.properties')->filter()->pluck('title', 'sheetId')->all())
        ->toBe([2 => 'Módulos', 3 => 'Baterías', 4 => 'Subplacas', 5 => 'Tapas', 6 => 'Refaccionados', 7 => 'Insumos, accesorios y otros'])
        // Nunca se escribe sobre otra hoja de la planilla.
        ->and($pedidos->pluck('updateCells.range.sheetId')->filter(fn ($id) => $id !== null)->values()->all())->toBe([2, 1, 3, 4, 5, 6, 7])
        // Cuatro filas fijas, la marca y un producto; una hoja vacía deja una fila libre.
        ->and($pedidos->pluck('updateSheetProperties.properties.gridProperties.rowCount')->filter()->values()->all())->toBe([6, 5, 5, 5, 5, 5, 5])
        ->and(collect(pcEnviado(2))->pluck('addSheet.properties.title')->filter()->values()->all())->toBe(['Equipos']);
});

test('lleva el diseño de la lista del local', function () {
    pcGoogle();

    app(Sincronizador::class)->enviar();

    $filas = pcFilas('LISTA DE MÓDULOS');
    $texto = fn (array $fila) => array_map(fn ($c) => $c['userEnteredValue']['stringValue'] ?? $c['userEnteredValue']['numberValue'], $fila['values']);
    expect($texto($filas[1]))->toBe(['LA CLÍNICA DEL CELULAR'])
        ->and($texto($filas[2])[0])->toStartWith('Consultá disponibilidad antes de realizar tu pedido. · Actualizado: ')
        ->and($texto($filas[3]))->toBe(['DETALLE', 'PRECIO', 'DISPONIBILIDAD'])
        ->and($texto($filas[4]))->toBe(['SAMSUNG'])
        ->and($texto($filas[5]))->toBe(['GALAXY A13 OLED', 25000.5, 'DISPONIBLE']);

    $hoja = collect(pcEnviado())->filter(fn ($p) => (data_get($p, '*.range.sheetId')[0] ?? data_get($p, '*.rule.ranges.0.sheetId')[0] ?? data_get($p, '*.bandedRange.range.sheetId')[0] ?? null) === 1);
    $fondos = $hoja->pluck('repeatCell.cell.userEnteredFormat.backgroundColorStyle')->filter()->map(pcColor(...))->values()->all();
    $anchos = $hoja->pluck('updateDimensionProperties')->where('range.dimension', 'COLUMNS')->pluck('properties.pixelSize')->values()->all();
    $reglas = $hoja->pluck('addConditionalFormatRule.rule.booleanRule')->filter()
        ->mapWithKeys(fn ($r) => [$r['condition']['values'][0]['userEnteredValue'] => pcColor($r['format']['backgroundColorStyle'])]);
    expect($fondos)->toBe(['FF9900', '212121', 'F3F3F3', '000000'])
        ->and($anchos)->toBe([440, 150, 190])
        ->and($reglas)->toHaveCount(21)
        ->and($reglas['=($A5="SAMSUNG")*($C5="")=1'])->toBe('12289F')
        ->and($reglas['DISPONIBLE'])->toBe('33A854')->and($reglas['SIN STOCK'])->toBe('D83030')
        ->and($hoja->pluck('addBanding')->filter())->toHaveCount(1);
});

test('cada envío reemplaza el formato anterior de la hoja en lugar de acumularlo', function () {
    pcGoogle([[5, 'Módulos', ['conditionalFormats' => [['ranges' => []], ['ranges' => []]], 'bandedRanges' => [['bandedRangeId' => 77]]]]]);

    app(Sincronizador::class)->enviar();

    $pedidos = collect(pcEnviado());
    expect($pedidos->pluck('deleteConditionalFormatRule')->filter()->values()->all())->toBe([['sheetId' => 5, 'index' => 0], ['sheetId' => 5, 'index' => 0]])
        ->and($pedidos->pluck('deleteBanding.bandedRangeId')->filter()->values()->all())->toBe([77]);
});

test('quita la «Hoja 1» del documento de equipos solo si está vacía', function (array $contenido, int $borradas) {
    pcGoogle(hoja1: $contenido);

    app(Sincronizador::class)->enviar();

    expect(collect(pcEnviado(2))->pluck('deleteSheet')->filter())->toHaveCount($borradas)
        ->and(collect(pcEnviado())->pluck('deleteSheet')->filter())->toHaveCount(0);
})->with(['vacía' => [[], 1], 'con notas' => [[['mis notas']], 0]]);

test('borra las hojas que creaba antes, solo si son suyas y con los equipos ya enviados', function (int $estadoEquipos, string $a1, array $borradas) {
    pcGoogle([[0, 'Hoja 1'], [7, 'Repuestos'], [8, 'Equipos'], [9, 'Notas']], estadoEquipos: $estadoEquipos, a1: $a1);

    app(Sincronizador::class)->enviar();

    expect(collect(pcEnviado())->pluck('deleteSheet.sheetId')->filter()->values()->all())->toBe($borradas);
})->with([
    'equipos enviados' => [200, 'Actualizado: 01/12/2026 10:00', [7, 8]],
    'equipos con error' => [403, 'Actualizado: 01/12/2026 10:00', [7]],
    'hojas del usuario con ese nombre' => [200, 'Mis repuestos', []],
]);

test('un documento con error no frena al otro y se reintenta después de una espera', function () {
    pcGoogle(estadoEquipos: 403);
    $s = app(Sincronizador::class);

    $r = $s->enviar();
    expect($r['enviados'])->toBe(['repuestos'])->and($r['errores']['equipos'])->toContain('compartila como Editor')
        ->and($s->enviar())->toBe(['enviados' => [], 'errores' => []]);

    $this->modulo->fresh()->update(['precio_venta' => '30000']);
    expect($s->enviar()['enviados'])->toBe(['repuestos']);
});

test('sin el enlace de equipos envía los repuestos y avisa; con el mismo enlace no mezcla las listas', function () {
    config(['services.google_sheets.planilla_equipos' => null]);
    pcGoogle();
    expect(app(Sincronizador::class)->enviar())->toBe(['enviados' => ['repuestos'], 'errores' => []])
        ->and(Sincronizador::resumen()['documentos'][1])->toMatchArray(['url' => null, 'error' => 'Falta el enlace de esta planilla (GOOGLE_SHEETS_PLANILLA_EQUIPOS).']);

    config(['services.google_sheets.planilla_equipos' => 'PLANILLA-1']);
    $r = app(Sincronizador::class)->enviar(forzar: true);
    expect($r['enviados'])->toBe(['repuestos'])->and($r['errores']['equipos'])->toContain('El enlace es el mismo');
});

test('firma el pedido de acceso con la clave de la cuenta de servicio', function () {
    pcGoogle();

    app(Sincronizador::class)->enviar();

    $pedido = Http::recorded(fn (Request $r) => str_contains($r->url(), 'oauth2'))->sole()[0]; // uno solo para los dos documentos
    [$cabecera, $datos, $firma] = explode('.', $pedido['assertion']);
    $decodificar = fn (string $t) => base64_decode(strtr($t, '-_', '+/'));
    expect(openssl_verify("{$cabecera}.{$datos}", $decodificar($firma), $this->publica, OPENSSL_ALGO_SHA256))->toBe(1)
        ->and(json_decode($decodificar($datos), true))->toMatchArray(['iss' => 'prueba@ejemplo.test', 'scope' => 'https://www.googleapis.com/auth/spreadsheets']);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), ':batchUpdate') && $r->hasHeader('Authorization', 'Bearer permiso-x'));
});

test('los textos viajan como texto y el precio como número', function () {
    pcLibre('=IMPORTXML("http://malo")');
    pcGoogle();

    app(Sincronizador::class)->enviar();

    $fila = pcFilas('LISTA DE INSUMOS, ACCESORIOS Y OTROS')[4]['values'];
    expect($fila[0]['userEnteredValue'])->toBe(['stringValue' => '=IMPORTXML("HTTP://MALO")'])
        ->and($fila[1]['userEnteredValue'])->toEqual(['numberValue' => 100]);
});

test('solo vuelve a enviar cuando cambia algo que el cliente ve', function () {
    pcGoogle();
    $s = app(Sincronizador::class);

    expect($s->enviar()['enviados'])->toBe(['equipos', 'repuestos'])->and($s->enviar()['enviados'])->toBe([]);

    // Sigue habiendo stock: para el cliente no cambió nada.
    Stock::mover($this->modulo->fresh(), -1, 'ajuste_manual', null, $this->admin);
    expect($s->enviar()['enviados'])->toBe([]);

    Stock::mover($this->modulo->fresh(), -7340, 'ajuste_manual', null, $this->admin);
    expect($s->enviar()['enviados'])->toBe(['repuestos'])->and(json_encode(pcEnviado()))->toContain('SIN STOCK');

    $this->modulo->fresh()->update(['precio_venta' => '30000']);
    expect($s->enviar()['enviados'])->toBe(['repuestos'])->and(pcEnvios())->toBe(3)->and(pcEnvios(2))->toBe(1);
});

test('si Google falla avisa qué hacer, guarda el error y reintenta aunque la lista no cambie', function () {
    pcGoogle(estado: 403, estadoEquipos: 403);

    $this->artisan('inventario:planilla')->expectsOutputToContain('compartila como Editor con prueba@ejemplo.test')->assertFailed();

    expect(Sincronizador::resumen()['documentos'][0]['enviado'])->toBeNull()
        ->and(Sincronizador::resumen()['documentos'][0]['error'])->toContain('La planilla no está compartida');

    Http::swap(new Factory);
    pcGoogle();
    expect(app(Sincronizador::class)->enviar()['enviados'])->toBe(['equipos', 'repuestos'])
        ->and(Sincronizador::resumen()['documentos'][0]['error'])->toBeNull()
        ->and(Sincronizador::resumen()['documentos'][0]['enviado'])->not->toBeNull();
});

test('un rechazo de Google dice qué falta, sin mostrar la clave', function (int $lectura, array $error, string $aviso) {
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'permiso-x', 'expires_in' => 3600]),
        '*:batchUpdate' => Http::response(['error' => $error], 403),
        'sheets.googleapis.com/*' => Http::response($lectura === 200 ? ['sheets' => []] : ['error' => $error], $lectura),
    ]);

    $this->artisan('inventario:planilla')->expectsOutputToContain($aviso)->assertFailed();

    expect(Sincronizador::resumen()['documentos'][0]['error'])->toContain($aviso)->not->toContain('PRIVATE KEY')->not->toContain('permiso-x');
})->with([
    'API sin activar' => [403, ['message' => 'disabled', 'details' => [['reason' => 'SERVICE_DISABLED'], ['locale' => 'en-US']]], 'Falta activar Google Sheets API'],
    'sin compartir' => [403, ['message' => 'The caller does not have permission'], 'compartila como Editor con prueba@ejemplo.test'],
    'compartida solo para ver' => [200, ['message' => 'The caller does not have permission'], 'poné como Editor a prueba@ejemplo.test'],
    'otro motivo' => [403, ['message' => 'Proyecto suspendido', 'details' => [['reason' => 'CONSUMER_SUSPENDED']]], 'Google rechazó el acceso: Proyecto suspendido'],
]);

test('sin conexión o sin la clave el aviso es claro', function () {
    Http::fake(['*' => Http::failedConnection()]);
    $this->artisan('inventario:planilla')->expectsOutputToContain('No hay conexión con Google')->assertFailed();

    File::delete($this->almacen.'/app/private/google/clave.json');
    $this->artisan('inventario:planilla')->expectsOutputToContain('Falta la clave de la cuenta de servicio')->assertFailed();
});

test('la simulación no se conecta a Google', function () {
    Http::fake();

    $this->artisan('inventario:planilla', ['--dry-run' => true])->expectsOutputToContain('no se envió nada')->assertSuccessful();

    Http::assertNothingSent();
});

test('la demo nunca se envía ni muestra la planilla', function () {
    Http::fake();
    $anterior = DB::getDefaultConnection();
    DB::setDefaultConnection(ModoDemo::CONEXION);
    try {
        expect(fn () => app(Sincronizador::class)->enviar())->toThrow(RuntimeException::class, 'nunca desde la demo')
            ->and(Sincronizador::resumen())->toBeNull();
    } finally {
        DB::setDefaultConnection($anterior);
    }
    Http::assertNothingSent();
});

/** Simula el proceso en marcha (o una ventana de consola): toma el candado. */
function pcProceso()
{
    $candado = fopen(LanzadorPlanilla::candado(), 'c');
    flock($candado, LOCK_EX);

    return $candado;
}

test('la actualización automática no corre dos veces a la vez', function () {
    Http::fake();
    $proceso = pcProceso();

    $this->artisan('inventario:planilla', ['--seguir' => true])->expectsOutputToContain('ya está en marcha')->assertFailed();

    fclose($proceso);
    Http::assertNothingSent();
});

test('el proceso termina solo cuando se apaga desde el panel', function () {
    Http::fake();

    $this->artisan('inventario:planilla', ['--seguir' => true, '--desde-panel' => true])->expectsOutputToContain('apagada')->assertSuccessful();

    Http::assertNothingSent();
});

test('se enciende y se apaga desde el panel', function () {
    $this->actingAs($this->admin);
    $cambiar = fn (bool $v) => $this->put(route('panel.inventario.planilla.automatica'), ['encendida' => $v]);

    $cambiar(true)->assertSessionHas('success');
    expect(Sincronizador::encendida())->toBeTrue()->and(LanzadorPlanilla::$lanzamientosFingidos)->toBe(1);

    $cambiar(false)->assertSessionHas('success');
    expect(Sincronizador::encendida())->toBeFalse();

    // Una ventana de consola con la versión anterior no avisa que está en marcha: hay que cerrarla.
    $proceso = pcProceso();
    $cambiar(true)->assertSessionHas('error');
    expect(Sincronizador::encendida())->toBeFalse();

    // Se apagó y se volvió a encender enseguida: el mismo proceso sigue.
    Sincronizador::latir();
    $cambiar(true)->assertSessionHas('success');
    expect(LanzadorPlanilla::$lanzamientosFingidos)->toBe(1);
    fclose($proceso);
});

test('si se reinició la PC vuelve a arrancar al abrir Inventario, una sola vez', function () {
    config(['inertia.ssr.enabled' => false]);
    $abrir = fn () => $this->actingAs($this->admin)->get(route('panel.inventario'))->assertOk();

    $abrir();
    expect(LanzadorPlanilla::$lanzamientosFingidos)->toBe(0);

    Sincronizador::marcarEncendida();
    $abrir();
    $abrir();
    expect(LanzadorPlanilla::$lanzamientosFingidos)->toBe(1);
});

test('«Actualizar ahora» envía las dos planillas y muestra lo que falló', function () {
    pcGoogle();
    $this->actingAs($this->admin);

    $this->post(route('panel.inventario.planilla.enviar'))->assertSessionHas('success', 'Planillas actualizadas.');
    $this->post(route('panel.inventario.planilla.enviar'));
    expect(pcEnvios())->toBe(2)->and(pcEnvios(2))->toBe(2);

    Http::swap(new Factory);
    pcGoogle(estadoEquipos: 404);
    $this->post(route('panel.inventario.planilla.enviar'))
        ->assertSessionHas('error', 'Equipos: Google no encuentra la planilla: revisá el enlace configurado (GOOGLE_SHEETS_PLANILLA_EQUIPOS).');

    $turno = Cache::lock('inventario.planillas.enviando', 60);
    $turno->get();
    $this->post(route('panel.inventario.planilla.enviar'))->assertSessionHas('error');
    $turno->release();
});

test('los botones exigen el permiso de editar inventario', function () {
    Http::fake();
    $this->actingAs(e17Usuario('vendedor'));

    $this->post(route('panel.inventario.planilla.enviar'))->assertForbidden();
    $this->put(route('panel.inventario.planilla.automatica'), ['encendida' => true])->assertForbidden();

    expect(Sincronizador::encendida())->toBeFalse();
    Http::assertNothingSent();
});

test('inventario muestra las planillas solo a quien edita y solo si hay alguna configurada', function () {
    config(['inertia.ssr.enabled' => false]); // con Vite en marcha, Inertia le haría un pedido propio
    $ver = fn ($u) => $this->actingAs($u)->get(route('panel.inventario'));

    $ver($this->admin)->assertInertia(fn (Assert $p) => $p->where('planilla.encendida', false)
        ->where('planilla.documentos.0.url', 'https://docs.google.com/spreadsheets/d/PLANILLA-1')
        ->where('planilla.documentos.1.url', 'https://docs.google.com/spreadsheets/d/PLANILLA-2'));
    $ver(e17Usuario('vendedor'))->assertInertia(fn (Assert $p) => $p->where('planilla', null));

    config(['services.google_sheets.planilla' => null, 'services.google_sheets.planilla_equipos' => null]);
    $ver($this->admin)->assertInertia(fn (Assert $p) => $p->where('planilla', null));
});
