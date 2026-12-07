<?php

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Support\Catalogo\Csv;
use App\Support\Catalogo\VerificadorRespaldo;
use App\Support\Inventario\IntegridadInventario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Catálogo chico con un modelo ok, uno dudoso, un código en conflicto y un iPhone. */
function prepararCatalogo(): void
{
    Storage::fake();
    $c = 'catalogo-dispositivos';
    $fecha = '2026-12-02';

    Storage::put("{$c}/original/checksums.json", json_encode([
        'google_play' => ['sha256' => str_repeat('a', 64)],
        'wikipedia_iphone' => ['revid' => 99],
    ]));
    Csv::escribir("{$c}/catalogo-modelos.csv", ['marca', 'modelo_comercial', 'clave', 'nombres_en_fuente', 'codenames', 'cantidad_codigos', 'fuente', 'fecha_fuente', 'estado', 'observaciones'], [
        ['SAMSUNG', 'Galaxy A13', 'a13', 'Galaxy A13', 'a13', 2, 'google_play', $fecha, 'ok', ''],
        ['SAMSUNG', 'Galaxy A23', 'a23', 'Galaxy A23', 'a23', 1, 'google_play', $fecha, 'ok', ''],
        ['HUAWEI', 'HUAWEI Y9 2019', 'y92019', 'HUAWEI Y9 2019', 'HWJKM-H', 1, 'google_play', $fecha, 'dudoso', 'códigos compartidos con otro modelo: JKM-LX1'],
        ['APPLE', 'iPhone 11', '11', 'iPhone 11', '', 1, 'wikipedia', 'revid 99', 'ok', ''],
    ]);
    Csv::escribir("{$c}/catalogo-codigos.csv", ['marca', 'modelo_comercial', 'clave', 'codigo', 'region', 'estado', 'fuente', 'fila_origen', 'fecha_fuente'], [
        ['SAMSUNG', 'Galaxy A13', 'a13', 'SM-A135F', '', 'ok', 'google_play', '10', $fecha],
        ['SAMSUNG', 'Galaxy A13', 'a13', 'SM-A135M', '', 'ok', 'google_play', '11', $fecha],
        ['SAMSUNG', 'Galaxy A23', 'a23', 'SM-A235F', '', 'ok', 'google_play', '12', $fecha],
        ['HUAWEI', 'HUAWEI Y9 2019', 'y92019', 'JKM-LX1', '', 'conflicto', 'google_play', '13', $fecha],
        ['APPLE', 'iPhone 11', '11', 'A2111', '', 'ok', 'wikipedia', 'tabla 2', 'revid 99'],
    ]);
}

function articuloDePrueba(): ArticuloInventario
{
    return ArticuloInventario::create([
        'marca' => 'SAMSUNG', 'modelo' => 'A13 OLED', 'precio_venta' => 1000,
        'stock' => 3, 'stock_minimo' => 1, 'en_camino' => 0, 'activo' => true,
    ]);
}

/** Respaldo siempre válido (en los tests no hay PostgreSQL). */
function respaldoValido(): void
{
    app()->instance(VerificadorRespaldo::class, new class extends VerificadorRespaldo
    {
        public function verificar(?string $ruta): array
        {
            return [];
        }
    });
}

test('la simulación informa todo y no escribe nada en la base', function () {
    prepararCatalogo();
    articuloDePrueba();
    // Dispositivo cargado a mano que coincide con el catálogo.
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $manual = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A23']);
    $antes = [IntegridadInventario::huella(), Marca::count(), Dispositivo::count(), DB::table('dispositivo_codigos')->count()];

    $this->artisan('catalogo:importar', ['--dry-run' => true])->assertSuccessful();

    $resumen = json_decode(Storage::get('catalogo-dispositivos/simulacion/resumen.json'), true);
    $asociaciones = Csv::leer('catalogo-dispositivos/simulacion/asociaciones.csv');

    expect([IntegridadInventario::huella(), Marca::count(), Dispositivo::count(), DB::table('dispositivo_codigos')->count()])->toBe($antes)
        ->and($resumen['totales'])->toMatchArray([
            'marcas_nuevas' => 1,        // APPLE; HUAWEI no, porque solo tiene un modelo dudoso
            'marcas_existentes' => 1,    // SAMSUNG
            'modelos_crear' => 2,        // Galaxy A13 + iPhone 11
            'codigos_crear' => 3,
            'omitidos_modelos' => 1,     // el dudoso
            'posibles_asociaciones' => 1,
        ])
        ->and($asociaciones[0]['dispositivo_id'])->toBe((string) $manual->id)
        ->and($asociaciones[0]['codigos_sugeridos'])->toBe('SM-A235F')
        ->and(Storage::get('catalogo-dispositivos/simulacion/conflictos.csv'))->toContain('JKM-LX1');
});

