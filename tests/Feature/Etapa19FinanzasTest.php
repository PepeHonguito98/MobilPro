<?php

/**
 * Etapa 19 — Finanzas y contabilidad de gestión: caja (ingresos, ajustes, transferencias y
 * anulaciones), gastos con comprobante, costos y márgenes, cuentas de proveedores (deuda y
 * vencido calculados), contabilidad de partida doble (asientos numerados, inmutables,
 * automáticos idempotentes, reversiones y períodos cerrados) e informes. Permisos por rol.
 */

use App\Models\ArticuloInventario;
use App\Models\Asiento;
use App\Models\AsientoLinea;
use App\Models\CajaMovimiento;
use App\Models\CostoHistorial;
use App\Models\CuentaContable;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\OrdenCosto;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\UsuarioPermiso;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Informes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Permisos\Permisos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
    $this->socio = e17Usuario('socio');
    $this->vendedor = e17Usuario('vendedor');
    $this->tecnico = e17Usuario('tecnico');
    $this->asistente = e17Usuario('asistente');
    Contabilidad::olvidarCuentas();
});

afterEach(fn () => Carbon::setTestNow());

function e19Saldos(): array
{
    return collect(Informes::saldosPorMedio(now(CuentaCorriente::ZONA)->addMinute()->format('Y-m-d H:i:s')))->pluck('saldo', 'medio')->all();
}

/** Todos los asientos cuadran (debe = haber) y su total coincide con las líneas. */
function e19AsientosCuadran(): bool
{
    foreach (Asiento::with('lineas')->get() as $a) {
        $d = $a->lineas->sum(fn ($l) => (float) $l->getRawOriginal('debe'));
        $h = $a->lineas->sum(fn ($l) => (float) $l->getRawOriginal('haber'));
        if (abs($d - $h) > 0.001 || abs($d - (float) $a->getRawOriginal('total')) > 0.001 || $a->lineas->count() < 2) {
            return false;
        }
    }

    return true;
}

function e19Articulo(string $modelo = 'A13', int $precio = 10000): ArticuloInventario
{
    return ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => $modelo, 'precio_venta' => $precio, 'stock' => 10, 'activo' => true, 'calidad' => 'OLED']);
}

test('permisos: solo admin y socio ven finanzas; socio no registra; técnico, asistente y vendedor no entran', function () {
    foreach ([$this->tecnico, $this->asistente, $this->vendedor] as $u) {
        foreach (['panel.finanzas.caja', 'panel.finanzas.gastos', 'panel.finanzas.costos', 'panel.finanzas.proveedores', 'panel.finanzas.informes', 'panel.contabilidad'] as $r) {
            expect(e17Estado($u, 'get', route($r)))->toBe(403);
        }
        expect(e17Estado($u, 'post', route('panel.finanzas.caja.store'), ['tipo' => 'ingreso']))->toBe(403);
    }
    foreach (['panel.finanzas.caja', 'panel.finanzas.gastos', 'panel.finanzas.costos', 'panel.finanzas.proveedores', 'panel.finanzas.informes', 'panel.contabilidad'] as $r) {
        expect(e17Estado($this->socio, 'get', route($r)))->toBe(200)
            ->and(e17Estado($this->admin, 'get', route($r)))->toBe(200);
    }
    // El socio consulta pero no registra, anula ni administra la contabilidad.
    expect(e17Estado($this->socio, 'post', route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'importe' => '10', 'medio' => 'efectivo', 'concepto' => 'X']))->toBe(403)
        ->and(e17Estado($this->socio, 'post', route('panel.finanzas.gastos.store'), []))->toBe(403)
        ->and(e17Estado($this->socio, 'post', route('panel.finanzas.costos.store'), []))->toBe(403)
        ->and(e17Estado($this->socio, 'post', route('panel.contabilidad.asientos.store'), []))->toBe(403)
        ->and(e17Estado($this->socio, 'post', route('panel.contabilidad.cerrar'), ['periodo' => '2020-01']))->toBe(403);
    expect(CajaMovimiento::count())->toBe(0);

    // Permiso individual «finanzas»: un vendedor puede cargar gastos y ver la caja, sin anular.
    UsuarioPermiso::create(['user_id' => $this->vendedor->id, 'permiso' => 'finanzas']);
    Permisos::olvidar($this->vendedor);
    expect(e17Estado($this->vendedor, 'get', route('panel.finanzas.caja')))->toBe(200)
        ->and(e17Estado($this->vendedor, 'post', route('panel.finanzas.caja.store'), [
            'tipo' => 'ingreso', 'importe' => '1000', 'medio' => 'efectivo', 'concepto' => 'Aporte',
        ]))->toBe(302)
        ->and(e17Estado($this->vendedor, 'post', route('panel.finanzas.caja.anular', CajaMovimiento::firstOrFail()), ['motivo' => 'Prueba de permiso']))->toBe(403)
        ->and(e17Estado($this->vendedor, 'get', route('panel.contabilidad')))->toBe(403);
});

