<?php

/**
 * Códigos de caja desde la página de etiquetas: «Generar faltantes» y «Regenerar todo», con simulación previa.
 * Solo el Programador (inventario.editar).
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Support\Inventario\Cajas\AsignadorCodigos;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->programador = e17Usuario('admin_programador');
    $this->samsung = Marca::obtenerOCrear('SAMSUNG');
    $this->a01 = Dispositivo::create(['marca_id' => $this->samsung->id, 'modelo' => 'A01']);
    $this->a02 = Dispositivo::create(['marca_id' => $this->samsung->id, 'modelo' => 'A02']);
    $this->a10 = Dispositivo::create(['marca_id' => $this->samsung->id, 'modelo' => 'A10']);
});

function gcModulo(Dispositivo $principal, array $datos = []): ArticuloInventario
{
    $articulo = ArticuloInventario::create($datos + [
        'marca_id' => $principal->marca_id, 'precio_venta' => 1000, 'stock' => 5, 'stock_minimo' => 0, 'en_camino' => 0,
        'activo' => true, 'con_marco' => false, 'calidad' => null,
    ]);
    $articulo->guardarCompatibilidades($principal->id, []);

    return $articulo;
}

test('simular no guarda nada y devuelve lo que asignaría', function () {
    gcModulo($this->a01);
    gcModulo($this->a02);

    $this->actingAs($this->programador)->postJson(route('panel.inventario.etiquetas.codigos.simular'), ['modo' => 'faltantes'])
        ->assertOk()->assertJsonPath('asignados', 2)->assertJsonPath('por_marca.0.desde', 'SAM-001')->assertJsonPath('por_marca.0.hasta', 'SAM-002');

    expect(ArticuloInventario::whereNotNull('codigo_caja')->count())->toBe(0)
        ->and(Marca::whereNotNull('prefijo_caja')->count())->toBe(0)
        ->and(DB::table('numeradores')->where('clave', 'like', 'CAJA-%')->count())->toBe(0);
});

test('generar faltantes numera los que no tienen y no toca los ya asignados ni los escritos a mano; repetirlo no cambia nada', function () {
    $a01 = gcModulo($this->a01);
    AsignadorCodigos::numerarTodo();
    $aMano = gcModulo($this->a10, ['codigo_caja' => 'SAM-050']);
    $nuevo = gcModulo($this->a02);

    $this->actingAs($this->programador)->post(route('panel.inventario.etiquetas.codigos.generar'), ['modo' => 'faltantes'])
        ->assertSessionHasNoErrors()->assertSessionHas('success');

    expect($a01->fresh()->codigo_caja)->toBe('SAM-001')
        ->and($aMano->fresh()->codigo_caja)->toBe('SAM-050')
        ->and($nuevo->fresh()->codigo_caja)->toBe('SAM-051');

    $this->actingAs($this->programador)->post(route('panel.inventario.etiquetas.codigos.generar'), ['modo' => 'faltantes'])->assertSessionHasNoErrors();
    expect(ArticuloInventario::orderBy('id')->pluck('codigo_caja')->all())->toBe(['SAM-001', 'SAM-050', 'SAM-051']);
});

test('regenerar todo pide REGENERAR; después borra y numera desde 001, también el escrito a mano, y conserva el prefijo', function () {
    $a10 = gcModulo($this->a10);
    AsignadorCodigos::numerarTodo();
    AsignadorCodigos::fijarPrefijo($this->samsung->fresh(), 'SAM');
    $aMano = gcModulo($this->a02, ['codigo_caja' => 'SAM-050']);
    $a01 = gcModulo($this->a01);
    AsignadorCodigos::asignar($a01);
    expect($a01->fresh()->codigo_caja)->toBe('SAM-051');

    $this->actingAs($this->programador)->post(route('panel.inventario.etiquetas.codigos.generar'), ['modo' => 'todo'])->assertSessionHasErrors('confirmar');
    expect($a10->fresh()->codigo_caja)->toBe('SAM-001');

    $this->actingAs($this->programador)->postJson(route('panel.inventario.etiquetas.codigos.simular'), ['modo' => 'todo'])
        ->assertOk()->assertJsonPath('borrados', 3)->assertJsonPath('asignados', 3);
    expect($a01->fresh()->codigo_caja)->toBe('SAM-051');

    $this->actingAs($this->programador)->post(route('panel.inventario.etiquetas.codigos.generar'), ['modo' => 'todo', 'confirmar' => 'regenerar'])
        ->assertSessionHasNoErrors();

    expect($a01->fresh()->codigo_caja)->toBe('SAM-001')
        ->and($aMano->fresh()->codigo_caja)->toBe('SAM-002')
        ->and($a10->fresh()->codigo_caja)->toBe('SAM-003')
        ->and($this->samsung->fresh()->prefijo_caja)->toBe('SAM');
});

test('solo quien edita el inventario genera o regenera los códigos', function () {
    gcModulo($this->a01);
    foreach (['socio', 'vendedor', 'tecnico'] as $rol) {
        $u = e17Usuario($rol);
        $this->actingAs($u)->postJson(route('panel.inventario.etiquetas.codigos.simular'), ['modo' => 'faltantes'])->assertForbidden();
        $this->actingAs($u)->post(route('panel.inventario.etiquetas.codigos.generar'), ['modo' => 'todo', 'confirmar' => 'REGENERAR'])->assertForbidden();
    }
    expect(ArticuloInventario::whereNotNull('codigo_caja')->count())->toBe(0);
});
