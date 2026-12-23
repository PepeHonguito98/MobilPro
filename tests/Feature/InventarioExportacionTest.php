<?php

/**
 * Filtro por proveedor del inventario y exportación de lo filtrado (imprimir / PDF y CSV para Excel),
 * con las columnas visibles de quien exporta y sin importes que no puede ver.
 */

use App\Models\ArticuloInventario;
use App\Models\Marca;
use App\Models\Proveedor;
use App\Models\User;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->tecnico = e17Usuario('tecnico');
    $this->crown = Proveedor::updateOrCreate(['nombre' => 'CROWN'], ['activo' => true]);
    $this->china = Proveedor::updateOrCreate(['nombre' => 'CHINA'], ['activo' => true]);
    $this->preferido = exArticulo('A10', 5);
    $this->preferido->proveedores()->attach($this->crown->id, ['preferido' => true]);
    $this->secundario = exArticulo('A20', 3);
    $this->secundario->proveedores()->attach($this->china->id, ['preferido' => true]);
    $this->secundario->proveedores()->attach($this->crown->id, ['preferido' => false]);
    $this->ajeno = exArticulo('A30', 7);
    $this->ajeno->proveedores()->attach($this->china->id, ['preferido' => true]);
    $this->sinProveedor = exArticulo('A40', 1);
});

function exComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function exArticulo(string $modelo, int $stock): ArticuloInventario
{
    $marca = Marca::obtenerOCrear('SAMSUNG');

    return ArticuloInventario::create(['categoria' => 'modulo', 'marca_id' => $marca->id, 'modelo' => $modelo, 'precio_venta' => 10000,
        'stock' => $stock, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
}

/** @return list<list<string>> filas del CSV (sin el BOM), la primera es el encabezado */
function exCsv(string $contenido): array
{
    $lineas = explode("\n", substr($contenido, 3));

    return array_map(fn ($l) => str_getcsv($l, ';'), $lineas);
}

test('el filtro por proveedor trae los artículos que lo tienen, sea o no el preferido', function () {
    exComo($this->admin)->get(route('panel.inventario', ['proveedor' => $this->crown->id]))->assertInertia(fn ($p) => $p
        ->where('filtros.proveedor', (string) $this->crown->id)
        ->where('articulos.total', 2)
        ->where('articulos.data', fn ($d) => collect($d)->pluck('id')->sort()->values()->all() === [$this->preferido->id, $this->secundario->id])
        ->where('proveedores', fn ($l) => collect($l)->pluck('nombre')->all() === ['CHINA', 'CROWN']));

    // Un proveedor inexistente se ignora: salen todos.
    exComo($this->admin)->get(route('panel.inventario', ['proveedor' => 999999]))->assertInertia(fn ($p) => $p
        ->where('filtros.proveedor', '')->where('articulos.total', 4));
});

test('el CSV trae todo lo filtrado, de todas las páginas, con las columnas visibles', function () {
    $r = exComo($this->admin)->get(route('panel.inventario.exportar', ['formato' => 'csv', 'proveedor' => $this->china->id, 'por_pagina' => 1]));

    $r->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    expect($r->headers->get('Content-Disposition'))->toContain('inventario-repuestos-china-');
    $filas = exCsv($r->getContent());
    expect($filas[0])->toContain('Artículo', 'Precio', 'Costo', 'Ganancia', 'Stock')
        ->and(count($filas) - 1)->toBe(2)
        ->and(collect($filas)->slice(1)->map(fn ($f) => $f[array_search('Stock', $filas[0])])->sort()->values()->all())->toBe(['3', '7']);

    // Con búsqueda, solo lo que coincide.
    $filas = exCsv(exComo($this->admin)->get(route('panel.inventario.exportar', ['formato' => 'csv', 'buscar' => 'A30']))->getContent());
    expect(count($filas) - 1)->toBe(1);
});

test('el técnico exporta sin costo ni ganancia, y quien no ve el inventario no exporta', function () {
    $filas = exCsv(exComo($this->tecnico)->get(route('panel.inventario.exportar', ['formato' => 'csv']))->assertOk()->getContent());
    expect($filas[0])->toContain('Precio')->not->toContain('Costo')->not->toContain('Ganancia');

    exComo($this->tecnico)->get(route('panel.inventario.exportar'))->assertInertia(fn ($p) => $p
        ->component('Inventario/Imprimir')
        ->where('columnas', fn ($c) => ! collect($c)->pluck('clave')->intersect(['costo', 'ganancia'])->count())
        ->missing('totales.costo')->missing('totales.ganancia'));

    exComo(e17Usuario('asistente'))->get(route('panel.inventario.exportar'))->assertForbidden();
});

test('la hoja para imprimir trae filas, totales y los filtros aplicados', function () {
    exComo($this->admin)->get(route('panel.inventario.exportar', ['proveedor' => $this->crown->id, 'estado' => 'disponible']))->assertInertia(fn ($p) => $p
        ->component('Inventario/Imprimir')
        ->has('filas', 2)
        ->where('totales.articulos', 2)
        ->where('totales.unidades', 8)
        ->has('totales.costo')
        ->where('aplicados', fn ($a) => collect($a)->contains('Proveedor: CROWN') && collect($a)->contains('Estado: Disponible')));
});
