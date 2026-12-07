<?php

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Support\Inventario\ClasificadorModelo;
use App\Support\Inventario\IntegridadInventario;
use Illuminate\Support\Facades\Storage;

function clasificar(string $modelo, ?string $descripcion = null): array
{
    return (new ClasificadorModelo)->clasificar($modelo, $descripcion);
}

// --- Clasificación de los textos reales --------------------------------------

test('separa modelos, marco, calidad y proveedor detectado (ITECNICO no es calidad)', function () {
    $r = clasificar('A15/A15 5G OLED C/M ITECNICO');

    expect($r['dispositivos'])->toBe(['A15', 'A15 5G'])
        ->and($r['con_marco'])->toBeTrue()
        ->and($r['calidad'])->toBe('OLED')
        ->and($r['proveedor_detectado'])->toBe('ITECNICO')
        ->and($r['estado'])->toBe('auto');
});

test('CROWN es proveedor detectado, nunca calidad', function () {
    $r = clasificar('A05 CROWN');

    expect($r['dispositivos'])->toBe(['A05'])
        ->and($r['calidad'])->toBeNull()
        ->and($r['proveedor_detectado'])->toBe('CROWN');
});

test('la calidad solo toma ORIGINAL, OLED o INCELL', function () {
    expect(clasificar('A30 INCELL C/M')['calidad'])->toBe('INCELL')
        ->and(clasificar('HOT 50 PRO ORIGINAL')['calidad'])->toBe('ORIGINAL')
        ->and(clasificar('S24 ULTRA C/M ITECNICO')['calidad'])->toBeNull();
});

test('negro queda vacío y blanco se guarda como color', function () {
    $negro = clasificar('IPHONE 6 NEGRO');
    $blanco = clasificar('IPHONE 6 BLANCO');

    expect($negro['dispositivos'])->toBe(['IPHONE 6'])
        ->and($negro['color'])->toBeNull()
        ->and($blanco['color'])->toBe('Blanco');
});

test('muchos modelos con C/M al final', function () {
    $r = clasificar('E14/G04/G04S/G24/G24 POWER C/M');

    expect($r['dispositivos'])->toBe(['E14', 'G04', 'G04S', 'G24', 'G24 POWER'])
        ->and($r['con_marco'])->toBeTrue()
        ->and($r['estado'])->toBe('auto');
});

test('deja pendientes los fragmentos dudosos en vez de adivinar', function () {
    expect(clasificar('Y9S/Y PRIME')['estado'])->toBe('pendiente')
        ->and(clasificar('IPHONE 8/20SE 2020 BLANCO')['estado'])->toBe('pendiente')
        ->and(clasificar('IPHONE 12/12 PRO ITECNICO')['estado'])->toBe('pendiente')
        ->and(clasificar('IPHONE XS GX')['motivos'])->toContain('palabra sin clasificar: GX')
        ->and(clasificar('E6S/E6I S/M')['motivos'])->toContain('tiene S/M');
});

test('un solo modelo sin número o que empieza con número es un nombre completo', function () {
    expect(clasificar('MOTO EDGE')['estado'])->toBe('auto')
        ->and(clasificar('70 5G')['estado'])->toBe('auto')
        ->and(clasificar('2.2')['dispositivos'])->toBe(['2.2']);
});

test('de la descripción ignora el código de Byte y guarda compatibles y notas para revisar', function () {
    $r = clasificar('A12', 'Compatibles: A02, A125F | Byte MS-A02-A022-O | REVISAR: JM sin confirmar');

    expect($r['compatibles_texto'])->toBe('A02, A125F')
        ->and($r['notas_revision'])->toBe('REVISAR: JM sin confirmar')
        ->and(json_encode($r))->not->toContain('MS-A02')
        ->and($r['dispositivos'])->toBe(['A12']); // "Compatibles:" no se vincula
});

// --- Comandos ------------------------------------------------------------------

function articuloOriginal(string $marca, string $modelo, ?string $descripcion = null): ArticuloInventario
{
    return ArticuloInventario::create([
        'marca' => $marca, 'modelo' => $modelo, 'descripcion' => $descripcion,
        'precio_venta' => 17500, 'stock' => 5, 'stock_minimo' => 2, 'en_camino' => 1, 'activo' => true,
    ]);
}

