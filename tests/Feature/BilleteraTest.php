<?php

/**
 * Billetera del cliente: todo su dinero a favor, sin descontarle lo que debe. Lo pendiente (órdenes y ventas) y las
 * señas reservadas se ven aparte; con la billetera se pagan ventas y órdenes (medio «saldo»).
 */

use App\Models\ArticuloInventario;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\Pedido;
use App\Models\Venta;
use App\Support\Clientes\Billetera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clientes\Excedente;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\SeleccionCuentas;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Cuentas;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico');
    $this->asistente = e17Usuario('asistente');
    // e17Orden usa el primer cliente.
    $this->cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    $this->modulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 9000, 'stock' => 5, 'activo' => true, 'calidad' => 'INCELL', 'costo' => 4000]);
    Tesoreria::ingreso(['importe' => '100000', 'medio' => 'efectivo', 'concepto' => 'Fondo'], $this->admin);
});

function bilComo($u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** El cliente deja dinero a favor en efectivo, desde su ficha. */
function bilCredito(string $importe): void
{
    bilComo(test()->admin)->post(route('panel.clientes.movimientos.store', test()->cliente), [
        'tipo' => 'credito', 'importe' => $importe, 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
        'concepto' => 'Deja plata a favor', 'medio' => 'efectivo',
    ])->assertSessionHasNoErrors();
}

/** Orden con el importe aprobado ($), sin pagar. */
function bilOrdenAprobada(string $precio): OrdenReparacion
{
    $o = e17Orden(test()->admin);
    e17CotizarYAprobar($o, test()->admin, $precio);

    return $o->fresh();
}

function bilVenta(array $pagos): mixed
{
    return bilComo(test()->vendedor)->post(route('panel.ventas.store'), [
        'cliente_id' => test()->cliente->id, 'lineas' => [['tipo' => 'articulo', 'id' => test()->modulo->id, 'cantidad' => 1]],
        'pagos' => $pagos, 'descuento' => '0',
    ]);
}

function bilConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
}

test('la billetera es todo lo que dejó: la orden que debe se ve aparte y no se descuenta sola', function () {
    bilCredito('10000');
    $o = bilOrdenAprobada('8000');

    $b = Billetera::de($this->cliente->id);
    expect($b['billetera'])->toBe('10000.00')
        ->and($b['saldo'])->toBe('2000.00')
        ->and($b['pendientes'])->toHaveCount(1)
        ->and($b['pendientes'][0])->toMatchArray(['tipo' => 'orden', 'id' => $o->id, 'numero' => $o->numero, 'debe' => '8000.00'])
        ->and($b['senas'])->toBe([])
        ->and($b['otras_deudas'])->toBe('0.00');
});

