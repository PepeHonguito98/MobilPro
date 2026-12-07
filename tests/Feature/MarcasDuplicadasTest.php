<?php

/**
 * Plan de estabilización, etapa 1: la marca no se muestra dos veces cuando el modelo del
 * catálogo ya la incluye («HONOR HONOR 70», «MOTOROLA Motorola Defy 2»). Solo cambia lo que
 * se muestra: el modelo guardado y la clave del catálogo quedan como estaban.
 */

use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Support\Clientes\CuentaCorriente;

test('nombreVisible no repite la marca y la conserva cuando el modelo no la tiene', function (string $marca, string $modelo, string $esperado) {
    expect(Dispositivo::nombreVisible($marca, $modelo))->toBe($esperado);
})->with([
    'marca repetida' => ['HONOR', 'HONOR 70', 'HONOR 70'],
    'otra capitalización' => ['MOTOROLA', 'Motorola Defy 2', 'Motorola Defy 2'],
    'espacios dobles del catálogo' => ['ZTE', 'ZTE  S30 Pro 5G', 'ZTE S30 Pro 5G'],
    'modelo sin marca' => ['SAMSUNG', 'Galaxy A13', 'SAMSUNG Galaxy A13'],
    'prefijo que no es palabra completa' => ['LG', 'LGX Power', 'LG LGX Power'],
    'Apple no se toca' => ['APPLE', 'iPhone 15', 'APPLE iPhone 15'],
    'sin marca' => ['', 'Equipo X', 'Equipo X'],
    'solo la marca' => ['TCL', 'TCL', 'TCL'],
]);

test('la orden muestra el equipo sin repetir la marca y el catálogo no se modifica', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $marca = Marca::obtenerOCrear('HONOR');
    $d = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'HONOR 70', 'clave' => Dispositivo::claveDe('HONOR', 'HONOR 70')]);
    $cliente = Cliente::create(['nombre' => 'Ana', 'apellido' => 'Paz']);

    $this->actingAs($admin)->post(route('panel.ordenes.store'), e17Recepcion([
        'cliente_id' => $cliente->id, 'dispositivo_id' => $d->id, 'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado',
        'categoria_cliente' => 'minorista', 'fecha_ingreso' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'), 'falla_declarada' => 'No carga',
    ]))->assertSessionHasNoErrors();

    $orden = OrdenReparacion::query()->latest('id')->first();
    expect($orden->nombreEquipo())->toBe('HONOR 70')
        ->and($d->fresh()->modelo)->toBe('HONOR 70')
        ->and($d->fresh()->clave)->toBe(Dispositivo::claveDe('HONOR', 'HONOR 70'))
        ->and($d->fresh()->nombreCompleto())->toBe('HONOR 70');
});
