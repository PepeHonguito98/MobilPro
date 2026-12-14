<?php

/**
 * Importador del catálogo de herramientas: vista previa, duplicados, correcciones, fotos y
 * confirmación manual. Trabaja con una carpeta de origen temporal (nunca con la real) y
 * comprueba que no se toca stock ni artículos existentes.
 */

use App\Models\ArticuloInventario;
use App\Models\Auditoria;
use App\Models\InventarioMovimiento;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Inventario\ImportadorHerramientas;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;

const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

beforeEach(function () {
    $this->sinRolImplicito();
    $this->origen = sys_get_temp_dir().'/mp_herr_'.uniqid();
    $this->fotos = sys_get_temp_dir().'/mp_herr_fotos_'.uniqid();
    File::ensureDirectoryExists($this->origen.'/imagenes');
    $png = base64_decode(PNG_1X1);
    File::put($this->origen.'/imagenes/herramienta_fila_010.png', $png);
    File::put($this->origen.'/imagenes/herramienta_fila_011.png', $png.'x');
    File::put($this->origen.'/imagenes/herramienta_fila_012.png', $png.'y');

    $item = fn (int $fila, string $nombre, ?int $precio, ?string $imagen) => [
        'id_origen' => "HERRAMIENTAS-FILA-{$fila}", 'nombre' => $nombre, 'precio_original' => $precio ? '$'.number_format($precio, 0, ',', '.') : '',
        'disponibilidad_original' => 'DISPONIBLE', 'imagen' => $imagen, 'precio_importable' => $precio, 'unidad_precio' => null,
        'categoria' => 'Herramientas', 'fila_excel' => $fila, 'observacion' => null,
    ];
    File::put($this->origen.'/productos_herramientas.json', json_encode([
        $item(10, 'DESTORNILLADOR  PARA IPHONE', 8000, 'imagenes/herramienta_fila_010.png'),
        $item(11, 'CABLE DE COBRE PARA SOLDAR 0,01MM', 5000, 'imagenes/herramienta_fila_011.png'),
        $item(12, 'CABLE DE COBRE PARA SOLDAR 0,02MM', 5000, 'imagenes/herramienta_fila_012.png'),
        $item(13, 'PINZA CERAMICA', 10000, null),
        $item(14, 'MALLA SOLDANTE', null, null),
    ]));
    File::put($this->origen.'/manifest.json', json_encode(['imagenes' => [
        ['archivo' => 'imagenes/herramienta_fila_010.png', 'distancia_filas' => 2, 'sha256' => hash('sha256', $png)],
    ]]));
    ImportadorHerramientas::usarCarpetas($this->origen, $this->fotos);

    $this->admin = User::factory()->create();
    UsuarioRol::create(['user_id' => $this->admin->id, 'rol' => 'admin_programador']);
    $this->admin = $this->admin->fresh();
});

afterEach(function () {
    File::deleteDirectory($this->origen);
    File::deleteDirectory($this->fotos);
    ImportadorHerramientas::usarCarpetas(null);
});

function previa(): array
{
    return collect(ImportadorHerramientas::vistaPrevia()['items'])->keyBy('id')->all();
}

test('la vista previa lista nombre, precio exacto y foto, y señala lo que falta', function () {
    $p = previa();

    expect($p)->toHaveCount(5)
        ->and($p['HERRAMIENTAS-FILA-10']['nombre'])->toBe('DESTORNILLADOR PARA IPHONE') // espacios dobles limpiados
        ->and($p['HERRAMIENTAS-FILA-10']['precio'])->toBe('8000.00')
        ->and($p['HERRAMIENTAS-FILA-10']['foto']['distancia'])->toBe(2)
        ->and($p['HERRAMIENTAS-FILA-10']['avisos'])->toContain('Foto asociada por cercanía (2 fila/s de distancia en el Excel): verificá que sea la correcta.')
        ->and($p['HERRAMIENTAS-FILA-13']['foto'])->toBeNull()
        ->and($p['HERRAMIENTAS-FILA-14']['problemas'])->toContain('Falta un precio válido.');
});

test('los cables 0,01 y 0,02 no se toman por duplicados, pero sí un nombre igual o casi igual', function () {
    expect(ImportadorHerramientas::parecido('CABLE DE COBRE 0,01MM', 'CABLE DE COBRE 0,02MM'))->toBeNull()
        ->and(ImportadorHerramientas::parecido('ESTAÑO EN PASTA 183ºC', 'ESTAÑO EN PASTA 138ºC'))->toBeNull()
        ->and(ImportadorHerramientas::parecido('Pinza  Cerámica', 'PINZA CERAMICA'))->toBe('exacto')
        ->and(ImportadorHerramientas::parecido('TIJERA DE ACERO TIPO U', 'TIJERAS DE ACERO TIPO U'))->toBe('similar');
});

