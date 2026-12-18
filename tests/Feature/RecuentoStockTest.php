<?php

/**
 * Módulos (/panel/inventario): columnas Costo y Ganancia (solo Socio y Programador) y recuento de stock
 * (rojo = sin contar, verde = contado; al vender un producto en rojo hay que cargar cuántos hay).
 *
 * Diciembre de 2026: el recuento nuevo es general (todo el inventario) y cuentan también los vendedores. Los recuentos
 * viejos por categoría (abiertos antes del cambio) siguen funcionando: se crean con rcViejo().
 */

use App\Models\ArticuloInventario;
use App\Models\AvatarIntervencion;
use App\Models\InventarioMovimiento;
use App\Models\RecuentoStock;
use App\Models\RecuentoStockItem;
use App\Models\User;
use App\Models\Venta;
use App\Support\Finanzas\Costos;
use App\Support\Inventario\Recuentos;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 15000, 'stock' => 5, 'activo' => true, 'categoria' => 'modulo']);
    $this->otro = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A20', 'precio_venta' => 20000, 'stock' => 3, 'activo' => true, 'categoria' => 'modulo']);
    $this->bateria = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 8000, 'stock' => 4, 'activo' => true, 'categoria' => 'bateria']);
});

function rcComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Recuento por categoría abierto antes del cambio (ya no se pueden abrir nuevos). */
function rcViejo(string $categoria, User $u): RecuentoStock
{
    return RecuentoStock::create(['categoria' => $categoria, 'estado' => 'abierto', 'iniciado_por' => $u->id]);
}

function rcVender(User $u, ArticuloInventario $a, int $cantidad, ?int $existentes = null): mixed
{
    $linea = ['tipo' => 'articulo', 'id' => $a->id, 'cantidad' => $cantidad, 'precio' => null] + ($existentes === null ? [] : ['existentes' => $existentes]);
    $total = number_format((float) $a->precio_venta * $cantidad, 2, '.', '');

    return rcComo($u)->post(route('panel.ventas.store'), ['lineas' => [$linea], 'pagos' => [['medio' => 'efectivo', 'importe' => $total]], 'descuento' => '0']);
}

test('costo y ganancia: los ven Socio y Programador; al vendedor no se le envían y las ve bloqueadas', function () {
    Costos::registrar('articulo', $this->modulo->id, '10000', $this->admin);

    foreach ([$this->admin, e17Usuario('socio')] as $u) {
        // Aunque su preferencia guardada no las tenga, costo y ganancia se muestran siempre (fijas).
        $u->forceFill(['preferencias' => ['columnas' => ['inventario' => ['articulo', 'stock']]]])->save();
        rcComo($u)->get(route('panel.inventario'))->assertOk()->assertInertia(fn ($p) => $p
            ->where('columnas.visibles', ['articulo', 'costo', 'ganancia', 'stock'])
            ->where('columnas.disponibles', fn ($c) => collect($c)->whereIn('clave', ['costo', 'ganancia'])->every(fn ($x) => ($x['fija'] ?? false) === true))
            ->where('articulos.data.0.costo', '10000.00')
            ->where('articulos.data.0.ganancia', '5000.00')
            ->where('articulos.data.0.ganancia_pct', '50.0')
            ->where('articulos.data.1.costo', null)
            ->where('articulos.data.1.ganancia', null)
            ->where('columnas.disponibles', fn ($c) => collect($c)->every(fn ($x) => ! isset($x['bloqueada']))));
    }

    $vendedor = e17Usuario('vendedor');
    $vendedor->forceFill(['preferencias' => ['columnas' => ['inventario' => ['articulo', 'costo', 'ganancia', 'stock']]]])->save();
    rcComo($vendedor)->get(route('panel.inventario'))->assertOk()->assertInertia(fn ($p) => $p
        ->missing('articulos.data.0.costo')
        ->missing('articulos.data.0.ganancia')
        ->where('columnas.visibles', ['articulo', 'stock'])
        ->where('columnas.disponibles', fn ($c) => collect($c)->whereIn('clave', ['costo', 'ganancia'])->every(fn ($x) => ($x['bloqueada'] ?? false) === true)));
});