test('gasto con comprobante sale de la caja; anularlo lo devuelve con una reversión y no se borra', function () {
    Storage::fake('local');
    $cat = GastoCategoria::where('nombre', 'like', 'Alquiler%')->firstOrFail();
    $this->actingAs($this->admin)->post(route('panel.finanzas.gastos.store'), [
        'categoria_id' => $cat->id, 'descripcion' => 'Alquiler de diciembre', 'importe' => '150000,50', 'medio' => 'transferencia',
        'comprobante_numero' => 'A-0001', 'comprobante' => UploadedFile::fake()->create('factura.pdf', 20, 'application/pdf'),
    ])->assertSessionHasNoErrors();
    $g = Gasto::sole();
    expect(Dinero::normalizar((string) $g->getRawOriginal('importe')))->toBe('150000.50')->and($g->comprobante)->not->toBeNull()
        ->and(Storage::disk('local')->exists($g->comprobante))->toBeTrue()
        ->and($g->movimiento->tipo)->toBe('gasto')->and($g->movimiento->sentido)->toBe(-1)
        ->and(e19Saldos()['transferencia'])->toBe('-150000.50');
    $this->actingAs($this->admin)->get(route('panel.finanzas.gastos.comprobante', $g))->assertOk();
    $this->actingAs($this->socio)->get(route('panel.finanzas.gastos'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Finanzas/Gastos')->where('total', '150000.50')->has('gastos.data', 1));

    // El motivo es obligatorio; el socio no puede anular.
    expect(e17Estado($this->socio, 'post', route('panel.finanzas.gastos.anular', $g), ['motivo' => 'Cargado dos veces']))->toBe(403);
    $this->actingAs($this->admin)->post(route('panel.finanzas.gastos.anular', $g), ['motivo' => 'no'])->assertSessionHasErrors('motivo');
    $this->actingAs($this->admin)->post(route('panel.finanzas.gastos.anular', $g), ['motivo' => 'Cargado dos veces'])->assertSessionHasNoErrors();
    $g->refresh();
    expect($g->anulado_at)->not->toBeNull()->and($g->anulado_por)->toBe($this->admin->id)
        ->and(e19Saldos()['transferencia'])->toBe('0.00')
        ->and(CajaMovimiento::where('tipo', 'reversion')->where('revierte_id', $g->caja_movimiento_id)->exists())->toBeTrue();
    $this->actingAs($this->admin)->post(route('panel.finanzas.gastos.anular', $g), ['motivo' => 'Otra vez más'])->assertSessionHasErrors('motivo');
    expect(fn () => $g->delete())->toThrow(LogicException::class)
        ->and(fn () => $g->forceFill(['importe' => 1])->save())->toThrow(LogicException::class);

    // Categoría nueva: crea su cuenta contable de gastos.
    $this->actingAs($this->admin)->post(route('panel.finanzas.categorias.store'), ['nombre' => 'Capacitación'])->assertSessionHasNoErrors();
    expect(GastoCategoria::where('nombre', 'Capacitación')->firstOrFail()->cuenta_id)->not->toBeNull();
    expect(e17Estado($this->socio, 'post', route('panel.finanzas.categorias.store'), ['nombre' => 'Otra']))->toBe(403);
});

test('transferencia entre medios: dos filas, no es flujo; anularla revierte las dos; asientos idempotentes', function () {
    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Aporte de socio'])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'transferencia', 'importe' => '1000', 'medio' => 'efectivo', 'medio_destino' => 'efectivo'])
        ->assertSessionHasErrors('medio_destino');
    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'transferencia', 'importe' => '1000', 'medio' => 'efectivo', 'medio_destino' => 'transferencia'])
        ->assertSessionHasNoErrors();
    expect(CajaMovimiento::where('tipo', 'transferencia')->count())->toBe(2)
        ->and(e19Saldos())->toMatchArray(['efectivo' => '4000.00', 'transferencia' => '1000.00']);
    [$ini, $fin] = [now(CuentaCorriente::ZONA)->startOfDay()->format('Y-m-d H:i:s'), now(CuentaCorriente::ZONA)->endOfDay()->format('Y-m-d H:i:s')];
    expect(Informes::flujo($ini, $fin))->toMatchArray(['entradas' => '5000.00', 'salidas' => '0.00', 'neto' => '5000.00']);

    // Un ajuste necesita motivo.
    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ajuste', 'sentido' => -1, 'importe' => '100', 'medio' => 'efectivo', 'concepto' => 'Arqueo'])
        ->assertSessionHasErrors('observaciones');

    // Etapa 21.5: cada operación confirmada ya dejó su asiento (el ingreso y la transferencia,
    // un asiento con las dos filas); sincronizar de nuevo no crea nada.
    expect(Asiento::where('tipo', 'automatico')->count())->toBe(2)
        ->and(Contabilidad::pendientesDeSincronizar())->toBe(0)
        ->and(Contabilidad::sincronizar($this->admin)['creados'])->toBe(0);

    $t = CajaMovimiento::where('tipo', 'transferencia')->firstOrFail();
    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.anular', $t), ['motivo' => 'Era a otra cuenta'])->assertSessionHasNoErrors();
    expect(CajaMovimiento::where('tipo', 'reversion')->count())->toBe(2)
        ->and(e19Saldos())->toMatchArray(['efectivo' => '5000.00', 'transferencia' => '0.00']);
    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.anular', $t), ['motivo' => 'Otra vez'])->assertSessionHasErrors();
    expect(Contabilidad::sincronizar($this->admin)['creados'])->toBe(0)
        ->and(Asiento::where('origen_clave', 'like', 'transferencia_rev:%')->count())->toBe(1)
        ->and(e19AsientosCuadran())->toBeTrue();
});