test('detecta duplicados contra el inventario: exacto se omite, parecido queda pendiente', function () {
    ArticuloInventario::create(['categoria' => 'otro', 'modelo' => 'Pinza Ceramica', 'precio_venta' => 9000, 'stock' => 4, 'activo' => true]);
    ArticuloInventario::create(['categoria' => 'otro', 'modelo' => 'DESTORNILLADOR PARA IPHONE X', 'precio_venta' => 7000, 'stock' => 1, 'activo' => true]);

    $p = previa();

    expect($p['HERRAMIENTAS-FILA-13']['duplicados'][0]['tipo'])->toBe('exacto')
        ->and($p['HERRAMIENTAS-FILA-13']['accion'])->toBe('omitir')
        ->and($p['HERRAMIENTAS-FILA-10']['duplicados'][0]['tipo'])->toBe('similar')
        ->and($p['HERRAMIENTAS-FILA-10']['accion'])->toBe('pendiente')
        ->and(ImportadorHerramientas::vistaPrevia()['puede_confirmar'])->toBeFalse();
});

test('no confirma con datos por corregir; con las correcciones crea con stock 0 y sin tocar existentes', function () {
    $existente = ArticuloInventario::create(['categoria' => 'otro', 'modelo' => 'Pinza Ceramica', 'precio_venta' => 9000, 'stock' => 4, 'activo' => true]);
    $movimientos = InventarioMovimiento::count();

    expect(fn () => ImportadorHerramientas::confirmar($this->admin))->toThrow(RuntimeException::class);
    expect(ArticuloInventario::count())->toBe(1);

    ImportadorHerramientas::corregir('HERRAMIENTAS-FILA-14', ['precio' => '3500,50']);
    ImportadorHerramientas::corregir('HERRAMIENTAS-FILA-11', ['nombre' => 'CABLE COBRE 0,01 (corregido)', 'precio' => '6000']);

    $informe = ImportadorHerramientas::confirmar($this->admin);

    expect($informe['creados'])->toHaveCount(4)->and($informe['omitidos'])->toBe(1);
    $malla = ArticuloInventario::where('modelo', 'MALLA SOLDANTE')->first();
    expect($malla->categoria)->toBe('otro')
        ->and($malla->getRawOriginal('precio_venta'))->toEqual('3500.50')
        ->and($malla->stock)->toBe(0)
        ->and($malla->descripcion)->toContain('DISPONIBLE')->toContain('no es stock')
        ->and(ArticuloInventario::where('modelo', 'CABLE COBRE 0,01 (corregido)')->value('precio_venta'))->toEqual('6000.00');
    // El existente y el stock no se tocaron: sin movimientos, sin duplicar.
    expect($existente->fresh()->stock)->toBe(4)
        ->and((float) $existente->fresh()->getRawOriginal('precio_venta'))->toBe(9000.0)
        ->and(ArticuloInventario::where('modelo', 'like', 'Pinza%')->count())->toBe(1)
        ->and(InventarioMovimiento::count())->toBe($movimientos)
        ->and(Auditoria::where('accion', 'inventario.importar')->count())->toBe(4);
    // La foto quedó asociada al artículo creado.
    $iphone = ArticuloInventario::where('modelo', 'DESTORNILLADOR PARA IPHONE')->first();
    expect(ImportadorHerramientas::fotoDeArticulo($iphone->id))->not->toBeNull()
        ->and(ImportadorHerramientas::fotoDeArticulo($malla->id))->toBeNull();
});

test('una segunda confirmación no vuelve a crear lo ya importado', function () {
    ImportadorHerramientas::corregir('HERRAMIENTAS-FILA-14', ['precio' => '3500']);
    ImportadorHerramientas::confirmar($this->admin);
    $total = ArticuloInventario::count();

    expect(fn () => ImportadorHerramientas::confirmar($this->admin))->toThrow(RuntimeException::class)
        ->and(ArticuloInventario::count())->toBe($total)
        ->and(previa()['HERRAMIENTAS-FILA-10']['accion'])->toBe('omitir');
});

