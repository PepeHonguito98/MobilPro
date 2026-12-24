<?php

/**
 * Exportación de los faltantes (el pedido a los proveedores) para imprimir, PDF o Excel, con el filtro por proveedor.
 */

use App\Models\Faltante;
use App\Models\Proveedor;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->socio = e17Usuario('socio');
    $this->asistente = e17Usuario('asistente');
    $this->a = Proveedor::create(['nombre' => 'ZETA REPUESTOS', 'activo' => true]);
    $this->b = Proveedor::create(['nombre' => 'ALFA', 'activo' => true]);
    $anotar = fn (string $d, int $c, ?int $p, string $estado = 'pendiente') => Faltante::query()->create(['descripcion' => $d, 'cantidad' => $c,
        'proveedor_id' => $p, 'estado' => $estado, 'user_id' => $this->socio->id]);
    $anotar('Módulo A13', 2, $this->a->id);
    $anotar('Batería A10', 3, $this->b->id, 'pedido');
    $anotar('Pegamento B7000', 1, null);
    $anotar('Flex viejo', 5, $this->a->id, 'recibido');
});

function feComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

test('la hoja para imprimir trae lo abierto ordenado por proveedor, y el filtro por proveedor', function () {
    feComo($this->socio)->get(route('panel.faltantes.exportar', ['formato' => 'imprimir']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Inventario/ImprimirFaltantes')
            ->where('filas.0.proveedor', 'ALFA')->where('filas.1.articulo', 'Módulo A13')->where('filas.2.proveedor', 'Sin proveedor')
            ->has('filas', 3)->where('totales.unidades', 6)->where('aplicados.0', 'Todos los proveedores'));

    feComo($this->socio)->get(route('panel.faltantes.exportar', ['formato' => 'imprimir', 'proveedor' => $this->a->id]))
        ->assertInertia(fn (Assert $p) => $p->has('filas', 1)->where('filas.0.articulo', 'Módulo A13')->where('aplicados.0', 'Proveedor: ZETA REPUESTOS'));
    feComo($this->socio)->get(route('panel.faltantes.exportar', ['formato' => 'imprimir', 'proveedor' => 'sin']))
        ->assertInertia(fn (Assert $p) => $p->has('filas', 1)->where('filas.0.articulo', 'Pegamento B7000'));
});

test('el Excel es un CSV con todo lo abierto; sin ver el inventario no se exporta', function () {
    $r = feComo($this->socio)->get(route('panel.faltantes.exportar', ['formato' => 'csv']))->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    expect($r->getContent())->toContain('"Proveedor";"Cantidad";"Artículo"')->toContain('"ALFA";"3";"Batería A10";"Pedido"')
        ->not->toContain('Flex viejo');

    feComo($this->asistente)->get(route('panel.faltantes.exportar', ['formato' => 'csv']))->assertForbidden();
});
