<?php

/**
 * Pedido del propietario (diciembre de 2026): apartar la plata de los módulos moviendo dinero, lo que un socio pone de su
 * bolsillo, sueldos y horas del personal, corrección de costo al entregar y pausa solo con técnico.
 */

use App\Models\ArticuloInventario;
use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\CostoLaboral;
use App\Models\OrdenPausa;
use App\Models\OrdenReparacion;
use App\Models\OrdenRepuesto;
use App\Models\Personal;
use App\Models\PersonalHora;
use App\Models\User;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\PersonalHoras;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\JornadaLaboral;
use App\Support\Tesoreria\Bolsillo;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Socios;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-16 11:00:00', CuentaCorriente::ZONA)->utc());
    $this->sinRolImplicito();
    ModoAvatar::olvidar();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
    $this->socio = e17Usuario('socio', ['name' => 'Ana']);
    $this->vendedor = e17Usuario('vendedor', ['name' => 'Vendedora Uno']);
    $this->tecnico = e17Usuario('tecnico', ['name' => 'Técnico Uno']);
    $this->banco = Cuentas::crearCuenta(['nombre' => 'Banco', 'tipo' => 'banco'], $this->admin);
    $this->fondo = Cuentas::crearCuenta(['nombre' => 'Fondo de módulos', 'tipo' => 'billetera'], $this->admin);
    $this->beto = Socios::crear('Programador', $this->admin);
    $this->ana = Socios::crear('Ana', $this->admin);
});

afterEach(function () {
    Carbon::setTestNow();
    PersonalHoras::olvidar();
});

function phComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

/** Módulo usado en una orden tomada. */
function phModulo(int $precio = 25000): OrdenRepuesto
{
    $o = e17Orden(test()->vendedor);
    phComo(test()->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    $a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => "A{$precio}", 'precio_venta' => $precio, 'stock' => 5, 'activo' => true]);
    phComo(test()->admin)->post(route('panel.ordenes.repuestos.store', $o), ['articulo_inventario_id' => $a->id, 'cantidad' => 1])->assertSessionHasNoErrors();

    return $o->repuestos()->sole();
}

function phApartar(array $ids, array $plata): mixed
{
    return phComo(test()->socio)->post(route('panel.modulos.apartar'), ['ids' => $ids, 'cuenta_destino_id' => test()->fondo->id] + $plata);
}

function phDeshacer(int $id): mixed
{
    return phComo(test()->socio)->post(route('panel.modulos.deshacer'), ['ids' => [$id], 'situacion' => 'apartado']);
}

function phPersona(array $datos = []): Personal
{
    phComo(test()->socio)->post(route('panel.finanzas.nomina.persona'), $datos + ['nombre' => 'Empleado Uno', 'tipo' => 'empleado', 'precio_hora' => '1000'])->assertSessionHasNoErrors();

    return Personal::query()->latest('id')->firstOrFail();
}

function phHoras(Personal $p, string $fecha = '2026-12-15', string $horas = '8'): PersonalHora
{
    phComo(test()->socio)->post(route('panel.finanzas.nomina.horas.store'), ['personal_id' => $p->id, 'fecha' => $fecha, 'horas' => $horas])->assertSessionHasNoErrors();

    return PersonalHora::query()->latest('id')->firstOrFail();
}

function phPagar(array $horas, array $plata): mixed
{
    return phComo(test()->socio)->post(route('panel.finanzas.nomina.horas.pagar'), ['ids' => array_map(fn ($h) => $h->id, $horas)] + $plata);
}

function phAvatar(): void
{
    test()->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    ModoAvatar::olvidar();
}

/** Saldo en el mayor de una cuenta contable por su clave (debe − haber). */
function phMayor(string $clave): string
{
    Contabilidad::sincronizar();
    $s = DB::table('asiento_lineas')->where('cuenta_id', Contabilidad::cuenta($clave))->selectRaw('COALESCE(SUM(debe - haber), 0) AS s')->value('s');

    return Dinero::normalizar((string) $s);
}