test('proponer genera el CSV sin modificar la base de datos', function () {
    Storage::fake();
    articuloOriginal('SAMSUNG', 'A13 4G/A23 5G/M13', 'Byte M-AM33');
    articuloOriginal('HUAWEI', 'Y9S/Y PRIME');
    $antes = IntegridadInventario::huella();

    $this->artisan('inventario:proponer-compatibilidades')->assertSuccessful();

    $csv = Storage::get('migracion/propuesta-compatibilidades.csv');
    expect($csv)->toContain('A13 4G | A23 5G | M13')
        ->and($csv)->toContain('pendiente')
        ->and($csv)->not->toContain('M-AM33')
        ->and(IntegridadInventario::huella())->toBe($antes)
        ->and(Dispositivo::count())->toBe(0);
});

test('aplicar vincula solo las filas auto, no toca precios ni stock, no asigna proveedores y es idempotente', function () {
    Storage::fake();
    $a = articuloOriginal('SAMSUNG', 'A15/A15 5G OLED C/M ITECNICO', 'Byte M-A15OD');
    $b = articuloOriginal('SAMSUNG', 'A15 INCELL C/M');
    $pendiente = articuloOriginal('HUAWEI', 'Y9S/Y PRIME');
    // La migración ya registró ITECNICO y CROWN como proveedores.
    expect(Proveedor::whereIn('nombre', ['ITECNICO', 'CROWN'])->count())->toBe(2);
    $antes = IntegridadInventario::huella();

    $this->artisan('inventario:proponer-compatibilidades')->assertSuccessful();

    // Simulación: no guarda nada.
    $this->artisan('inventario:aplicar-compatibilidades', ['--dry-run' => true])->assertSuccessful();
    expect(Dispositivo::count())->toBe(0);

    $this->artisan('inventario:aplicar-compatibilidades')->assertSuccessful();
    $this->artisan('inventario:aplicar-compatibilidades')->assertSuccessful(); // idempotente

    expect(Dispositivo::pluck('modelo')->sort()->values()->all())->toBe(['A15', 'A15 5G'])
        ->and($a->dispositivos()->count())->toBe(2)
        ->and($b->dispositivos()->pluck('modelo')->all())->toBe(['A15']) // reutiliza el mismo dispositivo
        ->and($pendiente->dispositivos()->count())->toBe(0)
        ->and($a->fresh()->calidad)->toBe('OLED')
        ->and($a->fresh()->con_marco)->toBeTrue()
        ->and($b->fresh()->calidad)->toBe('INCELL')
        ->and($a->proveedores()->count())->toBe(0) // ITECNICO no se vincula
        ->and(IntegridadInventario::huella())->toBe($antes);
});

test('aplicar usa los dispositivos del catálogo importado en vez de duplicarlos', function () {
    Storage::fake();
    // Así quedan en la base después de catalogo:importar: marca del catálogo + nombre de la fuente + clave.
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $apple = Marca::obtenerOCrear('APPLE');
    $galaxyA13 = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'Galaxy A13', 'clave' => 'a13']);
    $iphone11 = Dispositivo::create(['marca_id' => $apple->id, 'modelo' => 'iPhone 11', 'clave' => '11']);

    $a = articuloOriginal('SAMSUNG', 'A13/A23 OLED');
    $b = articuloOriginal('IPHONE', 'IPHONE 11');

    $this->artisan('inventario:proponer-compatibilidades')->assertSuccessful();
    $this->artisan('inventario:aplicar-compatibilidades')->assertSuccessful();

    expect($a->dispositivos()->pluck('dispositivos.id')->sort()->values()->all())
        ->toContain($galaxyA13->id)
        ->and($b->dispositivos()->pluck('dispositivos.id')->all())->toBe([$iphone11->id])
        ->and(Dispositivo::where('modelo', 'A13')->exists())->toBeFalse()       // no duplicó el A13
        ->and(Marca::where('nombre', 'IPHONE')->exists())->toBeFalse() // usó APPLE
        ->and(Dispositivo::where('modelo', 'A23')->value('clave'))->toBe('a23');  // el nuevo guarda su clave
});
