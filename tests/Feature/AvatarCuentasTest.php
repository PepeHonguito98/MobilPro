<?php

/**
 * Cuenta financiera de cada cobro (ventas y órdenes, también con pago dividido) y MODO AVATAR sobre
 * las cuentas: eliminar sin uso, cambiar tipo y medio, desactivar con saldo y mover un cobro de cuenta.
 */

use App\Models\ArticuloInventario;
use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\EntidadFinanciera;
use App\Models\Socio;
use App\Models\User;
use App\Models\Venta;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Cierres;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco Prueba', 'tipo' => 'banco'], $this->admin);
    $this->billetera = Cuentas::crearCuenta(['nombre' => 'Billetera Prueba', 'tipo' => 'billetera'], $this->admin);
    $this->caja = Cuentas::crearCuenta(['nombre' => 'Caja del local', 'tipo' => 'efectivo'], $this->admin);
    Cuentas::asignarMedio('transferencia', $this->banco->id, $this->admin);
    $this->articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'A10', 'precio_venta' => 10000, 'stock' => 5, 'activo' => true, 'calidad' => 'INCELL']);
    $this->cliente = Cliente::create(['nombre' => 'Mario', 'apellido' => 'Díaz']);
});

function acComo(?User $u = null): mixed
{
    auth()->forgetGuards();

    return test()->actingAs(($u ?? test()->admin)->fresh());
}

function acAvatar(User $u, bool $si = true): void
{
    $u->forceFill(['preferencias' => array_merge((array) $u->preferencias, ['avatar' => $si])])->save();
}

/** Vende el artículo por $10.000 con los pagos indicados. */
function acVender(array $pagos, ?int $clienteId = null)
{
    return acComo()->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => test()->articulo->id, 'cantidad' => 1, 'precio' => null]],
        'pagos' => $pagos, 'descuento' => '0', 'cliente_id' => $clienteId,
    ]);
}

/** Cuenta de cada movimiento de caja de cobro, en orden. */
function acCuentasCobros(string $tipo): array
{
    return CajaMovimiento::query()->where('tipo', $tipo)->orderBy('id')->get()
        ->map(fn ($m) => [$m->medio, $m->getAttributes()['cuenta_financiera_id'] ?? null, Dinero::normalizar((string) $m->getRawOriginal('importe'))])->all();
}

// ------------------------------------------------------------------ Cuenta de cada cobro

test('la venta y la orden ofrecen las cuentas activas, con la del medio por defecto marcada y sin saldos', function () {
    acComo()->get(route('panel.ventas.create'))->assertOk()
        ->assertInertia(fn ($p) => $p->has('cuentas_cobro', 3)
            ->where('cuentas_cobro', fn ($c) => collect($c)->firstWhere('id', $this->banco->id)['por_defecto'] === true
                && collect($c)->every(fn ($x) => ! array_key_exists('saldo', $x))));
});