function phConsistente(): void
{
    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        $r = Invariantes::$control();
        expect($r['estado'])->toBe('ok', $control.': '.implode(' | ', $r['ejemplos']));
    }
}

// ------------------------------------------------------------------ Apartar la plata de los módulos

test('apartar desde una cuenta pasa la plata a la otra; deshacer uno de varios devuelve solo lo suyo', function () {
    $a = phModulo(25000);
    $b = phModulo(40000);
    phApartar([$a->id, $b->id], ['origen' => 'cuenta', 'cuenta_origen_id' => $this->banco->id])->assertSessionHasNoErrors();
    expect(Cuentas::saldo($this->banco->id))->toBe('-65000.00')->and(Cuentas::saldo($this->fondo->id))->toBe('65000.00');

    // El movimiento no se anula suelto desde Caja: quedaría el módulo apartado sin su plata.
    phComo($this->admin)->post(route('panel.finanzas.caja.anular', CajaMovimiento::query()->where('tipo', 'transferencia')->firstOrFail()), ['motivo' => 'Prueba de anulación'])->assertSessionHasErrors('motivo');

    phDeshacer($a->id)->assertSessionHasNoErrors();
    expect(Cuentas::saldo($this->banco->id))->toBe('-40000.00')->and(Cuentas::saldo($this->fondo->id))->toBe('40000.00')
        ->and($a->fresh()->apartado_at)->toBeNull()->and($b->fresh()->apartado_at)->not->toBeNull();
    phConsistente();
});

test('apartar de mi bolsillo como aporte suma a Capital; a devolver queda como deuda con el socio', function () {
    phApartar([phModulo(25000)->id], ['origen' => 'bolsillo', 'socio_id' => $this->ana->id, 'modo' => 'aporte'])->assertSessionHasNoErrors();
    expect(phMayor('capital'))->toBe('-25000.00')->and(Bolsillo::deudas())->toBe([]);

    $r = phModulo(40000);
    phApartar([$r->id], ['origen' => 'bolsillo', 'socio_id' => $this->ana->id, 'modo' => 'devolver'])->assertSessionHasNoErrors();
    expect(Cuentas::saldo($this->fondo->id))->toBe('65000.00')->and(phMayor('deudas_socios'))->toBe('-40000.00')->and(Bolsillo::deudas())->toBe([$this->ana->id => '40000.00']);

    phDeshacer($r->id)->assertSessionHasNoErrors();
    expect(Cuentas::saldo($this->fondo->id))->toBe('25000.00')->and(phMayor('deudas_socios'))->toBe('0.00')->and(Bolsillo::deudas())->toBe([]);
    phConsistente();
});

test('apartar pide cuentas y socio válidos, y si falla no marca nada', function (array $plata, string $campo) {
    $r = phModulo();
    phApartar([$r->id], array_map(fn ($v) => $v instanceof Closure ? $v() : $v, $plata))->assertSessionHasErrors($campo);
    expect($r->fresh()->apartado_at)->toBeNull()->and(CajaMovimiento::count())->toBe(0);
})->with([
    'sin cuenta de origen' => [['origen' => 'cuenta'], 'cuenta_origen_id'],
    'sin socio' => [['origen' => 'bolsillo', 'modo' => 'aporte'], 'socio_id'],
    'sin decir cómo queda' => [['origen' => 'bolsillo', 'socio_id' => fn () => test()->ana->id], 'modo'],
    'la misma cuenta' => [['origen' => 'cuenta', 'cuenta_origen_id' => fn () => test()->fondo->id], 'cuenta_destino_id'],
]);

// ------------------------------------------------------------------ Devolver a un socio

