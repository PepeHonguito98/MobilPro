<?php

/**
 * Moneda y gastos de proveedores: el costo en pesos de un módulo sale del precio de su proveedor preferido × valor de
 * la divisa × gastos encadenados (envío, después la comisión). Totales por stock en la tabla de módulos (solo Socio y
 * Programador) y la importación de una cotización (simula por defecto; --aplicar guarda).
 */

use App\Models\ArticuloInventario;
use App\Models\AvatarIntervencion;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Finanzas\Costos;
use App\Support\Proveedores\CostosProveedor;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 30000, 'stock' => 2, 'activo' => true, 'categoria' => 'modulo']);
    $this->b = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A20', 'precio_venta' => 20000, 'stock' => 3, 'activo' => true, 'categoria' => 'modulo']);
    $this->c = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A30', 'precio_venta' => 10000, 'stock' => 1, 'activo' => true, 'categoria' => 'modulo']);
});

function pvComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Proveedor en USDT con envío 14,6668 % y Binance 3 % (los de la cotización de China). */
function pvChina(User $admin): Proveedor
{
    pvComo($admin)->post(route('panel.divisas.store'), ['codigo' => 'USDT', 'nombre' => 'Tether', 'valor' => '1000'])->assertSessionHasNoErrors();
    $p = Proveedor::create(['nombre' => 'CHINA', 'activo' => true]);
    pvComo($admin)->put(route('panel.proveedores.costos', $p), ['moneda' => 'USDT', 'gastos' => [
        ['nombre' => 'Envío DHL', 'porcentaje' => '14,6668'],
        ['nombre' => 'Comisión Binance', 'porcentaje' => '3'],
    ]])->assertSessionHasNoErrors();

    return $p->fresh();
}

test('los gastos se encadenan: la cotización de China da el total final del documento (±1 centavo)', function () {
    $factor = CostosProveedor::factor([['porcentaje' => '14.6668'], ['porcentaje' => '3']]);

    // El documento redondea el envío y la comisión por separado: US$14.288,00.
    expect(CostosProveedor::aPesos('12097.52', '1', $factor))->toBe('14287.99')
        ->and(CostosProveedor::aPesos('10', '1', '1'))->toBe('10.00')
        ->and(CostosProveedor::cotizacion(null))->toBe('1')
        ->and(CostosProveedor::cotizacion('USDT'))->toBeNull();
});

test('el costo sale del proveedor en vivo; sin precio de proveedor usa el historial; totales por stock', function () {
    $china = pvChina($this->admin);
    $china->articulos()->attach($this->a->id, ['coste_usdt' => '20', 'preferido' => true]);
    Costos::registrar('articulo', $this->a->id, '99999', $this->admin);
    Costos::registrar('articulo', $this->b->id, '15000', $this->admin);

    // 20 USDT × 1000 × 1,146668 × 1,03 = 23621,36
    pvComo($this->admin)->get(route('panel.inventario'))->assertOk()->assertInertia(fn ($p) => $p
        ->where('articulos.data.0.costo', '23621.36')
        ->where('articulos.data.1.costo', '15000.00')
        ->where('articulos.data.2.costo', null)
        ->where('totales.costo', '92242.72')
        ->where('totales.venta', '120000.00')
        ->where('totales.ganancia', '27757.28')
        ->where('totales.venta_total', '130000.00')
        ->where('totales.sin_costo', 1)
        ->where('totales.unidades', 6));

    // Nuevo valor de la divisa: el costo cambia solo.
    pvComo($this->admin)->post(route('panel.divisas.cotizar', DB::table('divisas')->value('id')), ['valor' => '1100'])->assertSessionHasNoErrors();
    pvComo($this->admin)->get(route('panel.inventario'))->assertInertia(fn ($p) => $p->where('articulos.data.0.costo', '25983.50'));

    // Los totales solo los reciben Socio y Programador.
    pvComo(e17Usuario('socio'))->get(route('panel.inventario'))->assertInertia(fn ($p) => $p->where('totales.costo', fn ($v) => $v !== null));
    pvComo(e17Usuario('vendedor'))->get(route('panel.inventario'))->assertInertia(fn ($p) => $p->where('totales', null));
});

test('moneda y gastos: valida, reemplaza en orden y solo lo edita quien puede editar proveedores', function () {
    $china = pvChina($this->admin);
    expect($china->moneda)->toBe('USDT')
        ->and($china->gastos->pluck('nombre')->all())->toBe(['Envío DHL', 'Comisión Binance'])
        ->and($china->gastos->pluck('porcentaje')->map(fn ($p) => bcadd((string) $p, '0', 4))->all())->toBe(['14.6668', '3.0000']);

    pvComo($this->admin)->get(route('panel.proveedores.index'))->assertInertia(fn ($p) => $p
        ->where('proveedores.data.0.moneda', 'USDT')
        ->where('proveedores.data.0.recargo', '18.11')
        ->where('monedas', ['ARS' => 'Peso argentino (principal)', 'USDT' => 'USDT · Tether']));

    pvComo($this->admin)->put(route('panel.proveedores.costos', $china), ['moneda' => 'EUR'])->assertSessionHasErrors('moneda');
    pvComo($this->admin)->put(route('panel.proveedores.costos', $china), ['moneda' => 'ARS', 'gastos' => [['nombre' => '', 'porcentaje' => '1,12345']]])
        ->assertSessionHasErrors(['gastos.0.nombre', 'gastos.0.porcentaje']);
    pvComo(e17Usuario('vendedor'))->put(route('panel.proveedores.costos', $china), ['moneda' => 'ARS'])->assertForbidden();
    expect($china->fresh()->moneda)->toBe('USDT')->and($china->gastos()->count())->toBe(2);

    pvComo($this->admin)->put(route('panel.proveedores.costos', $china), ['moneda' => 'ARS'])->assertSessionHasNoErrors();
    expect($china->fresh()->moneda)->toBeNull()->and($china->gastos()->count())->toBe(0);
});