test('una venta con pago dividido registra cada parte en la cuenta elegida o en la del medio por defecto', function () {
    acVender([
        ['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '6000', 'cuenta_financiera_id' => $this->billetera->id],
        ['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '3000'],
        ['medio' => 'efectivo', 'importe' => '1000'],
    ])->assertSessionHasNoErrors();

    expect(acCuentasCobros('cobro_venta'))->toBe([
        ['transferencia', $this->billetera->id, '6000.00'],
        ['transferencia', $this->banco->id, '3000.00'],
        // Efectivo no tiene cuenta por defecto: va a la cuenta del sistema «Efectivo desconocido».
        ['efectivo', CuentaDesconocida::id('efectivo'), '1000.00'],
    ]);
});

test('una cuenta de otro medio o desactivada se rechaza y la venta no se registra', function () {
    acVender([['medio' => 'efectivo', 'importe' => '10000', 'cuenta_financiera_id' => $this->banco->id]])->assertSessionHasErrors('cuenta_financiera_id');
    Cuentas::actualizarCuenta($this->billetera, ['nombre' => 'Billetera Prueba', 'activa' => false], $this->admin);
    acVender([['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '10000', 'cuenta_financiera_id' => $this->billetera->id]])->assertSessionHasErrors('cuenta_financiera_id');

    expect(Venta::count())->toBe(0)->and(CajaMovimiento::count())->toBe(0)->and($this->articulo->fresh()->stock)->toBe(5);
});

test('lo que queda a cuenta del cliente conserva la cuenta elegida', function () {
    acVender([['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '12000', 'cuenta_financiera_id' => $this->billetera->id]], $this->cliente->id)
        ->assertSessionHasErrors();
    acComo()->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $this->articulo->id, 'cantidad' => 1, 'precio' => null]], 'descuento' => '0',
        'cliente_id' => $this->cliente->id, 'excedente' => 'a_cuenta',
        'pagos' => [['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '12000', 'cuenta_financiera_id' => $this->billetera->id]],
    ])->assertSessionHasNoErrors();

    expect(acCuentasCobros('cobro_venta'))->toBe([['transferencia', $this->billetera->id, '10000.00']])
        ->and(acCuentasCobros('cobro_cuenta'))->toBe([['transferencia', $this->billetera->id, '2000.00']]);
});

test('un pago de orden dividido en dos cuentas registra cada parte en la suya', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');

    acComo()->post(route('panel.ordenes.pagos', $o), ['pagos' => [
        ['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '20000', 'cuenta_financiera_id' => (string) $this->billetera->id],
        ['medio' => 'efectivo', 'importe' => '10000', 'cuenta_financiera_id' => (string) $this->caja->id],
    ]])->assertSessionHasNoErrors();

    expect(acCuentasCobros('cobro_orden'))->toBe([
        ['transferencia', $this->billetera->id, '20000.00'],
        ['efectivo', $this->caja->id, '10000.00'],
    ]);
});

test('la entrega de una orden registra el cobro en la cuenta elegida', function () {
    $o = e17Orden($this->admin);
    e17CotizarYAprobar($o, $this->admin, '30000');
    $o->forceFill(['estado' => 'listo_para_retirar'])->save();

    acComo()->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'conformidad' => true, 'pagos' => [
        ['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '30000', 'cuenta_financiera_id' => $this->billetera->id],
    ]])->assertSessionHasNoErrors();

    expect($o->fresh()->estado)->toBe('entregado')
        ->and(acCuentasCobros('cobro_orden'))->toBe([['transferencia', $this->billetera->id, '30000.00']]);
});

// ------------------------------------------------------------------ MODO AVATAR sobre cuentas

test('elimina una cuenta sin uso junto con su cuenta contable y queda en el historial', function () {
    acAvatar($this->admin);
    $contable = $this->banco->cuenta_contable_id;

    acComo()->delete(route('panel.avatar.cuentas.eliminar', $this->billetera), ['motivo' => 'Creada por error', 'confirmacion' => 'otro nombre'])
        ->assertSessionHasErrors('confirmacion');
    acComo()->delete(route('panel.avatar.cuentas.eliminar', $this->banco), ['motivo' => 'Creada por error', 'confirmacion' => 'Banco Prueba'])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(CuentaFinanciera::find($this->banco->id))->toBeNull()
        ->and(DB::table('medio_cuenta')->where('medio', 'transferencia')->exists())->toBeFalse()
        ->and(CuentaContable::find($contable))->toBeNull()
        ->and(CuentaFinanciera::find($this->billetera->id))->not->toBeNull()
        ->and(AvatarIntervencion::query()->where('operacion', 'cuenta_eliminar')->where('modulo_id', $this->banco->id)->exists())->toBeTrue();
});

test('una cuenta con movimientos cambia de tipo pero no de medio', function () {
    acAvatar($this->admin);
    acVender([['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '10000']])->assertSessionHasNoErrors();

    acComo()->put(route('panel.avatar.cuentas.tipo', $this->banco), ['motivo' => 'Corrijo el medio', 'tipo' => 'banco', 'medio' => 'tarjeta'])
        ->assertSessionHasErrors('medio');
    acComo()->put(route('panel.avatar.cuentas.tipo', $this->banco), ['motivo' => 'Corrijo el tipo', 'tipo' => 'billetera', 'medio' => 'transferencia'])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(CuentaFinanciera::find($this->banco->id)->only(['tipo', 'medio']))->toBe(['tipo' => 'billetera', 'medio' => 'transferencia'])
        ->and(Cuentas::saldo($this->banco->id))->toBe('10000.00');
});

test('eliminar una cuenta con uso pasa sus movimientos y asientos a la cuenta destino, sin cambiar importes', function () {
    acAvatar($this->admin);
    acVender([['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '10000']])->assertSessionHasNoErrors();
    Contabilidad::sincronizar($this->admin);
    $contable = $this->banco->cuenta_contable_id;
    $lineas = DB::table('asiento_lineas')->where('cuenta_id', $contable)->count();
    $totalAsientos = DB::table('asiento_lineas')->selectRaw('SUM(debe) d, SUM(haber) h')->first();
    expect($lineas)->toBeGreaterThan(0);

    // Destino de otro medio: no.
    acComo()->delete(route('panel.avatar.cuentas.eliminar', $this->banco), ['motivo' => 'Cierro el banco', 'confirmacion' => 'Banco Prueba', 'destino_id' => $this->caja->id])
        ->assertSessionHasErrors('destino_id');
    acComo()->delete(route('panel.avatar.cuentas.eliminar', $this->banco), ['motivo' => 'Cierro el banco', 'confirmacion' => 'Banco Prueba', 'destino_id' => $this->billetera->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(CuentaFinanciera::find($this->banco->id))->toBeNull()
        ->and(CuentaContable::find($contable))->toBeNull()
        ->and(Cuentas::saldo($this->billetera->id))->toBe('10000.00')
        ->and(DB::table('asiento_lineas')->where('cuenta_id', $this->billetera->cuenta_contable_id)->count())->toBe($lineas)
        ->and(DB::table('asiento_lineas')->selectRaw('SUM(debe) d, SUM(haber) h')->first())->toEqual($totalAsientos)
        ->and(AvatarIntervencion::query()->where('operacion', 'cuenta_eliminar')->sole()->nuevo['texto'])->toContain('Billetera Prueba');
});

test('sin destino, los movimientos quedan sin asignar; con acreditaciones o cierres hay que elegir destino', function () {
    acAvatar($this->admin);
    acVender([['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '10000']])->assertSessionHasNoErrors();
    Cierres::registrar($this->billetera, '0.00', 'prueba', false, $this->admin);

    acComo()->delete(route('panel.avatar.cuentas.eliminar', $this->billetera), ['motivo' => 'Ya no se usa', 'confirmacion' => 'Billetera Prueba'])
        ->assertSessionHasErrors('destino_id');
    acComo()->delete(route('panel.avatar.cuentas.eliminar', $this->banco), ['motivo' => 'Ya no se usa', 'confirmacion' => 'Banco Prueba'])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(CajaMovimiento::query()->where('tipo', 'cobro_venta')->sole()->cuenta_financiera_id)->toBeNull()
        ->and(CuentaFinanciera::find($this->billetera->id))->not->toBeNull();
});

test('la venta y la entrega reciben alias, CBU y titular de cada cuenta para mostrar a dónde transferir', function () {
    acComo()->put(route('panel.finanzas.cuentas.update', $this->billetera), ['nombre' => 'Billetera Prueba', 'alias' => 'mi.alias.mp',
        'cbu' => '0000003100098765432109', 'titular' => '  Pablo Mansilla  '])->assertSessionHasNoErrors();
    $esperado = fn ($c) => collect($c)->firstWhere('id', $this->billetera->id) === ['id' => $this->billetera->id, 'nombre' => 'Billetera Prueba',
        'medio' => 'transferencia', 'por_defecto' => false, 'sistema' => false, 'alias' => 'mi.alias.mp', 'cbu' => '0000003100098765432109', 'titular' => 'Pablo Mansilla'];

    acComo()->get(route('panel.ventas.create'))->assertOk()->assertInertia(fn ($p) => $p->where('cuentas_cobro', $esperado));
    $o = e17Orden($this->admin);
    acComo()->get(route('panel.ordenes.show', $o))->assertOk()->assertInertia(fn ($p) => $p->where('opciones.cuentas_cobro', $esperado));
});

test('las cuentas guardan alias y CBU limpios; activar o desactivar no los borra', function () {
    acComo()->put(route('panel.finanzas.cuentas.update', $this->billetera), ['nombre' => 'Billetera Prueba', 'alias' => 'mi.alias.mp', 'cbu' => '0000003 1000 9876543210 99'])
        ->assertSessionHasErrors('cbu');
    acComo()->put(route('panel.finanzas.cuentas.update', $this->billetera), ['nombre' => 'Billetera Prueba', 'alias' => 'no', 'cbu' => '0000003100098765432199'])
        ->assertSessionHasErrors('alias');
    acComo()->put(route('panel.finanzas.cuentas.update', $this->billetera), ['nombre' => 'Billetera Prueba', 'alias' => 'mi.alias.mp', 'cbu' => '0000003 100 0987654321 09'])
        ->assertSessionHasNoErrors();
    acComo()->put(route('panel.finanzas.cuentas.update', $this->billetera), ['nombre' => 'Billetera Prueba', 'activa' => false])->assertSessionHasNoErrors();

    expect($this->billetera->fresh()->only(['alias', 'cbu', 'activa']))->toBe(['alias' => 'mi.alias.mp', 'cbu' => '0000003100098765432109', 'activa' => false]);
    acComo()->post(route('panel.finanzas.cuentas.store'), ['nombre' => 'Banco Nación', 'tipo' => 'banco', 'alias' => 'casa.celulares', 'cbu' => '0110000000000000000001'])
        ->assertSessionHasNoErrors();
    expect(CuentaFinanciera::query()->where('nombre', 'Banco Nación')->sole()->only(['alias', 'cbu']))->toBe(['alias' => 'casa.celulares', 'cbu' => '0110000000000000000001']);
});

test('cambia tipo y medio de una cuenta sin uso y deja de ser la por defecto del medio anterior', function () {
    acAvatar($this->admin);
    acComo()->put(route('panel.avatar.cuentas.tipo', $this->banco), ['motivo' => 'Era el posnet', 'tipo' => 'procesador', 'medio' => 'tarjeta'])
        ->assertSessionHasNoErrors();

    expect($this->banco->fresh()->only(['tipo', 'medio']))->toBe(['tipo' => 'procesador', 'medio' => 'tarjeta'])
        ->and(DB::table('medio_cuenta')->where('medio', 'transferencia')->exists())->toBeFalse()
        ->and(AvatarIntervencion::query()->where('operacion', 'cuenta_tipo')->exists())->toBeTrue();
});

test('desactiva una cuenta con saldo, que sigue con su saldo', function () {
    acAvatar($this->admin);
    acVender([['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '10000']])->assertSessionHasNoErrors();
    expect(fn () => Cuentas::actualizarCuenta($this->banco, ['nombre' => 'Banco Prueba', 'activa' => false], $this->admin))
        ->toThrow(ValidationException::class);

    acComo()->post(route('panel.avatar.cuentas.desactivar', $this->banco), ['motivo' => 'Se cerró la cuenta'])->assertSessionHasNoErrors();

    expect($this->banco->fresh()->activa)->toBeFalse()
        ->and(Cuentas::saldo($this->banco->id))->toBe('10000.00')
        ->and(AvatarIntervencion::query()->where('operacion', 'cuenta_desactivar')->sole()->anterior['texto'])->toContain('10.000');
});

test('mueve un cobro a otra cuenta: revierte y registra uno igual, sin tocar la cuenta corriente', function () {
    acAvatar($this->admin);
    acVender([['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '10000']], $this->cliente->id)->assertSessionHasNoErrors();
    $cobro = CajaMovimiento::query()->where('tipo', 'cobro_venta')->sole();
    $cuentaCorriente = ClienteMovimiento::query()->orderBy('id')->get(['id', 'tipo', 'importe'])->toArray();

    acComo()->post(route('panel.avatar.caja.mover', $cobro), ['motivo' => 'Entró a la billetera', 'cuenta_financiera_id' => $this->caja->id])
        ->assertSessionHasErrors('cuenta_financiera_id');
    acComo()->post(route('panel.avatar.caja.mover', $cobro), ['motivo' => 'Entró a la billetera', 'cuenta_financiera_id' => $this->billetera->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    $nuevo = CajaMovimiento::query()->where('tipo', 'cobro_venta')->whereDoesntHave('reversion')->sole();
    expect($cobro->fresh()->reversion()->exists())->toBeTrue()
        ->and($nuevo->cuenta_financiera_id)->toBe($this->billetera->id)
        ->and($nuevo->cliente_movimiento_id)->toBe($cobro->cliente_movimiento_id)
        ->and(Cuentas::saldo($this->banco->id))->toBe('0.00')
        ->and(Cuentas::saldo($this->billetera->id))->toBe('10000.00')
        ->and(ClienteMovimiento::query()->orderBy('id')->get(['id', 'tipo', 'importe'])->toArray())->toBe($cuentaCorriente)
        ->and(AvatarIntervencion::query()->where('operacion', 'caja_cuenta')->where('modulo_id', $cobro->id)->exists())->toBeTrue();

    // Anular la venta revierte el movimiento nuevo (el vigente), no el ya revertido.
    $venta = Venta::sole();
    acComo()->post(route('panel.ventas.anular', $venta), ['motivo' => 'Error de carga', 'vuelve_al_stock' => true])->assertRedirect()->assertSessionHasNoErrors();
    expect($nuevo->fresh()->reversion()->exists())->toBeTrue()
        ->and(Cuentas::saldo($this->billetera->id))->toBe('0.00');
});

test('una venta sin cliente movida de cuenta dos veces se anula revirtiendo el último movimiento', function () {
    acAvatar($this->admin);
    acVender([['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '10000']])->assertSessionHasNoErrors();
    $primero = CajaMovimiento::query()->where('tipo', 'cobro_venta')->sole();
    acComo()->post(route('panel.avatar.caja.mover', $primero), ['motivo' => 'Entró a la billetera', 'cuenta_financiera_id' => $this->billetera->id])
        ->assertRedirect()->assertSessionHasNoErrors();
    $segundo = CajaMovimiento::query()->where('tipo', 'cobro_venta')->whereDoesntHave('reversion')->sole();
    acComo()->post(route('panel.avatar.caja.mover', $segundo), ['motivo' => 'Era el banco nomás', 'cuenta_financiera_id' => $this->banco->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    acComo()->post(route('panel.ventas.anular', Venta::sole()), ['motivo' => 'Error de carga', 'vuelve_al_stock' => true])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(CajaMovimiento::query()->where('tipo', 'cobro_venta')->whereDoesntHave('reversion')->count())->toBe(0)
        ->and(Cuentas::saldo($this->banco->id))->toBe('0.00')
        ->and(Cuentas::saldo($this->billetera->id))->toBe('0.00');
});

test('solo se mueven cobros y devoluciones vigentes', function () {
    acAvatar($this->admin);
    $ingreso = Tesoreria::ingreso(['importe' => '500', 'medio' => 'transferencia', 'concepto' => 'Ingreso', 'observaciones' => 'prueba'], $this->admin);

    acComo()->post(route('panel.avatar.caja.mover', $ingreso), ['motivo' => 'Otra cuenta', 'cuenta_financiera_id' => $this->billetera->id])
        ->assertSessionHasErrors('cuenta_financiera_id');
});

test('sin el interruptor o con otro rol, las acciones sobre cuentas responden 403', function (?string $rol) {
    $u = $rol === null ? $this->admin : e17Usuario($rol);
    acAvatar($u, $rol !== null);
    acVender([['medio' => 'transferencia', 'llegada' => 'llego', 'importe' => '10000']])->assertSessionHasNoErrors();
    $cobro = CajaMovimiento::query()->where('tipo', 'cobro_venta')->sole();
    $m = ['motivo' => 'Intento sin permiso', 'confirmacion' => 'Billetera Prueba', 'tipo' => 'procesador', 'medio' => 'tarjeta', 'cuenta_financiera_id' => $this->billetera->id];

    acComo($u)->delete(route('panel.avatar.cuentas.eliminar', $this->billetera), $m)->assertForbidden();
    acComo($u)->put(route('panel.avatar.cuentas.tipo', $this->billetera), $m)->assertForbidden();
    acComo($u)->post(route('panel.avatar.cuentas.desactivar', $this->banco), $m)->assertForbidden();
    acComo($u)->post(route('panel.avatar.caja.mover', $cobro), $m)->assertForbidden();

    expect(CuentaFinanciera::count())->toBe(3)->and($this->banco->fresh()->activa)->toBeTrue()
        ->and($cobro->fresh()->reversion()->exists())->toBeFalse();
})->with([null, 'socio', 'vendedor', 'tecnico', 'asistente']);

test('las entidades y los socios se editan: nombre, tipo y activa', function () {
    $entidad = EntidadFinanciera::query()->create(['nombre' => 'Galicia', 'tipo' => 'banco', 'activa' => true]);
    $socio = Socio::query()->create(['nombre' => 'Socio Uno', 'activo' => true]);

    acComo()->put(route('panel.finanzas.entidades.update', $entidad), ['nombre' => 'Banco Galicia', 'tipo' => 'billetera', 'activa' => false])
        ->assertRedirect()->assertSessionHasNoErrors();
    acComo()->put(route('panel.finanzas.socios.update', $socio), ['nombre' => 'Socio Principal', 'activo' => false])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($entidad->fresh()->only(['nombre', 'tipo', 'activa']))->toBe(['nombre' => 'Banco Galicia', 'tipo' => 'billetera', 'activa' => false])
        ->and($socio->fresh()->only(['nombre', 'activo']))->toBe(['nombre' => 'Socio Principal', 'activo' => false]);
});