test('devolver a un socio no supera lo que se le debe, lo hace solo el Programador y bloquea deshacer lo ya devuelto', function () {
    $r = phModulo(40000);
    phApartar([$r->id], ['origen' => 'bolsillo', 'socio_id' => $this->ana->id, 'modo' => 'devolver'])->assertSessionHasNoErrors();
    $devolver = fn (User $u, string $importe) => phComo($u)->post(route('panel.finanzas.socios.devolver'), ['socio_id' => $this->ana->id, 'cuenta_financiera_id' => $this->fondo->id, 'importe' => $importe]);

    $devolver($this->socio, '1000')->assertForbidden();
    $devolver($this->admin, '40001')->assertSessionHasErrors('importe');
    $devolver($this->admin, '15000')->assertSessionHasNoErrors();
    expect(Bolsillo::deudas())->toBe([$this->ana->id => '25000.00'])->and(Cuentas::saldo($this->fondo->id))->toBe('25000.00');
    phComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertInertia(fn ($p) => $p->where('deudas_socios.0.importe', '25000.00')->where('deudas_socios.0.nombre', 'Ana'));

    phDeshacer($r->id)->assertSessionHasErrors('importe');
    expect($r->fresh()->apartado_at)->not->toBeNull();
    phConsistente();
});

// ------------------------------------------------------------------ Personal: costos estimados

test('las horas del mes salen de sus días reales', function (string $mes, int $horas) {
    expect(JornadaLaboral::horasDelMes(Carbon::parse("{$mes}-10")))->toBe($horas);
})->with([
    'diciembre de 2026: 23 días y 4 sábados' => ['2026-12', 204],
    'febrero de 2027: 20 días y 4 sábados' => ['2027-02', 180],
    'enero de 2027: 21 días y 5 sábados' => ['2027-01', 193],
]);

test('la tabla de personas muestra jornada, semana y mes por precio por hora o por sueldo', function () {
    phPersona(['nombre' => 'A Empleado']);
    phPersona(['nombre' => 'B Socio', 'tipo' => 'socio', 'sueldo_mensual' => '2040000']);
    phPersona(['nombre' => 'C Sin precio', 'precio_hora' => '']);
    phComo($this->socio)->get(route('panel.finanzas.nomina'))->assertOk()->assertInertia(fn ($p) => $p
        ->where('personal.0.costos', ['jornada' => '8000.00', 'semana' => '45000.00', 'mes' => '204000.00'])
        ->where('personal.1.costos', ['jornada' => '80000.00', 'semana' => '450000.00', 'mes' => '2040000.00'])
        ->where('personal.2.costos', null));
});

// ------------------------------------------------------------------ Personal: horas

test('un aumento vale para las horas nuevas; las cargadas conservan su precio', function () {
    $p = phPersona();
    $vieja = phHoras($p, '2026-12-14', '7,5');
    phComo($this->socio)->put(route('panel.finanzas.nomina.persona.update', $p), ['nombre' => $p->nombre, 'tipo' => 'empleado', 'precio_hora' => '2000'])->assertSessionHasNoErrors();
    $nueva = phHoras($p, '2026-12-15', '8');
    phComo($this->socio)->put(route('panel.finanzas.nomina.horas.update', $vieja), ['fecha' => '2026-12-14', 'horas' => '4'])->assertSessionHasNoErrors();

    expect(Dinero::normalizar($vieja->fresh()->importe))->toBe('4000.00')->and(Dinero::normalizar($nueva->importe))->toBe('16000.00');
});

test('no se cargan horas futuras, de más de 24 en un día, en cero ni a un socio', function () {
    $p = phPersona();
    $socio = phPersona(['nombre' => 'Dueña', 'tipo' => 'socio', 'sueldo_mensual' => '100000']);
    phHoras($p, '2026-12-15', '20');
    $cargar = fn (array $d) => phComo($this->socio)->post(route('panel.finanzas.nomina.horas.store'), $d + ['personal_id' => $p->id, 'fecha' => '2026-12-15', 'horas' => '8']);

    $cargar(['fecha' => '2026-12-17'])->assertSessionHasErrors('fecha');
    $cargar([])->assertSessionHasErrors('horas');
    $cargar(['fecha' => '2026-12-14', 'horas' => '0'])->assertSessionHasErrors('horas');
    $cargar(['personal_id' => $socio->id, 'fecha' => '2026-12-14'])->assertSessionHasErrors('personal_id');
    expect(PersonalHora::count())->toBe(1);
});

