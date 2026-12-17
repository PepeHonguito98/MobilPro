<?php

/**
 * Aviso de costo y margen de contribución (diciembre de 2026): al cotizar y entregar una orden, y al vender. Avisa
 * pero nunca impide guardar; los montos de una venta son solo para quien ve costos.
 */

use App\Models\ArticuloInventario;
use App\Models\EquipoVenta;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\Venta;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Margen;
use App\Support\Ordenes\TallerOrden;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->socio = e17Usuario('socio', ['name' => 'Socio Uno']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vendedora Uno']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->asistente = e17Usuario('asistente', ['name' => 'Asistente Uno']);
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A13', 'precio_venta' => 25000, 'stock' => 9, 'activo' => true]);
});

function mcComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Orden tomada por el técnico, a cotizar. */
function mcOrden(array $cambios = ['precio_modalidad' => 'cotizar']): OrdenReparacion
{
    $o = e17Orden(test()->vendedor, $cambios);
    mcComo(test()->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();

    return $o->fresh();
}

function mcMargenOrden(OrdenReparacion $o, User $u): ?array
{
    return mcComo($u)->get(route('panel.ordenes.show', $o))->assertOk()->viewData('page')['props']['orden']['margen'];
}

function mcPrecio(OrdenReparacion $o, string $precio): void
{
    mcComo(test()->tecnico)->post(route('panel.ordenes.diagnostico-precio', $o), ['diagnostico' => 'Módulo roto', 'precio' => $precio])->assertSessionHasNoErrors();
}

function mcLinea(ArticuloInventario|EquipoVenta $p, int $cantidad = 1, ?string $precio = null): array
{
    return ['tipo' => $p instanceof EquipoVenta ? 'equipo' : 'articulo', 'id' => $p->id, 'cantidad' => $cantidad, 'precio' => $precio];
}

function mcMargenVenta(User $u, array $lineas, array $datos = []): mixed
{
    return mcComo($u)->postJson(route('panel.ventas.margen'), $datos + ['lineas' => $lineas, 'descuento' => '0'])->assertOk()->json('margen');
}

test('la regla: rojo, verde, justo y sin registro; un costo parcial que ya supera al precio también es rojo', function (string $precio, ?string $costo, array $faltan, string $estado, ?string $margen) {
    expect(Margen::de($precio, $costo, $faltan))->toMatchArray(['estado' => $estado, 'margen' => $margen, 'faltan' => $faltan]);
})->with([
    'costo mayor' => ['100.00', '100.01', [], 'rojo', '-0.01'],
    'precio mayor' => ['100.00', '99.99', [], 'verde', '0.01'],
    'iguales' => ['100.00', '100.00', [], 'justo', '0.00'],
    'sin costo' => ['100.00', null, [], 'sin_registro', null],
    'falta uno' => ['100.00', '60.00', ['Flex'], 'sin_registro', null],
    'falta uno y ya supera' => ['100.00', '130.00', ['Flex'], 'rojo', '-30.00'],
]);

test('al cotizar una orden se compara con los repuestos ya cargados, avisa en rojo y deja guardar', function () {
    $o = mcOrden();
    expect(mcMargenOrden($o, $this->tecnico))->toBe(['costo' => null, 'faltan' => [], 'vigente' => null]);

    mcPrecio($o, '40000');
    expect(mcMargenOrden($o, $this->tecnico)['vigente']['estado'])->toBe('sin_registro');

    TallerOrden::usarRepuesto($o->fresh(), ['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1], $this->admin);
    expect(mcMargenOrden($o, $this->tecnico))->toMatchArray(['costo' => '25000.00'])
        ->and(mcMargenOrden($o, $this->tecnico)['vigente'])->toMatchArray(['estado' => 'verde', 'margen' => '15000.00']);

    mcPrecio($o, '20000');
    expect(mcMargenOrden($o, $this->vendedor)['vigente'])->toMatchArray(['estado' => 'rojo', 'costo' => '25000.00', 'margen' => '-5000.00'])
        ->and(mcMargenOrden($o, $this->asistente))->toBeNull();
});

test('en la orden no cuentan los repuestos en prueba, devueltos ni de baja; sí los costos asignados y lo comprado afuera', function () {
    $o = mcOrden();
    mcPrecio($o, '40000');
    TallerOrden::usarRepuesto($o->fresh(), ['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1, 'prueba' => true], $this->admin);
    foreach (['devuelto', 'baja'] as $estado) {
        TallerOrden::usarRepuesto($o->fresh(), ['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1], $this->admin);
        DB::table('orden_repuestos')->where('orden_id', $o->id)->where('estado', 'usado')->update(['estado' => $estado]);
    }
    expect(mcMargenOrden($o, $this->admin)['vigente']['estado'])->toBe('sin_registro');

    TallerOrden::usarRepuestoExterno($o->fresh(), 'Flex de carga', 2, '3000.00', $this->admin);
    Costos::asignarAOrden($o, 'insumo', 'Pegamento', '1000', $this->admin);
    expect(mcMargenOrden($o, $this->admin)['vigente'])->toMatchArray(['estado' => 'verde', 'costo' => '7000.00', 'margen' => '33000.00'])
        ->and(Costos::margenOrden($o->id)['costo'])->toBe('7000.00');

    TallerOrden::usarRepuesto($o->fresh(), ['descripcion' => 'Tornillos', 'cantidad' => 1], $this->admin);
    expect(mcMargenOrden($o, $this->admin)['vigente'])->toMatchArray(['estado' => 'sin_registro', 'faltan' => ['Tornillos'], 'margen' => null]);
});

test('la entrega avisa con lo que se le cobra al cliente, deja entregar en rojo y lo sigue mostrando después', function () {
    $o = mcOrden(['precio_modalidad' => 'fijo', 'precio_desde' => '20000']);
    expect(mcMargenOrden($o, $this->vendedor)['vigente']['estado'])->toBe('sin_registro');
    TallerOrden::usarRepuesto($o->fresh(), ['articulo_inventario_id' => $this->modulo->id, 'cantidad' => 1], $this->admin);
    expect(mcMargenOrden($o, $this->vendedor)['vigente']['margen'])->toBe('-5000.00');

    mcComo($this->tecnico)->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de módulo'])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('listo_para_retirar')
        ->and(mcMargenOrden($o, $this->vendedor)['vigente'])->toMatchArray(['estado' => 'rojo', 'margen' => '-5000.00']);

    mcComo($this->vendedor)->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'conformidad' => true])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('entregado')
        ->and(mcMargenOrden($o, $this->vendedor)['vigente'])->toMatchArray(['estado' => 'rojo', 'margen' => '-5000.00'])
        ->and(Costos::margenOrden($o->id)['margen'])->toBe('-5000.00');
});

test('al vender, el costo sale del proveedor en su moneda; cuentan cantidad, descuento y equipos', function () {
    mcComo($this->admin)->post(route('panel.divisas.store'), ['codigo' => 'USDT', 'nombre' => 'Tether', 'valor' => '1000'])->assertSessionHasNoErrors();
    $china = Proveedor::create(['nombre' => 'CHINA', 'activo' => true]);
    mcComo($this->admin)->put(route('panel.proveedores.costos', $china), ['moneda' => 'USDT', 'gastos' => []])->assertSessionHasNoErrors();
    $china->articulos()->attach($this->modulo->id, ['coste_usdt' => '20', 'preferido' => true]);
    [, $dispositivo] = e17Base();
    $equipo = EquipoVenta::create(['dispositivo_id' => $dispositivo->id, 'condicion' => 'usado', 'stock' => 1]);
    Costos::registrar('equipo', $equipo->id, '90000', $this->admin);

    expect(mcMargenVenta($this->admin, [mcLinea($this->modulo, 2)]))->toMatchArray(['estado' => 'verde', 'costo' => '40000.00', 'margen' => '10000.00'])
        ->and(mcMargenVenta($this->admin, [mcLinea($this->modulo, 2)], ['descuento' => '10000']))->toMatchArray(['estado' => 'justo', 'margen' => '0.00'])
        ->and(mcMargenVenta($this->admin, [mcLinea($this->modulo, 2)], ['descuento' => '10001']))->toMatchArray(['estado' => 'rojo', 'margen' => '-1.00'])
        ->and(mcMargenVenta($this->admin, [mcLinea($this->modulo), mcLinea($equipo, 1, '100000')]))->toMatchArray(['estado' => 'verde', 'costo' => '110000.00', 'margen' => '15000.00'])
        // Falta el precio del equipo, o el descuento supera al subtotal: todavía no hay nada para avisar.
        ->and(mcMargenVenta($this->admin, [mcLinea($equipo)]))->toBeNull()
        ->and(mcMargenVenta($this->admin, [mcLinea($this->modulo)], ['descuento' => '30000']))->toBeNull()
        ->and(mcMargenVenta($this->admin, [mcLinea($this->modulo), ['tipo' => 'otro', 'descripcion' => 'Funda', 'cantidad' => 1, 'precio' => '5000']]))
        ->toMatchArray(['estado' => 'sin_registro', 'costo' => null, 'faltan' => ['Funda']]);
});

test('el vendedor recibe el aviso sin ningún monto; sin permiso para vender no hay consulta', function () {
    Costos::registrar('articulo', $this->modulo->id, '30000', $this->admin);

    expect(mcMargenVenta($this->vendedor, [mcLinea($this->modulo)]))->toBe(['estado' => 'rojo', 'costo' => null, 'margen' => null, 'faltan' => []]);
    foreach ([$this->tecnico, $this->asistente, $this->socio] as $sinVentas) {
        mcComo($sinVentas)->postJson(route('panel.ventas.margen'), ['lineas' => [mcLinea($this->modulo)], 'descuento' => '0'])->assertForbidden();
    }
});

test('con aviso rojo se vende igual; la ficha usa el costo guardado en la venta y una anulada no avisa', function () {
    Costos::registrar('articulo', $this->modulo->id, '30000', $this->admin);
    $sinCosto = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A20', 'precio_venta' => 10000, 'stock' => 5, 'activo' => true]);
    $vender = function (ArticuloInventario $a, string $total): Venta {
        mcComo($this->vendedor)->post(route('panel.ventas.store'), ['lineas' => [mcLinea($a)], 'descuento' => '0', 'pagos' => [['medio' => 'efectivo', 'importe' => $total]]])->assertSessionHasNoErrors();

        return Venta::query()->latest('id')->firstOrFail();
    };
    $ficha = fn (Venta $v, User $u) => mcComo($u)->get(route('panel.ventas.show', $v))->assertOk()->viewData('page')['props']['venta']['margen'];

    mcMargenVenta($this->vendedor, [mcLinea($this->modulo)]);
    expect(Venta::count())->toBe(0)->and($this->modulo->fresh()->stock)->toBe(9);

    $roja = $vender($this->modulo, '25000');
    expect($ficha($roja, $this->socio))->toBe(['estado' => 'rojo', 'costo' => '30000.00', 'margen' => '-5000.00', 'faltan' => []])
        ->and($ficha($roja, $this->vendedor))->toBe(['estado' => 'rojo', 'costo' => null, 'margen' => null, 'faltan' => []])
        ->and($ficha($vender($sinCosto, '10000'), $this->socio)['estado'])->toBe('sin_registro');

    $roja->forceFill(['estado' => 'anulada'])->save();
    expect($ficha($roja, $this->socio))->toBeNull();
});