test('se paga una venta con la billetera y después la orden con lo que queda, sin pasar por la caja', function () {
    bilCredito('10000');
    $o = bilOrdenAprobada('8000');
    $cajaAntes = CajaMovimiento::count();

    // Antes solo se ofrecían $2.000 (el saldo neto); ahora alcanza la billetera entera.
    bilVenta([['medio' => 'saldo', 'importe' => '9000']])->assertSessionHasNoErrors();
    expect(Venta::sole()->estado)->toBe('pagada')
        ->and(Billetera::de($this->cliente->id)['billetera'])->toBe('1000.00');

    // La orden: con más de lo que queda, no; con lo que queda, sí.
    bilComo($this->admin)->post(route('panel.ordenes.pagos', $o), ['pagos' => [['medio' => 'saldo', 'importe' => '8000']]])->assertSessionHasErrors('importe');
    bilComo($this->admin)->post(route('panel.ordenes.pagos', $o), ['pagos' => [['medio' => 'saldo', 'importe' => '1000']]])->assertSessionHasNoErrors();

    $pago = OrdenPago::query()->where('orden_id', $o->id)->sole();
    $b = Billetera::de($this->cliente->id);
    expect($pago->medio)->toBe('saldo')
        ->and(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('7000.00')
        ->and($b['billetera'])->toBe('0.00')
        ->and($b['pendientes'][0]['debe'])->toBe('7000.00')
        // Ni la venta ni la orden pagadas con la billetera movieron la caja.
        ->and(CajaMovimiento::count())->toBe($cajaAntes)
        // El saldo neto es el mismo que pagando con dinero y devolviéndolo: 10.000 − 9.000 − 8.000.
        ->and(CuentaCorriente::saldo($this->cliente->id))->toBe('-7000.00');
    bilConsistente();
});

test('revertir una mitad del pago con billetera revierte la otra: la billetera vuelve y la orden queda debiendo', function () {
    bilCredito('5000');
    $o = bilOrdenAprobada('8000');
    bilComo($this->admin)->post(route('panel.ordenes.pagos', $o), ['pagos' => [['medio' => 'saldo', 'importe' => '3000']]])->assertSessionHasNoErrors();
    $mas = ClienteMovimiento::query()->where('tipo', 'aplicacion')->where('signo', 1)->sole();

    bilComo($this->admin)->post(route('panel.clientes.movimientos.revertir', [$this->cliente, $mas]), ['motivo' => 'Se cargó a la orden equivocada'])->assertSessionHasNoErrors();

    expect(ClienteMovimiento::query()->where('tipo', 'aplicacion')->whereDoesntHave('reversion')->count())->toBe(0)
        ->and(Billetera::de($this->cliente->id)['billetera'])->toBe('5000.00')
        ->and(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('8000.00');
    bilConsistente();
});

test('la seña de una orden sin aprobar y la de un pedido abierto no están en la billetera', function () {
    bilCredito('1000');
    $o = e17Orden($this->admin, ['precio_informado' => '20000']);
    bilComo($this->admin)->post(route('panel.ordenes.pagos', $o), ['tipo' => 'sena', 'pagos' => [['medio' => 'efectivo', 'importe' => '5000']]])->assertSessionHasNoErrors();
    bilComo($this->vendedor)->post(route('panel.pedidos.store'), [
        'cliente_id' => $this->cliente->id, 'lineas' => [['id' => $this->modulo->id, 'cantidad' => 1, 'precio' => '9000']],
        'pagos' => [['medio' => 'efectivo', 'importe' => '4000']],
    ])->assertSessionHasNoErrors();
    $pedido = Pedido::query()->sole();

    $b = Billetera::de($this->cliente->id);
    expect($b['billetera'])->toBe('1000.00')
        ->and(collect($b['senas'])->map(fn ($s) => [$s['tipo'], $s['importe']])->all())->toEqualCanonicalizing([['orden', '5000.00'], ['pedido', '4000.00']])
        // Con la billetera no se paga más de lo que hay (las señas no cuentan).
        ->and(Billetera::disponible($this->cliente->id))->toBe('1000.00')
        // Al entregar el pedido, su propia seña sí.
        ->and(Billetera::disponible($this->cliente->id, $pedido))->toBe('5000.00');
    bilVenta([['medio' => 'saldo', 'importe' => '2000'], ['medio' => 'efectivo', 'importe' => '7000']])->assertSessionHasErrors('pagos');
});

test('el pedido usa su seña completa aunque el cliente deba una orden', function () {
    $o = bilOrdenAprobada('8000');
    bilComo($this->vendedor)->post(route('panel.pedidos.store'), [
        'cliente_id' => $this->cliente->id, 'lineas' => [['id' => $this->modulo->id, 'cantidad' => 1, 'precio' => '9000']],
        'pagos' => [['medio' => 'efectivo', 'importe' => '6000']],
    ])->assertSessionHasNoErrors();
    $pedido = Pedido::query()->sole();
    bilComo($this->vendedor)->post(route('panel.pedidos.reservar', $pedido))->assertSessionHasNoErrors();

    // Antes se usaba el saldo neto (6.000 − 8.000 = nada); ahora la seña entera.
    bilComo($this->vendedor)->post(route('panel.pedidos.entregar', $pedido), ['pagos' => [['medio' => 'efectivo', 'importe' => '3000']]])->assertSessionHasNoErrors();
    $venta = Venta::sole();
    expect($venta->estado)->toBe('pagada')
        ->and($venta->pagos()->where('medio', 'saldo')->sum('importe'))->toEqual(6000)
        ->and(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('8000.00')
        ->and(Billetera::de($this->cliente->id)['billetera'])->toBe('0.00');
    bilConsistente();
});

test('sin billetera suficiente, o pagando de más, la orden no se paga con la billetera', function () {
    $o = bilOrdenAprobada('8000');
    bilComo($this->admin)->post(route('panel.ordenes.pagos', $o), ['pagos' => [['medio' => 'saldo', 'importe' => '100']]])->assertSessionHasErrors('importe');
    expect(OrdenPago::count())->toBe(0);

    // Con billetera, no se acepta un pago mayor que lo que debe la orden (no hay excedente con la billetera).
    bilCredito('20000');
    bilComo($this->admin)->post(route('panel.ordenes.pagos', $o), ['excedente' => 'a_cuenta', 'pagos' => [['medio' => 'saldo', 'importe' => '9000']]])->assertSessionHasErrors('importe');
    expect(OrdenPago::count())->toBe(0);
});

test('la billetera la ven quien vende, cobra órdenes o ve cuentas; el técnico y el asistente no', function () {
    bilCredito('3000');
    $url = route('panel.clientes.billetera', $this->cliente);
    bilComo($this->vendedor)->getJson($url)->assertOk()->assertJsonPath('billetera', '3000.00');
    bilComo($this->admin)->getJson($url)->assertOk();
    bilComo($this->tecnico)->getJson($url)->assertForbidden();
    bilComo($this->asistente)->getJson($url)->assertForbidden();
});

test('la cuenta se muestra separada: a favor y lo que debe, en la búsqueda, el listado y la ficha', function () {
    bilCredito('10000');
    bilOrdenAprobada('8000');
    $separada = ['a_favor' => '10000.00', 'debe' => '8000.00', 'senas' => '0.00'];

    expect(Billetera::resumen($this->cliente->id))->toBe($separada);
    bilComo($this->vendedor)->getJson(route('panel.buscar.clientes', ['q' => 'Gómez']))->assertOk()
        ->assertJsonPath('0.billetera', $separada)
        // El saldo neto sigue igual: 10.000 − 8.000.
        ->assertJsonPath('0.cuenta.saldo', '2000.00');
    bilComo($this->admin)->get(route('panel.clientes.index'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('clientes.data.0.billetera', $separada));
    bilComo($this->admin)->get(route('panel.clientes.show', $this->cliente))->assertOk()
        ->assertInertia(fn ($p) => $p->where('billetera.billetera', '10000.00')->where('billetera.debe', '8000.00'));
});

/** Cobrado en la caja por esta venta u orden (pagos que entraron). */
function bilCajaDe(string $tipo): string
{
    return Dinero::normalizar((string) CajaMovimiento::query()->where('tipo', $tipo)->sum('importe'));
}

test('con billetera y efectivo de más: usar menos billetera o dar vuelto, siempre eligiendo', function () {
    bilCredito('8000');
    // Venta de $9.000: $8.000 de billetera y un billete de $2.000 → sobran $1.000.
    $pagos = [['medio' => 'saldo', 'importe' => '8000'], ['medio' => 'efectivo', 'importe' => '2000']];

    bilVenta($pagos)->assertSessionHasErrors('pagos');
    bilComo($this->vendedor)->post(route('panel.ventas.store'), [
        'cliente_id' => $this->cliente->id, 'lineas' => [['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1]],
        'pagos' => $pagos, 'descuento' => '0', 'excedente' => 'a_cuenta',
    ])->assertSessionHasErrors('pagos');
    expect(Venta::count())->toBe(0);

    // Usar menos billetera: $7.000 de la billetera y los $2.000 en efectivo; le quedan $1.000 a favor.
    bilComo($this->vendedor)->post(route('panel.ventas.store'), [
        'cliente_id' => $this->cliente->id, 'lineas' => [['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1]],
        'pagos' => $pagos, 'descuento' => '0', 'excedente' => 'menos_billetera',
    ])->assertSessionHasNoErrors();
    $venta = Venta::sole();
    expect($venta->estado)->toBe('pagada')
        ->and(Dinero::normalizar((string) $venta->pagos()->where('medio', 'saldo')->sum('importe')))->toBe('7000.00')
        ->and(bilCajaDe('cobro_venta'))->toBe('2000.00')
        ->and(Billetera::de($this->cliente->id)['billetera'])->toBe('1000.00');
    bilConsistente();
});

test('con billetera, el vuelto sale del efectivo y la billetera se usa entera', function () {
    bilCredito('8000');
    bilComo($this->vendedor)->post(route('panel.ventas.store'), [
        'cliente_id' => $this->cliente->id, 'lineas' => [['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1]],
        'pagos' => [['medio' => 'saldo', 'importe' => '8000'], ['medio' => 'efectivo', 'importe' => '2000']], 'descuento' => '0', 'excedente' => 'vuelto',
    ])->assertSessionHasNoErrors();

    expect(Dinero::normalizar((string) Venta::sole()->pagos()->where('medio', 'saldo')->sum('importe')))->toBe('8000.00')
        ->and(bilCajaDe('cobro_venta'))->toBe('1000.00')
        ->and(Billetera::de($this->cliente->id)['billetera'])->toBe('0.00');
    bilConsistente();
});

test('«usar menos billetera» sin pagar con la billetera no se acepta', function () {
    bilComo($this->vendedor)->post(route('panel.ventas.store'), [
        'cliente_id' => $this->cliente->id, 'lineas' => [['tipo' => 'articulo', 'id' => $this->modulo->id, 'cantidad' => 1]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '10000']], 'descuento' => '0', 'excedente' => 'menos_billetera',
    ])->assertSessionHasErrors('pagos');
    expect(Venta::count())->toBe(0);
});

test('en la orden, con billetera y efectivo de más, también se usa menos billetera', function () {
    bilCredito('5000');
    $o = bilOrdenAprobada('8000');
    $pagos = ['pagos' => [['medio' => 'saldo', 'importe' => '5000'], ['medio' => 'efectivo', 'importe' => '5000']]];

    bilComo($this->admin)->post(route('panel.ordenes.pagos', $o), $pagos)->assertSessionHasErrors('importe');
    bilComo($this->admin)->post(route('panel.ordenes.pagos', $o), $pagos + ['excedente' => 'menos_billetera'])->assertSessionHasNoErrors();

    expect(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('0.00')
        ->and(Dinero::normalizar((string) OrdenPago::query()->where('medio', 'saldo')->sum('importe')))->toBe('3000.00')
        ->and(bilCajaDe('cobro_orden'))->toBe('5000.00')
        ->and(Billetera::de($this->cliente->id)['billetera'])->toBe('2000.00');
    bilConsistente();
});

test('al entregar la orden, la billetera funciona como en la venta: usar menos billetera o dar vuelto', function (string $destino, string $caja, string $queda) {
    bilCredito('5000');
    $o = bilOrdenAprobada('8000');
    OrdenReparacion::query()->whereKey($o->id)->update(['estado' => 'listo_para_retirar']);
    $entrega = ['retirado_por' => 'Laura Gómez', 'conformidad' => true,
        'pagos' => [['medio' => 'saldo', 'importe' => '5000'], ['medio' => 'efectivo', 'importe' => '5000']]];

    // Sin elegir qué hacer con los $2.000 que sobran: no se entrega y el error va al importe.
    bilComo($this->admin)->post(route('panel.ordenes.entrega', $o), $entrega)->assertSessionHasErrors('importe');
    expect($o->fresh()->estado)->toBe('listo_para_retirar');

    bilComo($this->admin)->post(route('panel.ordenes.entrega', $o), $entrega + ['excedente' => $destino])->assertSessionHasNoErrors();
    expect($o->fresh()->estado)->toBe('entregado')
        ->and(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('0.00')
        ->and(bilCajaDe('cobro_orden'))->toBe($caja)
        ->and(Billetera::de($this->cliente->id)['billetera'])->toBe($queda);
    bilConsistente();
})->with([
    'usar menos billetera' => ['menos_billetera', '5000.00', '2000.00'],
    'vuelto' => ['vuelto', '3000.00', '0.00'],
]);

test('la plata a favor de clientes en Cuentas: suma las billeteras, sin descontar deudas ni contar señas reservadas', function () {
    // Sin plata a favor, la tarjeta figura en cero.
    expect(Billetera::aFavorDeClientes())->toBe(['total' => '0.00', 'clientes' => []]);
    // Laura: deja $10.000 y debe una orden de $8.000 → cuenta $10.000.
    bilCredito('10000');
    bilOrdenAprobada('8000');
    // Ana: solo la seña de un pedido abierto → no cuenta.
    $ana = Cliente::create(['nombre' => 'Ana', 'apellido' => 'Pérez']);
    bilComo($this->vendedor)->post(route('panel.pedidos.store'), [
        'cliente_id' => $ana->id, 'lineas' => [['id' => $this->modulo->id, 'cantidad' => 1, 'precio' => '9000']],
        'pagos' => [['medio' => 'efectivo', 'importe' => '4000']],
    ])->assertSessionHasNoErrors();
    // Beto: debe $5.000 y pagó $2.000 → sigue debiendo, no aparece.
    $beto = Cliente::create(['nombre' => 'Beto', 'apellido' => 'Ruiz']);
    CuentaCorriente::registrar($beto, ['tipo' => 'cargo', 'importe' => '5000', 'concepto' => 'Cargo'], $this->admin);
    CuentaCorriente::registrar($beto, ['tipo' => 'pago', 'importe' => '2000', 'concepto' => 'Pago parcial'], $this->admin);
    // Carla: deja $3.000.
    $carla = Cliente::create(['nombre' => 'Carla', 'apellido' => 'Sosa']);
    CuentaCorriente::registrar($carla, ['tipo' => 'credito', 'importe' => '3000', 'concepto' => 'A favor'], $this->admin);

    $r = Billetera::aFavorDeClientes();
    expect($r['total'])->toBe('13000.00')
        ->and($r['clientes'])->toBe([
            ['id' => $this->cliente->id, 'nombre' => $this->cliente->nombreCompleto(), 'importe' => '10000.00'],
            ['id' => $carla->id, 'nombre' => $carla->nombreCompleto(), 'importe' => '3000.00'],
        ]);

    bilComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('a_favor_clientes.total', '13000.00')->has('a_favor_clientes.clientes', 2));
    // La página exige finanzas.ver: el técnico no la ve.
    bilComo($this->tecnico)->get(route('panel.finanzas.cuentas'))->assertForbidden();
});

test('la plata a favor de clientes se reparte por las cuentas de sus últimos cobros; lo que no se cobró queda aparte', function () {
    $cajon = Cuentas::crearCuenta(['nombre' => 'Cajón', 'tipo' => 'efectivo'], $this->admin);
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    $carla = Cliente::create(['nombre' => 'Carla', 'apellido' => 'Sosa']);
    // Sin plata a favor, no hay reparto.
    expect(Billetera::repartoPorCuentas())->toBe(['cuentas' => [], 'sin_cobro' => '0.00']);

    // Laura deja $6.000 en el Cajón y después $4.000 por el Banco; Carla, $2.000 sin cuenta y $1.500 cargados a mano.
    Excedente::acreditar($this->cliente, [['medio' => 'efectivo', 'importe' => '6000.00', 'cuenta_financiera_id' => $cajon->id]], 'Prueba', $this->admin, $this->cliente);
    Excedente::acreditar($this->cliente, [['medio' => 'transferencia', 'importe' => '4000.00', 'cuenta_financiera_id' => $banco->id]], 'Prueba', $this->admin, $this->cliente);
    Excedente::acreditar($carla, [['medio' => 'efectivo', 'importe' => '2000.00']], 'Prueba', $this->admin, $carla);
    CuentaCorriente::registrar($carla, ['tipo' => 'credito', 'importe' => '1500', 'concepto' => 'A favor'], $this->admin);
    // Un cobro revertido no cuenta: Carla dejó $9.000 más en el Banco y se anuló.
    Excedente::acreditar($carla, [['medio' => 'transferencia', 'importe' => '9000.00', 'cuenta_financiera_id' => $banco->id]], 'Prueba', $this->admin, $carla);
    $anulado = CajaMovimiento::query()->where('importe', 9000)->sole();
    Caja::revertir($anulado, 'Error de carga', $this->admin);
    CuentaCorriente::registrar($carla, ['tipo' => 'cargo', 'importe' => '9000', 'concepto' => 'Anulación del crédito'], $this->admin);

    // Laura gasta $5.000 de su billetera: le quedan $5.000, que se toman de los cobros más nuevos (Banco $4.000, Cajón $1.000).
    CuentaCorriente::registrar($this->cliente, ['tipo' => 'cargo', 'importe' => '5000', 'concepto' => 'Usó parte'], $this->admin);

    // El cobro sin cuenta indicada quedó en la cuenta por defecto del efectivo (o «sin cuenta asignada» si no hay).
    $deCarla = CajaMovimiento::query()->where('importe', 2000)->value('cuenta_financiera_id') ?? SeleccionCuentas::SIN_CUENTA;
    expect(Billetera::repartoPorCuentas())->toBe([
        'cuentas' => [$banco->id => '4000.00', $cajon->id => '1000.00', $deCarla => '2000.00'],
        'sin_cobro' => '1500.00',
    ]);
    bilComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('a_favor_clientes.total', '8500.00')->where('a_favor_cuentas.sin_cobro', '1500.00'));
});

test('desde la ficha del cliente se paga con la billetera una venta pendiente y una orden (importe y medio sueltos)', function () {
    // Venta fiada: queda debiendo los $9.000 del módulo.
    bilVenta([])->assertSessionHasNoErrors();
    $venta = Venta::sole();
    bilCredito('10000');
    $o = bilOrdenAprobada('8000');
    $cajaAntes = CajaMovimiento::count();

    // Como lo manda el modal «Pagar con billetera»: importe con coma y medio «saldo».
    bilComo($this->vendedor)->post(route('panel.ventas.pagos', $venta), ['importe' => '9000,00', 'medio' => 'saldo'])->assertSessionHasNoErrors();
    expect($venta->fresh()->estado)->toBe('pagada')
        ->and(Billetera::de($this->cliente->id)['billetera'])->toBe('1000.00');

    // La orden: no pasa de lo que queda en la billetera.
    bilComo($this->admin)->post(route('panel.ordenes.pagos', $o), ['importe' => '1500,00', 'medio' => 'saldo'])->assertSessionHasErrors('importe');
    bilComo($this->admin)->post(route('panel.ordenes.pagos', $o), ['importe' => '1000,00', 'medio' => 'saldo'])->assertSessionHasNoErrors();
    expect(CuentaCorriente::totalesDeOrigen($o)['pendiente'])->toBe('7000.00')
        ->and(Billetera::de($this->cliente->id)['billetera'])->toBe('0.00')
        ->and(CajaMovimiento::count())->toBe($cajaAntes);

    // Quien no cobra ventas ni órdenes no puede usarla.
    bilComo($this->tecnico)->post(route('panel.ventas.pagos', $venta), ['importe' => '1,00', 'medio' => 'saldo'])->assertForbidden();
    bilConsistente();
});