test('pagar horas desde una cuenta: gasto por el total, no se pagan dos veces y anular las deja pendientes', function () {
    $p = phPersona();
    $horas = [phHoras($p, '2026-12-14'), phHoras($p, '2026-12-15', '5')];
    $plata = ['origen' => 'cuenta', 'cuenta_origen_id' => $this->banco->id];
    phPagar($horas, $plata)->assertSessionHasNoErrors();

    $costo = CostoLaboral::query()->sole();
    expect(Dinero::normalizar($costo->importe))->toBe('13000.00')->and($costo->periodo)->toBe('2026-12')->and($costo->concepto)->toBe('Horas trabajadas (13 h)')
        ->and(Cuentas::saldo($this->banco->id))->toBe('-13000.00')->and(PersonalHora::query()->where('costo_laboral_id', $costo->id)->count())->toBe(2);
    phPagar($horas, $plata)->assertSessionHasErrors('ids');
    phComo($this->socio)->delete(route('panel.finanzas.nomina.horas.anular', $horas[0]))->assertSessionHasErrors('horas');

    // Anular es del Programador; el gasto suelto no se anula.
    phComo($this->socio)->post(route('panel.finanzas.nomina.anular', $costo), ['motivo' => 'Se pagó de más'])->assertForbidden();
    phComo($this->admin)->post(route('panel.finanzas.gastos.anular', $costo->gasto_id), ['motivo' => 'Se pagó de más'])->assertSessionHasErrors('motivo');
    phComo($this->admin)->post(route('panel.finanzas.nomina.anular', $costo), ['motivo' => 'Se pagó de más'])->assertSessionHasNoErrors();
    expect(Cuentas::saldo($this->banco->id))->toBe('0.00')->and(PersonalHora::query()->whereNull('costo_laboral_id')->count())->toBe(2);
    phConsistente();
});

test('pagar horas de mi bolsillo no toca ninguna cuenta del negocio y anularlo borra la deuda', function () {
    phPagar([phHoras(phPersona())], ['origen' => 'bolsillo', 'socio_id' => $this->ana->id, 'modo' => 'devolver'])->assertSessionHasNoErrors();
    expect(Cuentas::saldo((int) Bolsillo::id()))->toBe('0.00')->and(Cuentas::saldo($this->banco->id))->toBe('0.00')->and(Bolsillo::deudas())->toBe([$this->ana->id => '8000.00']);
    phConsistente();

    // La cuenta interna no se ofrece para cobrar, pagar ni apartar.
    foreach ([Cuentas::paraPago(), Cuentas::paraCobro(), Cuentas::enPesos()] as $opciones) {
        expect(collect($opciones)->pluck('valor')->map(fn ($v) => (int) $v)->all())->not->toContain(Bolsillo::id());
    }
    phComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertInertia(fn ($p) => $p->where('recientes.socios.0.anulable', false));
    // Ni su entrada se anula suelta.
    phComo($this->admin)->post(route('panel.finanzas.caja.anular', CajaMovimiento::query()->where('tipo', 'aporte')->sole()), ['motivo' => 'Prueba de anulación'])->assertSessionHasErrors('motivo');

    phComo($this->admin)->post(route('panel.finanzas.nomina.anular', CostoLaboral::query()->sole()), ['motivo' => 'Cargado por error'])->assertSessionHasNoErrors();
    expect(Bolsillo::deudas())->toBe([])->and(Cuentas::saldo((int) Bolsillo::id()))->toBe('0.00')->and(PersonalHora::query()->sole()->costo_laboral_id)->toBeNull();
    phConsistente();
});

test('un pago es de una persona y un mes', function () {
    $uno = phPersona();
    $otro = phPersona(['nombre' => 'Empleado Dos']);
    $plata = ['origen' => 'cuenta', 'cuenta_origen_id' => $this->banco->id];
    phPagar([phHoras($uno), phHoras($otro)], $plata)->assertSessionHasErrors('ids');
    phPagar([phHoras($uno, '2026-11-30'), phHoras($uno, '2026-12-01')], $plata)->assertSessionHasErrors('ids');
    expect(CostoLaboral::count())->toBe(0);
});