test('la importación real exige --confirmar y un respaldo verificable', function () {
    prepararCatalogo();

    $this->artisan('catalogo:importar')->assertFailed();
    $this->artisan('catalogo:importar', ['--confirmar' => true])->assertFailed(); // sin --respaldo

    expect(Dispositivo::count())->toBe(0);
});

test('importa solo lo aprobado, con trazabilidad, sin tocar artículos ni manuales, y es idempotente', function () {
    prepararCatalogo();
    respaldoValido();
    $articulo = articuloDePrueba();
    $samsung = Marca::obtenerOCrear('SAMSUNG');
    $manual = Dispositivo::create(['marca_id' => $samsung->id, 'modelo' => 'A23']);
    $huella = IntegridadInventario::huella();

    $this->artisan('catalogo:importar', ['--confirmar' => true, '--respaldo' => 'x.dump'])->assertSuccessful();
    $this->artisan('catalogo:importar', ['--confirmar' => true, '--respaldo' => 'x.dump'])->assertSuccessful();

    $a13 = Dispositivo::where('modelo', 'Galaxy A13')->sole();

    expect(Dispositivo::count())->toBe(3) // manual + A13 + iPhone 11; Y9 2019 (dudoso) excluido
        ->and(DB::table('dispositivos')->where('id', $a13->id)->value('fuente_ref'))->toBe('sha256:'.str_repeat('a', 64))
        ->and($a13->codigos->pluck('codigo')->all())->toBe(['SM-A135F', 'SM-A135M'])
        ->and(DB::table('dispositivo_codigos')->where('codigo', 'SM-A135F')->value('fuente_ref'))->toBe('10')
        ->and(DB::table('dispositivo_codigos')->where('codigo', 'JKM-LX1')->exists())->toBeFalse()
        ->and($manual->fresh()->modelo)->toBe('A23')
        ->and($manual->codigos()->count())->toBe(0) // no se asocian códigos a un manual sin revisión
        ->and(Marca::where('nombre', 'HUAWEI')->exists())->toBeFalse()
        ->and(DB::table('articulo_dispositivo')->count())->toBe(0)
        ->and($articulo->dispositivos()->count())->toBe(0)
        ->and(IntegridadInventario::huella())->toBe($huella)
        ->and(DB::table('catalogo_importaciones')->pluck('estado')->all())->toBe(['completa', 'completa']);
});

test('revertir borra solo lo importado y conserva lo que ya tiene compatibilidades', function () {
    prepararCatalogo();
    respaldoValido();
    $articulo = articuloDePrueba();

    $this->artisan('catalogo:importar', ['--confirmar' => true, '--respaldo' => 'x.dump'])->assertSuccessful();
    $id = DB::table('catalogo_importaciones')->value('id');
    $a13 = Dispositivo::where('modelo', 'Galaxy A13')->sole();
    $articulo->dispositivos()->attach($a13->id); // compatibilidad cargada después por una persona
    $huella = IntegridadInventario::huella();

    $this->artisan('catalogo:revertir', ['importacion' => $id, '--dry-run' => true])->assertSuccessful();
    expect(Dispositivo::count())->toBe(3); // A13, A23, iPhone 11: la simulación no borra nada

    $this->artisan('catalogo:revertir', ['importacion' => $id, '--confirmar' => true, '--respaldo' => 'x.dump'])->assertSuccessful();

    expect(Dispositivo::pluck('modelo')->all())->toBe(['Galaxy A13'])
        ->and($a13->codigos()->count())->toBe(2)
        ->and(Marca::pluck('nombre')->all())->toBe(['SAMSUNG']) // APPLE quedó vacía y se borró
        ->and($articulo->dispositivos()->count())->toBe(1)
        ->and(IntegridadInventario::huella())->toBe($huella)
        ->and(DB::table('catalogo_importaciones')->value('estado'))->toBe('revertida');
});