test('costos: el costo registrado no cambia el precio; la venta guarda el costo y da el margen; contabilidad cuadra', function () {
    $a = e19Articulo('A13', 10000);
    $b = e19Articulo('A23', 8000);
    $this->actingAs($this->admin)->post(route('panel.finanzas.costos.store'), ['tipo' => 'articulo', 'id' => $a->id, 'costo' => '6000'])->assertSessionHasNoErrors();
    expect(e17Estado($this->socio, 'post', route('panel.finanzas.costos.store'), ['tipo' => 'articulo', 'id' => $a->id, 'costo' => '1']))->toBe(403)
        ->and($a->fresh()->getRawOriginal('precio_venta'))->toBe($a->getRawOriginal('precio_venta'))
        ->and(Costos::actual('articulo', $a->id))->toBe('6000.00')
        ->and(Costos::actual('articulo', $b->id))->toBeNull();

    auth()->forgetGuards();
    $this->actingAs($this->admin)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $a->id, 'cantidad' => 2]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '20000']], 'descuento' => '0',
    ])->assertSessionHasNoErrors();
    $v = Venta::sole();
    expect(Costos::margenVenta($v->id))->toBe(['ingreso' => '20000.00', 'costo' => '12000.00', 'margen' => '8000.00', 'completo' => true]);
    // Un costo nuevo no cambia el de una venta ya hecha.
    Costos::registrar('articulo', $a->id, '7000', $this->admin);
    expect(Costos::margenVenta($v->id)['costo'])->toBe('12000.00');

    // Venta de un ítem sin costo: margen incompleto (no se inventa el costo).
    $this->actingAs($this->admin)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $b->id, 'cantidad' => 1]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '8000']], 'descuento' => '0',
    ])->assertSessionHasNoErrors();
    $v2 = Venta::latest('id')->firstOrFail();
    expect(Costos::margenVenta($v2->id)['completo'])->toBeFalse();
    // El cálculo agrupado del informe coincide con el de cada venta.
    [$ini, $fin] = [now(CuentaCorriente::ZONA)->startOfDay()->format('Y-m-d H:i:s'), now(CuentaCorriente::ZONA)->endOfDay()->format('Y-m-d H:i:s')];
    expect(Informes::margenes($ini, $fin)['ventas'])->toBe(['ingreso' => '28000.00', 'costo' => '12000.00', 'margen' => '16000.00', 'cantidad' => 2, 'sin_costo' => 1]);

    // Etapa 21.5: las ventas confirmadas ya quedaron asentadas (2 ventas, 1 costo y 2 cobros).
    expect(Asiento::where('tipo', 'automatico')->count())->toBeGreaterThanOrEqual(5)
        ->and(Contabilidad::sincronizar($this->admin)['creados'])->toBe(0)
        ->and(e19AsientosCuadran())->toBeTrue();
    $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
    $res = Contabilidad::resultado($hoy, $hoy);
    expect($res['ingresos_operativos'])->toBe('28000.00')->and($res['costos'])->toBe('12000.00')->and($res['resultado_bruto'])->toBe('16000.00');

    // Anular la venta revierte sus asientos al sincronizar.
    $this->actingAs($this->admin)->post(route('panel.ventas.anular', $v), ['motivo' => 'Error de carga en la venta', 'vuelve_al_stock' => true])->assertSessionHasNoErrors();
    Contabilidad::sincronizar($this->admin);
    expect(Asiento::where('origen_clave', "venta_anulada:{$v->id}")->exists())->toBeTrue()
        ->and(Contabilidad::resultado($hoy, $hoy)['ingresos_operativos'])->toBe('8000.00')
        ->and(e19AsientosCuadran())->toBeTrue();

    $this->actingAs($this->socio)->get(route('panel.finanzas.costos', ['q' => 'A13']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('Finanzas/Costos')->where('items.0.costo', '7000.00')->has('historial', 2));
});