test('a Personal entran Programador y socios; registrar costos sigue siendo del Programador', function () {
    $p = phPersona();
    foreach ([$this->vendedor, $this->tecnico, e17Usuario('asistente')] as $u) {
        phComo($u)->get(route('panel.finanzas.nomina'))->assertForbidden();
        phComo($u)->post(route('panel.finanzas.nomina.horas.store'), ['personal_id' => $p->id, 'fecha' => '2026-12-15', 'horas' => '8'])->assertForbidden();
        phComo($u)->post(route('panel.finanzas.nomina.horas.pagar'), ['ids' => [1]])->assertForbidden();
    }
    phComo($this->socio)->get(route('panel.finanzas.nomina'))->assertOk();
    phComo($this->admin)->get(route('panel.finanzas.nomina'))->assertOk();
    phComo($this->socio)->post(route('panel.finanzas.nomina.costo'), ['personal_id' => $p->id])->assertForbidden();
    expect(PersonalHora::count())->toBe(0);
});

// ------------------------------------------------------------------ Corrección de costo al entregar

/** Orden lista para retirar con $ 30.000 aprobados. */
function phLista(): OrdenReparacion
{
    $o = e17Orden(test()->admin);
    e17CotizarYAprobar($o, test()->admin, '30000');
    $t = phComo(test()->admin);
    $t->post(route('panel.ordenes.estado', $o), ['estado' => 'en_reparacion'])->assertSessionHasNoErrors();
    $t->post(route('panel.ordenes.cerrar', $o), ['resultado' => 'ok', 'trabajo' => 'Cambio de pin'])->assertSessionHasNoErrors();

    return $o->fresh();
}

function phEntregar(User $u, OrdenReparacion $o, string $importe): mixed
{
    return phComo($u)->post(route('panel.ordenes.entrega', $o), ['retirado_por' => 'Laura', 'conformidad' => true, 'excedente' => 'corregir_precio',
        'pagos' => [['importe' => $importe, 'medio' => 'efectivo']]]);
}

test('corrección de costo: la orden pasa a valer lo cobrado, sin vuelto ni saldo a favor', function () {
    $o = phLista();
    phEntregar($this->vendedor, $o, '35000')->assertSessionHasNoErrors();

    $entrega = $o->fresh()->entrega;
    expect($o->fresh()->estado)->toBe('entregado')
        ->and(Dinero::normalizar($entrega->importe_final))->toBe('35000.00')->and(Dinero::normalizar($entrega->saldo_pendiente))->toBe('0.00')
        ->and(CuentaCorriente::saldo($o->cliente_id))->toBe('0.00')
        ->and(DB::table('cliente_movimientos')->where('concepto', "Corrección de precio {$o->numero}")->sum('importe'))->toEqual(5000)
        ->and(DB::table('actividades')->where('accion', 'precio_corregido')->where('sujeto_id', $o->id)->exists())->toBeTrue();
    phConsistente();
});

test('corrección de costo: no sin precio aprobado, sin permiso, en un pago común ni en un reingreso', function () {
    $sinPrecio = e17Orden($this->admin, ['precio_modalidad' => 'fijo', 'precio_desde' => '30000']);
    $sinPrecio->forceFill(['estado' => 'sin_reparacion'])->save();
    phEntregar($this->admin, $sinPrecio, '35000')->assertSessionHasErrors('excedente');

    $o = phLista();
    phEntregar(e17Usuario('asistente'), $o, '35000')->assertSessionHasErrors('pago_importe');
    phComo($this->admin)->post(route('panel.ordenes.pagos', $o), ['tipo' => 'pago', 'importe' => '35000', 'medio' => 'efectivo', 'excedente' => 'corregir_precio'])->assertSessionHasErrors('excedente');
    expect($o->fresh()->estado)->toBe('listo_para_retirar')->and(CajaMovimiento::count())->toBe(0);

    phEntregar($this->admin, $o, '30000')->assertSessionHasNoErrors();
    phComo($this->admin)->post(route('panel.ordenes.reingreso', $o), ['motivo' => 'Dejó de cargar otra vez'])->assertSessionHasNoErrors();
    $o->fresh()->forceFill(['estado' => 'listo_para_retirar'])->save();
    phEntregar($this->admin, $o, '5000')->assertSessionHasErrors('excedente');
    expect($o->fresh()->estado)->toBe('listo_para_retirar');
});