test('recuento general: uno solo, todas las categorías en rojo; cuenta igual sin movimiento, distinto con ajuste y no recuenta', function () {
    rcComo($this->admin)->post(route('panel.inventario.recuentos.abrir'))->assertSessionHasNoErrors();
    rcComo($this->admin)->post(route('panel.inventario.recuentos.abrir'))->assertSessionHasErrors('categoria');
    $r = RecuentoStock::query()->sole();
    expect($r->categoria)->toBe(Recuentos::GENERAL);

    rcComo($this->admin)->get(route('panel.inventario'))->assertInertia(fn ($p) => $p
        ->where('articulos.data.0.recuento', 'pendiente')
        ->where('recuentos.abiertos.0.total', 3)
        ->where('recuentos.abiertos.0.nombre', 'todo el inventario'));

    rcComo($this->admin)->postJson(route('panel.inventario.recuentos.contar', $r), ['articulo_id' => $this->modulo->id, 'cantidad' => 5])
        ->assertOk()->assertJson(['diferencia' => 0, 'stock' => 5, 'info' => ['usuario' => 'Programador', 'diferencia' => 0]]);
    rcComo($this->admin)->postJson(route('panel.inventario.recuentos.contar', $r), ['articulo_id' => $this->otro->id, 'cantidad' => 1])
        ->assertOk()->assertJson(['diferencia' => -2, 'stock' => 1, 'resumen' => ['contados' => 2, 'pendientes' => 1, 'con_diferencia' => 1]]);
    rcComo($this->admin)->postJson(route('panel.inventario.recuentos.contar', $r), ['articulo_id' => $this->otro->id, 'cantidad' => 9])->assertUnprocessable();

    expect($this->otro->fresh()->stock)->toBe(1)
        ->and(InventarioMovimiento::query()->where('tipo', 'recuento')->sole())
        ->cantidad->toBe(-2)->stock_anterior->toBe(3)->stock_posterior->toBe(1);

    // La batería también entra (otra categoría, mismo recuento) y se filtra por «sin contar» / «contados».
    rcComo($this->admin)->get(route('panel.inventario', ['clasificacion' => 'repuestos', 'recuento' => 'pendiente']))
        ->assertInertia(fn ($p) => $p->has('articulos.data', 1)->where('articulos.data.0.id', $this->bateria->id)->where('articulos.data.0.recuento_info', null));
    rcComo($this->admin)->get(route('panel.inventario', ['recuento' => 'contado', 'orden' => 'modelo']))
        ->assertInertia(fn ($p) => $p->has('articulos.data', 2)
            ->where('articulos.data.0.recuento', 'contado')
            ->where('articulos.data.0.recuento_info.usuario', 'Programador')
            ->where('articulos.data.0.recuento_info.fecha', now()->format('d/m H:i')));
    rcComo($this->admin)->postJson(route('panel.inventario.recuentos.contar', $r), ['articulo_id' => $this->bateria->id, 'cantidad' => 4])
        ->assertOk()->assertJson(['resumen' => ['contados' => 3, 'pendientes' => 0]]);

    rcComo($this->admin)->post(route('panel.inventario.recuentos.cerrar', $r))->assertSessionHasNoErrors();
    expect($r->fresh()->estado)->toBe('cerrado');
    rcComo($this->admin)->get(route('panel.inventario'))->assertInertia(fn ($p) => $p->where('articulos.data.0.recuento', null)->where('recuentos.abiertos', []));
});

test('con un recuento viejo por categoría abierto no se empieza el general; ese sigue contando solo su categoría', function () {
    $viejo = rcViejo('modulo', $this->admin);

    rcComo($this->admin)->post(route('panel.inventario.recuentos.abrir'))->assertSessionHasErrors('categoria');
    rcComo($this->admin)->postJson(route('panel.inventario.recuentos.contar', $viejo), ['articulo_id' => $this->bateria->id, 'cantidad' => 4])->assertUnprocessable();
    rcComo($this->admin)->postJson(route('panel.inventario.recuentos.contar', $viejo), ['articulo_id' => $this->modulo->id, 'cantidad' => 5])->assertOk();
    expect(Recuentos::pendiente($this->bateria))->toBeNull();
});

test('venta durante el recuento: el producto en rojo exige la cantidad existente; el verde o de otra categoría no', function () {
    $vendedor = e17Usuario('vendedor');
    rcViejo('modulo', $this->admin);

    rcComo($vendedor)->getJson(route('panel.buscar.productos', ['q' => 'A10']))->assertOk()
        ->assertJsonFragment(['id' => $this->modulo->id, 'recuento_pendiente' => true]);

    rcVender($vendedor, $this->modulo, 2)->assertSessionHasErrors('lineas.0.existentes');
    rcVender($vendedor, $this->modulo, 2, 1)->assertSessionHasErrors('lineas.0.existentes');
    expect(Venta::query()->count())->toBe(0)->and($this->modulo->fresh()->stock)->toBe(5);

    // Hay 7 (el sistema decía 5): se ajusta +2 y la venta descuenta 2.
    rcVender($vendedor, $this->modulo, 2, 7)->assertSessionHasNoErrors();
    $item = RecuentoStockItem::query()->sole();
    expect($this->modulo->fresh()->stock)->toBe(5)
        ->and($item)->origen->toBe('venta')->diferencia->toBe(2)->venta_id->toBe(Venta::query()->sole()->id)
        ->and(InventarioMovimiento::query()->where('inventariable_id', $this->modulo->id)->where('tipo', '<>', 'ajuste_manual')->orderBy('id')->pluck('tipo')->all())->toBe(['recuento', 'venta']);

    // Ya contado (verde) y batería (sin recuento): venta normal.
    rcVender($vendedor, $this->modulo, 1)->assertSessionHasNoErrors();
    rcVender($vendedor, $this->bateria, 1)->assertSessionHasNoErrors();
    expect(Venta::query()->count())->toBe(3);
});