test('asientos: partida doble, numerados, inmutables, reversión única y período cerrado', function () {
    $caja = Contabilidad::cuenta('caja_efectivo');
    $capital = Contabilidad::cuenta('capital');
    $mesPasado = now(CuentaCorriente::ZONA)->subMonthNoOverflow()->startOfMonth();

    $this->actingAs($this->admin)->post(route('panel.contabilidad.asientos.store'), [
        'fecha' => $mesPasado->format('Y-m-d'), 'descripcion' => 'Aporte inicial',
        'lineas' => [['cuenta_id' => $caja, 'debe' => '1000'], ['cuenta_id' => $capital, 'haber' => '900']],
    ])->assertSessionHasErrors('lineas');
    $this->actingAs($this->admin)->post(route('panel.contabilidad.asientos.store'), [
        'fecha' => $mesPasado->format('Y-m-d'), 'descripcion' => 'Aporte inicial',
        'lineas' => [['cuenta_id' => $caja, 'debe' => '1000'], ['cuenta_id' => $capital, 'haber' => '1000']],
    ])->assertSessionHasNoErrors();
    $a = Asiento::sole();
    expect($a->numero)->toBe(1)->and($a->tipo)->toBe('manual')->and($a->lineas)->toHaveCount(2);
    expect(fn () => $a->forceFill(['descripcion' => 'X'])->save())->toThrow(LogicException::class)
        ->and(fn () => $a->delete())->toThrow(LogicException::class)
        ->and(fn () => $a->lineas->first()->forceFill(['debe' => 5])->save())->toThrow(LogicException::class);

    // Una cuenta agrupadora no recibe asientos.
    $agrupadora = CuentaContable::where('imputable', false)->value('id');
    $this->actingAs($this->admin)->post(route('panel.contabilidad.asientos.store'), [
        'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'), 'descripcion' => 'Prueba agrupadora',
        'lineas' => [['cuenta_id' => $agrupadora, 'debe' => '10'], ['cuenta_id' => $capital, 'haber' => '10']],
    ])->assertSessionHasErrors();

    // No se cierra el mes en curso; el anterior sí.
    $this->actingAs($this->admin)->post(route('panel.contabilidad.cerrar'), ['periodo' => now(CuentaCorriente::ZONA)->format('Y-m')])->assertSessionHasErrors('periodo');
    $this->actingAs($this->admin)->post(route('panel.contabilidad.cerrar'), ['periodo' => $mesPasado->format('Y-m')])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('panel.contabilidad.asientos.store'), [
        'fecha' => $mesPasado->format('Y-m-d'), 'descripcion' => 'Fuera de término',
        'lineas' => [['cuenta_id' => $caja, 'debe' => '5'], ['cuenta_id' => $capital, 'haber' => '5']],
    ])->assertSessionHasErrors('fecha');

    // La reversión se fecha hoy (período abierto) y es única.
    $this->actingAs($this->admin)->post(route('panel.contabilidad.asientos.revertir', $a), ['motivo' => 'Importe equivocado'])->assertSessionHasNoErrors();
    $rev = Asiento::where('revierte_id', $a->id)->sole();
    expect($rev->numero)->toBe(2)->and($rev->tipo)->toBe('reversion')
        ->and(Dinero::normalizar((string) $rev->lineas->firstWhere('cuenta_id', $caja)->getRawOriginal('haber')))->toBe('1000.00');
    $this->actingAs($this->admin)->post(route('panel.contabilidad.asientos.revertir', $a), ['motivo' => 'Otra vez más'])->assertSessionHasErrors('motivo');
    $this->actingAs($this->admin)->post(route('panel.contabilidad.asientos.revertir', $rev), ['motivo' => 'Revertir la reversión'])->assertSessionHasErrors('motivo');

    // Reabrir exige un motivo largo.
    $this->actingAs($this->admin)->post(route('panel.contabilidad.reabrir'), ['periodo' => $mesPasado->format('Y-m'), 'motivo' => 'corto'])->assertSessionHasErrors('motivo');
    $this->actingAs($this->admin)->post(route('panel.contabilidad.reabrir'), ['periodo' => $mesPasado->format('Y-m'), 'motivo' => 'Falta cargar una factura del mes'])
        ->assertSessionHasNoErrors();
    expect(Contabilidad::periodoCerrado($mesPasado->format('Y-m')))->toBeFalse()
        ->and(e19AsientosCuadran())->toBeTrue()
        ->and(AsientoLinea::count())->toBe(4);

    $this->actingAs($this->socio)->get(route('panel.contabilidad', ['vista' => 'balance', 'desde' => $mesPasado->format('Y-m-d'), 'hasta' => now(CuentaCorriente::ZONA)->format('Y-m-d')]))
        ->assertOk()->assertInertia(fn (Assert $p) => $p->component('Finanzas/Contabilidad')->has('balance'));
    expect(e17Estado($this->socio, 'post', route('panel.contabilidad.asientos.revertir', $a), ['motivo' => 'Sin permiso']))->toBe(403);
});