// ------------------------------------------------------------------ Pausa

test('una orden que ningún técnico tomó no se pausa, tampoco quien supervisa', function () {
    $o = e17Orden($this->vendedor);
    foreach ([$this->admin, $this->socio, $this->vendedor] as $u) {
        phComo($u)->post(route('panel.ordenes.pausar', $o), ['motivo' => 'otro'])->assertSessionHasErrors('motivo');
    }
    $puede = fn () => phComo($this->admin)->get(route('panel.ordenes.show', $o))->viewData('page')['props']['orden']['seguimiento']['puede_pausar'];
    expect(OrdenPausa::count())->toBe(0)->and($puede())->toBeFalse();

    phComo($this->tecnico)->post(route('panel.ordenes.tomar', $o))->assertSessionHasNoErrors();
    expect($puede())->toBeTrue();
});

// ------------------------------------------------------------------ MODO AVATAR

test('MODO AVATAR en Personal: corrige y quita horas pagadas, corrige un costo y elimina una persona pasando lo suyo', function () {
    $p = phPersona();
    $otra = phPersona(['nombre' => 'Empleado Dos']);
    $horas = [phHoras($p, '2026-12-14'), phHoras($p, '2026-12-15')];
    phPagar($horas, ['origen' => 'cuenta', 'cuenta_origen_id' => $this->banco->id])->assertSessionHasNoErrors();
    $editar = fn (User $u) => phComo($u)->put(route('panel.avatar.personal.horas.editar', $horas[0]), ['fecha' => '2026-12-14', 'horas' => '6', 'precio_hora' => '1500', 'motivo' => 'Se anotó mal']);
    $editar($this->admin)->assertForbidden(); // apagado
    phAvatar();
    $editar($this->socio)->assertForbidden();

    $editar($this->admin)->assertSessionHasNoErrors();
    expect(Dinero::normalizar($horas[0]->fresh()->importe))->toBe('9000.00')->and(PersonalHora::query()->whereNull('costo_laboral_id')->count())->toBe(2)
        ->and(Cuentas::saldo($this->banco->id))->toBe('0.00');
    phComo($this->admin)->delete(route('panel.avatar.personal.horas.eliminar', $horas[1]), ['motivo' => 'No trabajó ese día'])->assertSessionHasNoErrors();

    $categoria = DB::table('gasto_categorias')->where('nombre', 'Sueldos y cargas')->value('id');
    phComo($this->admin)->post(route('panel.finanzas.nomina.costo'), ['personal_id' => $p->id, 'periodo' => '2026-12', 'concepto' => 'Premio', 'importe' => '5000', 'categoria_id' => $categoria,
        'medio' => 'transferencia', 'cuenta_financiera_id' => $this->banco->id])->assertSessionHasNoErrors();
    phComo($this->admin)->put(route('panel.avatar.personal.costos.editar', CostoLaboral::query()->latest('id')->first()), ['personal_id' => $p->id, 'periodo' => '2026-11', 'concepto' => 'Premio', 'importe' => '7000', 'motivo' => 'Importe equivocado'])
        ->assertSessionHasNoErrors();
    expect(Cuentas::saldo($this->banco->id))->toBe('-7000.00')->and(CostoLaboral::query()->whereNull('anulado_at')->sole()->periodo)->toBe('2026-11');

    $eliminar = fn (array $d) => phComo($this->admin)->delete(route('panel.avatar.personal.eliminar', $p), $d + ['motivo' => 'Ficha duplicada', 'confirmacion' => $p->nombre]);
    $eliminar([])->assertSessionHasErrors('destino_id');
    $eliminar(['destino_id' => $otra->id])->assertSessionHasNoErrors();
    expect(Personal::query()->pluck('id')->all())->toBe([$otra->id])->and(PersonalHora::query()->where('personal_id', $otra->id)->count())->toBe(2)
        ->and(AvatarIntervencion::query()->pluck('operacion')->all())->toBe(['horas_editar', 'horas_eliminar', 'costo_editar', 'persona_eliminar']);
    phComo($this->admin)->get(route('panel.avatar.index'))->assertOk();
    phConsistente();
});

