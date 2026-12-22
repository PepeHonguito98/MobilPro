<?php

/**
 * I3: mensaje con los equipos disponibles y su precio de venta, para mandar por WhatsApp.
 */

use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;

beforeEach(function () {
    $this->sinRolImplicito();
    $crear = function (string $marca, string $modelo, array $datos): void {
        $m = Marca::obtenerOCrear($marca);
        $d = Dispositivo::query()->firstOrCreate(['marca_id' => $m->id, 'modelo' => $modelo], ['clave' => Dispositivo::claveDe($marca, $modelo)]);
        EquipoVenta::create(['dispositivo_id' => $d->id] + $datos);
    };
    $crear('SAMSUNG', 'Galaxy A15', ['condicion' => 'usado', 'almacenamiento_gb' => 128, 'ram_gb' => 4, 'bateria_porcentaje' => 87, 'precio_venta' => 250000, 'stock' => 1]);
    $crear('SAMSUNG', 'Galaxy A05', ['condicion' => 'nuevo', 'almacenamiento_gb' => 64, 'precio_venta' => 150000, 'stock' => 0]);
    $crear('MOTOROLA', 'Moto G24', ['condicion' => 'nuevo', 'stock' => 2]);
});

test('lista solo los equipos con stock, por marca, con su precio', function () {
    $texto = $this->actingAs(e17Usuario('vendedor'))->getJson(route('panel.equipos.mensaje'))->assertOk()->json('texto');

    expect($texto)
        ->toContain("*MOTOROLA*\n• Moto G24 · Nuevo — consultar precio")
        ->toContain("*SAMSUNG*\n• Galaxy A15 · 128 GB · 4 GB RAM · Usado (batería 87 %) — ")
        ->toContain('250.000')
        ->not->toContain('Galaxy A05');
});

test('el técnico también lo arma (ve precios de venta, I1); el asistente, que no ve equipos, no', function () {
    $this->actingAs(e17Usuario('tecnico'))->getJson(route('panel.equipos.mensaje'))->assertOk();
    auth()->forgetGuards();
    $this->actingAs(e17Usuario('asistente'))->getJson(route('panel.equipos.mensaje'))->assertForbidden();
});