test('dos artículos a crear con el mismo nombre bloquean hasta omitir uno', function () {
    ImportadorHerramientas::corregir('HERRAMIENTAS-FILA-14', ['precio' => '3500']);
    ImportadorHerramientas::corregir('HERRAMIENTAS-FILA-13', ['nombre' => 'MALLA SOLDANTE']);

    expect(ImportadorHerramientas::vistaPrevia()['puede_confirmar'])->toBeFalse();

    ImportadorHerramientas::corregir('HERRAMIENTAS-FILA-13', ['decision' => 'omitir']);

    expect(ImportadorHerramientas::vistaPrevia()['puede_confirmar'])->toBeTrue();
});

test('se puede subir, quitar y restaurar la foto; solo imágenes', function () {
    $this->actingAs($this->admin);
    $id = 'HERRAMIENTAS-FILA-13';
    $ruta = route('panel.inventario.importar-herramientas.foto.subir', $id);

    $this->post($ruta, ['foto' => UploadedFile::fake()->create('virus.php', 5)])->assertSessionHasErrors('foto');
    $this->post($ruta, ['foto' => UploadedFile::fake()->createWithContent('pinza.png', base64_decode(PNG_1X1))])->assertSessionHas('success');
    expect(previa()[$id]['foto']['origen'])->toBe('subida');
    $this->get(route('panel.inventario.importar-herramientas.foto', $id))->assertOk();

    $this->delete(route('panel.inventario.importar-herramientas.foto.quitar', 'HERRAMIENTAS-FILA-10'));
    expect(previa()['HERRAMIENTAS-FILA-10']['foto'])->toBeNull();
    $this->post(route('panel.inventario.importar-herramientas.foto.restaurar', 'HERRAMIENTAS-FILA-10'));
    expect(previa()['HERRAMIENTAS-FILA-10']['foto']['origen'])->toBe('lote');
});

test('no modifica los archivos de origen y restablecer descarta las correcciones', function () {
    $antes = hash_file('sha256', $this->origen.'/productos_herramientas.json');
    ImportadorHerramientas::corregir('HERRAMIENTAS-FILA-14', ['precio' => '3500']);
    ImportadorHerramientas::restablecer();

    expect(hash_file('sha256', $this->origen.'/productos_herramientas.json'))->toBe($antes)
        ->and(previa()['HERRAMIENTAS-FILA-14']['precio'])->toBeNull();
});

test('un precio inválido o un identificador ajeno se rechazan', function () {
    expect(fn () => ImportadorHerramientas::corregir('HERRAMIENTAS-FILA-10', ['precio' => '-5']))->toThrow(RuntimeException::class)
        ->and(fn () => ImportadorHerramientas::corregir('HERRAMIENTAS-FILA-10', ['precio' => 'abc']))->toThrow(RuntimeException::class)
        ->and(fn () => ImportadorHerramientas::corregir('HERRAMIENTAS-FILA-999', ['precio' => '5']))->toThrow(RuntimeException::class);

    $this->actingAs($this->admin)->get('/panel/inventario/importar-herramientas/..%2F..%2F.env/foto')->assertNotFound();
});

test('solo quien edita inventario puede usar el importador', function () {
    $asistente = User::factory()->create();
    UsuarioRol::create(['user_id' => $asistente->id, 'rol' => 'asistente']);
    $sinRol = User::factory()->create();

    foreach ([$asistente->fresh(), $sinRol->fresh()] as $u) {
        $this->actingAs($u)->get('/panel/inventario/importar-herramientas')->assertForbidden();
        $this->actingAs($u)->post('/panel/inventario/importar-herramientas/confirmar', ['categoria' => 'otro', 'confirmo' => true])->assertForbidden();
        $this->actingAs($u)->get('/panel/inventario/importar-herramientas/HERRAMIENTAS-FILA-10/foto')->assertForbidden();
    }
    expect(ArticuloInventario::count())->toBe(0);
});

test('un invitado va al login', function () {
    $this->get('/panel/inventario/importar-herramientas')->assertRedirect(route('login'));
    $this->post('/panel/inventario/importar-herramientas/confirmar')->assertRedirect(route('login'));
});

test('la página muestra la vista previa y la confirmación exige tildar', function () {
    $this->actingAs($this->admin)
        ->get('/panel/inventario/importar-herramientas')
        ->assertInertia(fn ($page) => $page->component('Inventario/ImportarHerramientas')
            ->where('previa.resumen.total', 5)->where('base', 'real'));

    $this->actingAs($this->admin)->post('/panel/inventario/importar-herramientas/confirmar', ['categoria' => 'otro'])
        ->assertSessionHasErrors('confirmo');
    expect(ArticuloInventario::count())->toBe(0);
});