test('MODO AVATAR en Módulos: corregir lo apartado mueve la plata otra vez por el importe correcto', function () {
    $r = phModulo(25000);
    phApartar([$r->id], ['origen' => 'cuenta', 'cuenta_origen_id' => $this->banco->id])->assertSessionHasNoErrors();
    $corregir = fn () => phComo($this->admin)->put(route('panel.avatar.modulos.importe', $r), ['importe' => '20000', 'motivo' => 'Se apartó de menos']);
    $corregir()->assertForbidden();
    phAvatar();
    $corregir()->assertSessionHasNoErrors();
    expect(Cuentas::saldo($this->fondo->id))->toBe('20000.00')->and(Cuentas::saldo($this->banco->id))->toBe('-20000.00');
    phDeshacer($r->id)->assertSessionHasNoErrors();
    expect(Cuentas::saldo($this->fondo->id))->toBe('0.00')->and(AvatarIntervencion::query()->sole()->operacion)->toBe('modulo_importe');
    phConsistente();
});

test('MODO AVATAR: al eliminar una cuenta, lo apartado sigue a la cuenta nueva y se puede deshacer', function () {
    $r = phModulo(25000);
    phApartar([$r->id], ['origen' => 'cuenta', 'cuenta_origen_id' => $this->banco->id])->assertSessionHasNoErrors();
    $nueva = Cuentas::crearCuenta(['nombre' => 'Banco nuevo', 'tipo' => 'banco'], $this->admin);
    phAvatar();
    $eliminar = fn (array $d) => phComo($this->admin)->delete(route('panel.avatar.cuentas.eliminar', $this->banco), $d + ['motivo' => 'Cuenta cerrada', 'confirmacion' => 'Banco']);
    $eliminar([])->assertSessionHasErrors('destino_id');
    $eliminar(['destino_id' => $this->fondo->id])->assertSessionHasErrors('destino_id');
    $eliminar(['destino_id' => $nueva->id])->assertSessionHasNoErrors();
    phDeshacer($r->id)->assertSessionHasNoErrors();
    expect(Cuentas::saldo($nueva->id))->toBe('0.00')->and(Cuentas::saldo($this->fondo->id))->toBe('0.00');
});

// ------------------------------------------------------------------ Base sin la migración

test('sin la migración, Personal y Módulos siguen como antes: apartar es solo una marca', function () {
    (require database_path('migrations/2026_12_31_100000_personal_horas_y_bolsillo.php'))->down();
    PersonalHoras::olvidar();
    Contabilidad::olvidarCuentas();
    $r = phModulo();

    phComo($this->socio)->post(route('panel.modulos.apartar'), ['ids' => [$r->id]])->assertSessionHasNoErrors();
    phDeshacer($r->id)->assertSessionHasNoErrors();
    phComo($this->admin)->post(route('panel.finanzas.nomina.persona'), ['nombre' => 'Persona Uno'])->assertSessionHasNoErrors();
    phComo($this->admin)->post(route('panel.finanzas.nomina.horas.store'), ['personal_id' => 1, 'fecha' => '2026-12-15', 'horas' => '8'])->assertSessionHasErrors('migracion');
    expect(CajaMovimiento::count())->toBe(0)->and(Personal::count())->toBe(1);
    foreach (['panel.modulos', 'panel.finanzas.nomina', 'panel.finanzas.cuentas', 'panel.finanzas.caja'] as $ruta) {
        phComo($this->admin)->get(route($ruta))->assertOk();
    }
});