test('importar cotización: simula sin guardar; con --aplicar vincula los módulos y el resto va a DESCONOCIDO', function () {
    $itecnico = Proveedor::query()->firstOrCreate(['nombre' => 'ITECNICO'], ['activo' => true]);
    $itecnico->articulos()->attach($this->a->id, ['coste_usdt' => '5', 'preferido' => true]);
    $archivo = tempnam(sys_get_temp_dir(), 'cot');
    file_put_contents($archivo, json_encode([
        'proveedor' => 'China', 'moneda' => 'USDT', 'fecha' => '2026-12-01',
        'totales' => ['productos' => '50.00', 'final' => '59.05'],
        'gastos' => [['nombre' => 'Envío DHL', 'porcentaje' => '14.6668'], ['nombre' => 'Comisión Binance', 'porcentaje' => '3']],
        'lineas' => [
            ['linea' => 1, 'marca' => 'Samsung', 'modelos' => 'A10', 'color' => 'Negro', 'precio' => '20.00', 'cantidad' => 2, 'especificacion' => 'OLED', 'articulo_id' => $this->a->id],
            ['linea' => 2, 'marca' => 'Samsung', 'modelos' => 'A99', 'color' => 'Negro', 'precio' => '10.00', 'cantidad' => 1, 'especificacion' => 'Original', 'articulo_id' => null, 'sin_articulo' => 'no existe'],
            ['linea' => 3, 'marca' => 'ZTE', 'modelos' => 'A74', 'color' => 'Negro', 'precio' => '0.00', 'cantidad' => 5, 'especificacion' => 'No Stock', 'articulo_id' => $this->b->id],
        ],
    ]));

    $this->artisan('proveedores:importar-cotizacion', ['archivo' => $archivo])->expectsOutputToContain('SIMULACIÓN')->assertSuccessful();
    expect(Proveedor::query()->whereIn('nombre', ['CHINA', 'DESCONOCIDO'])->count())->toBe(0);

    $this->artisan('proveedores:importar-cotizacion', ['archivo' => $archivo, '--aplicar' => true])->assertSuccessful();
    $china = Proveedor::query()->where('nombre', 'CHINA')->sole();
    $desconocido = Proveedor::query()->where('nombre', 'DESCONOCIDO')->sole();
    expect($china->moneda)->toBe('USDT')
        ->and($china->gastos()->count())->toBe(2)
        ->and($china->articulos()->pluck('articulos_inventario.id')->all())->toBe([$this->a->id])
        ->and(bcadd((string) $china->articulos()->first()->pivot->coste_usdt, '0', 2))->toBe('20.00')
        ->and((bool) $china->articulos()->first()->pivot->preferido)->toBeTrue()
        ->and((bool) $itecnico->articulos()->first()->pivot->preferido)->toBeFalse()
        ->and($desconocido->articulos()->pluck('articulos_inventario.id')->sort()->values()->all())->toBe([$this->b->id, $this->c->id]);

    // Idempotente.
    $this->artisan('proveedores:importar-cotizacion', ['archivo' => $archivo, '--aplicar' => true])->assertSuccessful();
    expect(DB::table('articulo_proveedor')->count())->toBe(4)->and(DB::table('proveedor_gastos')->count())->toBe(2);
    @unlink($archivo);
});

test('MODO AVATAR: elimina un proveedor con sus vínculos y gastos; con dinero registrado no', function () {
    $china = pvChina($this->admin);
    $china->articulos()->attach($this->a->id, ['coste_usdt' => '20', 'preferido' => true]);
    $datos = ['motivo' => 'Proveedor cargado por error', 'confirmacion' => 'china'];

    pvComo($this->admin)->delete(route('panel.avatar.proveedores.eliminar', $china), $datos)->assertForbidden();

    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    pvComo($this->admin)->delete(route('panel.avatar.proveedores.eliminar', $china), ['motivo' => 'Proveedor cargado por error', 'confirmacion' => 'OTRO'])
        ->assertSessionHasErrors('confirmacion');
    pvComo($this->admin)->delete(route('panel.avatar.proveedores.eliminar', $china), $datos)->assertSessionHasNoErrors();

    expect(Proveedor::query()->find($china->id))->toBeNull()
        ->and(DB::table('articulo_proveedor')->where('proveedor_id', $china->id)->count())->toBe(0)
        ->and(DB::table('proveedor_gastos')->count())->toBe(0)
        ->and(ArticuloInventario::query()->find($this->a->id))->not->toBeNull()
        ->and(AvatarIntervencion::query()->where('operacion', 'proveedor_eliminar')->sole()->motivo)->toBe('Proveedor cargado por error');

    $conCuenta = Proveedor::create(['nombre' => 'CON CUENTA', 'activo' => true]);
    DB::table('proveedor_movimientos')->insert(['proveedor_id' => $conCuenta->id, 'tipo' => 'compra', 'fecha' => now(), 'descripcion' => 'Compra', 'importe' => '100', 'efecto' => 1, 'user_id' => $this->admin->id, 'created_at' => now()]);
    pvComo($this->admin)->delete(route('panel.avatar.proveedores.eliminar', $conCuenta), ['motivo' => 'Prueba de bloqueo', 'confirmacion' => 'CON CUENTA'])
        ->assertSessionHasErrors('motivo');
    expect(Proveedor::query()->find($conCuenta->id))->not->toBeNull();
});