test('operaciones en un período cerrado no se asientan al sincronizar', function () {
    $mesPasado = now(CuentaCorriente::ZONA)->subMonthNoOverflow()->startOfMonth()->addDays(3);
    $cat = GastoCategoria::firstOrFail();
    Tesoreria::gasto(['categoria_id' => $cat->id, 'descripcion' => 'Luz', 'importe' => '500', 'medio' => 'transferencia', 'fecha' => $mesPasado->format('Y-m-d\TH:i')], null, $this->admin);
    Contabilidad::cerrarPeriodo($mesPasado->format('Y-m'), $this->admin); // sincroniza antes de cerrar
    expect(Asiento::count())->toBe(1);
    // Un gasto cargado después con fecha del mes cerrado queda pendiente (no se asienta).
    Tesoreria::gasto(['categoria_id' => $cat->id, 'descripcion' => 'Agua', 'importe' => '300', 'medio' => 'transferencia', 'fecha' => $mesPasado->format('Y-m-d\TH:i')], null, $this->admin);
    expect(Contabilidad::sincronizar($this->admin))->toBe(['creados' => 0, 'en_periodo_cerrado' => 1])
        ->and(Contabilidad::pendientesDeSincronizar())->toBe(1);
});

test('proveedores: deuda y vencido calculados; el pago sale de la caja; la reversión lo devuelve; la compra registra costos', function () {
    $p = Proveedor::create(['nombre' => 'Repuestos Sur', 'activo' => true]);
    $art = e19Articulo('A13', 10000);
    Tesoreria::ingreso(['importe' => '9000', 'medio' => 'efectivo', 'concepto' => 'Fondo de caja'], $this->admin);
    $ayer = now(CuentaCorriente::ZONA)->subDay()->format('Y-m-d');
    $this->actingAs($this->admin)->post(route('panel.finanzas.proveedores.store', $p), [
        'tipo' => 'compra', 'importe' => '10000', 'vencimiento' => $ayer, 'comprobante_tipo' => 'factura', 'comprobante_numero' => 'B-12',
        'lineas' => [['tipo' => 'articulo', 'id' => $art->id, 'descripcion' => 'Módulo A13', 'cantidad' => 2, 'costo_unitario' => '5000']],
    ])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('panel.finanzas.proveedores.store', $p), ['tipo' => 'pago', 'importe' => '4000'])->assertSessionHasErrors('medio');
    $this->actingAs($this->admin)->post(route('panel.finanzas.proveedores.store', $p), ['tipo' => 'pago', 'importe' => '4000', 'medio' => 'efectivo'])
        ->assertSessionHasNoErrors();

    expect(Tesoreria::saldoProveedor($p->id))->toBe(['deuda' => '6000.00', 'vencido' => '6000.00', 'compras' => '10000.00', 'pagos' => '4000.00'])
        ->and(e19Saldos()['efectivo'])->toBe('5000.00')
        ->and(CajaMovimiento::where('tipo', 'pago_proveedor')->count())->toBe(1)
        ->and(Costos::actual('articulo', $art->id))->toBe('5000.00')
        ->and(CostoHistorial::where('origen', 'compra')->count())->toBe(1)
        ->and($art->fresh()->stock)->toBe(10) // la compra no toca stock ni precio
        ->and($art->fresh()->getRawOriginal('precio_venta'))->toBe($art->getRawOriginal('precio_venta'));

    $pago = ProveedorMovimiento::where('tipo', 'pago')->sole();
    expect(e17Estado($this->socio, 'post', route('panel.finanzas.proveedores.revertir', $pago), ['motivo' => 'No corresponde']))->toBe(403);
    $this->actingAs($this->admin)->post(route('panel.finanzas.proveedores.revertir', $pago), ['motivo' => 'Pago duplicado'])->assertSessionHasNoErrors();
    expect(Tesoreria::saldoProveedor($p->id)['deuda'])->toBe('10000.00')->and(e19Saldos()['efectivo'])->toBe('9000.00');
    $this->actingAs($this->admin)->post(route('panel.finanzas.proveedores.revertir', $pago), ['motivo' => 'Otra vez más'])->assertSessionHasErrors('motivo');
    expect(fn () => $pago->delete())->toThrow(LogicException::class);

    Contabilidad::sincronizar($this->admin);
    expect(Asiento::where('origen_clave', 'like', 'proveedor:%')->count())->toBe(1) // la compra
        ->and(e19AsientosCuadran())->toBeTrue();
    $this->actingAs($this->socio)->get(route('panel.finanzas.proveedores.show', $p))->assertOk()
        ->assertInertia(fn (Assert $x) => $x->component('Finanzas/ProveedorCuenta')->where('proveedor.deuda', '10000.00')->has('movimientos.data', 3));
    $this->actingAs($this->socio)->get(route('panel.finanzas.proveedores', ['solo' => 'deuda']))->assertOk()
        ->assertInertia(fn (Assert $x) => $x->where('totales.deuda', '10000.00')->where('totales.vencido', '10000.00'));
});