test('venta durante el recuento general: cualquier artículo en rojo pide la cantidad', function () {
    Recuentos::abrir(Recuentos::GENERAL, $this->admin);

    rcVender(e17Usuario('vendedor'), $this->bateria, 1)->assertSessionHasErrors('lineas.0.existentes');
    rcVender(e17Usuario('vendedor'), $this->bateria, 1, 4)->assertSessionHasNoErrors();
    expect(RecuentoStockItem::query()->sole()->articulo_inventario_id)->toBe($this->bateria->id);
});

test('permisos: el socio abre, cuenta y cierra; el vendedor cuenta (sin precio ni costo) pero no abre ni cierra; técnico y asistente nada', function () {
    rcComo(e17Usuario('socio'))->post(route('panel.inventario.recuentos.abrir'))->assertSessionHasNoErrors();
    $r = RecuentoStock::query()->sole();

    $vendedor = e17Usuario('vendedor', ['name' => 'Vendedora']);
    rcComo($vendedor)->post(route('panel.inventario.recuentos.abrir'))->assertForbidden();
    rcComo($vendedor)->get(route('panel.inventario'))->assertInertia(fn ($p) => $p->where('puede_contar', true)->where('puede_valores', false));
    rcComo($vendedor)->getJson(route('panel.inventario.recuentos.show', $r))->assertOk()->assertJsonMissingPath('pendientes.0.valores');
    rcComo($vendedor)->postJson(route('panel.inventario.recuentos.contar', $r), ['articulo_id' => $this->bateria->id, 'cantidad' => 4, 'precio' => '9000'])->assertForbidden();
    rcComo($vendedor)->postJson(route('panel.inventario.recuentos.contar', $r), ['articulo_id' => $this->bateria->id, 'cantidad' => 4])
        ->assertOk()->assertJsonPath('info.usuario', 'Vendedora');
    rcComo($vendedor)->post(route('panel.inventario.recuentos.cerrar', $r))->assertForbidden();
    expect($this->bateria->fresh()->precio_venta)->toBe('8000.00');

    foreach (['tecnico', 'asistente'] as $rol) {
        $u = e17Usuario($rol);
        rcComo($u)->post(route('panel.inventario.recuentos.abrir'))->assertForbidden();
        rcComo($u)->getJson(route('panel.inventario.recuentos.show', $r))->assertForbidden();
        rcComo($u)->postJson(route('panel.inventario.recuentos.contar', $r), ['articulo_id' => $this->modulo->id, 'cantidad' => 5])->assertForbidden();
        rcComo($u)->post(route('panel.inventario.recuentos.cerrar', $r))->assertForbidden();
    }
    expect(RecuentoStockItem::query()->count())->toBe(1);

    rcComo(e17Usuario('socio'))->post(route('panel.inventario.recuentos.cerrar', $r))->assertSessionHasNoErrors();
    expect($r->fresh()->estado)->toBe('cerrado');
});

test('MODO AVATAR: deshace un conteo (revierte el ajuste) y elimina un recuento entero', function () {
    $r = Recuentos::abrir(Recuentos::GENERAL, $this->admin);
    $conteo = Recuentos::contar($r, $this->modulo, 8, $this->admin);
    Recuentos::contar($r, $this->otro, 1, $this->admin);

    rcComo($this->admin)->delete(route('panel.avatar.recuentos.conteos.deshacer', $conteo), ['motivo' => 'Contado mal'])->assertForbidden();
    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();

    rcComo($this->admin)->delete(route('panel.avatar.recuentos.conteos.deshacer', $conteo), ['motivo' => 'Contado mal'])->assertSessionHasNoErrors();
    expect($this->modulo->fresh()->stock)->toBe(5)->and(Recuentos::pendiente($this->modulo->fresh()))->not->toBeNull();

    rcComo($this->admin)->delete(route('panel.avatar.recuentos.eliminar', $r), ['motivo' => 'Recuento de prueba', 'confirmacion' => 'no'])->assertSessionHasErrors('confirmacion');
    rcComo($this->admin)->delete(route('panel.avatar.recuentos.eliminar', $r), ['motivo' => 'Recuento de prueba', 'confirmacion' => 'eliminar'])->assertSessionHasNoErrors();

    expect(RecuentoStock::query()->count())->toBe(0)
        ->and($this->otro->fresh()->stock)->toBe(3)
        ->and(AvatarIntervencion::query()->orderBy('id')->pluck('operacion')->all())->toBe(['conteo_deshacer', 'recuento_eliminar'])
        ->and(AvatarIntervencion::query()->pluck('referencia')->every(fn ($x) => mb_strlen($x) <= 30))->toBeTrue();
});