test('informes: resultado separado del flujo; la venta a cuenta es resultado sin flujo', function () {
    $a = e19Articulo('A13', 10000);
    Costos::registrar('articulo', $a->id, '4000', $this->admin);
    [$cliente] = e17Base();
    $this->actingAs($this->admin)->post(route('panel.ventas.store'), [
        'cliente_id' => $cliente->id, 'lineas' => [['tipo' => 'articulo', 'id' => $a->id, 'cantidad' => 1]], 'pagos' => [], 'descuento' => '0',
    ])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('panel.finanzas.caja.store'), ['tipo' => 'ingreso', 'importe' => '500', 'medio' => 'efectivo', 'concepto' => 'Venta de cartón'])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->socio)->get(route('panel.finanzas.informes'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Finanzas/Informes')
        ->where('informe.resultado.ingresos_operativos', '10000.00')
        ->where('informe.resultado.costos', '4000.00')
        ->where('informe.resultado.otros_ingresos', '500.00')
        ->where('informe.resultado.resultado_neto', '6500.00')
        ->where('informe.flujo.entradas', '500.00') // la venta a cuenta no movió dinero
        ->where('informe.deudas.clientes_deben', '10000.00')
        ->where('informe.margenes.ventas.margen', '6000.00')
        ->has('evolucion', 12)
        ->where('sin_sincronizar', 0));
    // Abrir el informe generó los asientos automáticos (idempotente).
    expect(Contabilidad::sincronizar($this->admin)['creados'])->toBe(0)->and(e19AsientosCuadran())->toBeTrue();
    // El técnico no recibe informes financieros.
    expect(e17Estado($this->tecnico, 'get', route('panel.finanzas.informes')))->toBe(403);
});

test('costos de una reparación: se asignan y se revierten; solo con permiso de costos', function () {
    $o = e17Orden($this->admin);
    expect(e17Estado($this->vendedor, 'post', route('panel.ordenes.costos.store', $o), ['tipo' => 'insumo', 'descripcion' => 'Adhesivo', 'importe' => '1500']))->toBe(403);
    $this->actingAs($this->admin)->post(route('panel.ordenes.costos.store', $o), ['tipo' => 'insumo', 'descripcion' => 'Adhesivo B7000', 'importe' => '1500'])
        ->assertSessionHasNoErrors();
    expect(Costos::margenOrden($o->id)['costo'])->toBe('1500.00');
    $c = OrdenCosto::sole();
    $this->actingAs($this->admin)->post(route('panel.ordenes.costos.revertir', $c))->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('panel.ordenes.costos.revertir', $c))->assertSessionHasErrors('costo');
    expect(Costos::margenOrden($o->id)['costo'])->toBe('0.00')->and(OrdenCosto::count())->toBe(2);

    // La ficha muestra los costos solo a quien tiene el permiso.
    $this->actingAs($this->admin)->get(route('panel.ordenes.show', $o))->assertInertia(fn (Assert $p) => $p->has('orden.costos.lineas', 2));
    auth()->forgetGuards();
    $this->actingAs($this->vendedor)->get(route('panel.ordenes.show', $o))->assertInertia(fn (Assert $p) => $p->where('orden.costos', null));
});

test('una entrega sin cargo no queda pendiente de asiento (no se resincroniza en cada visita)', function () {
    $o = e17Orden($this->admin);
    DB::table('orden_entregas')->insert([
        'orden_id' => $o->id, 'fecha' => now(), 'entregado_por' => $this->admin->id, 'retirado_por' => 'Laura', 'estado_final' => 'Sin reparación',
        'importe_final' => 0, 'importe_pagado' => 0, 'saldo_pendiente' => 0, 'conformidad' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(Contabilidad::sincronizar($this->admin)['creados'])->toBe(0)
        ->and(Contabilidad::pendientesDeSincronizar())->toBe(0);
});

test('Dinero::desdeEntrada normaliza importes y devuelve null ante valores no escalares', function () {
    expect(Dinero::desdeEntrada('20000,5'))->toBe('20000.50')
        ->and(Dinero::desdeEntrada(20000))->toBe('20000.00')
        ->and(Dinero::desdeEntrada(null))->toBeNull()
        ->and(Dinero::desdeEntrada('abc'))->toBeNull()
        ->and(Dinero::desdeEntrada(['20000']))->toBeNull();
});
