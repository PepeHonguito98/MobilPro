<?php

/**
 * Los listados calculan juntos permisos, niveles, totales y saldos: el resultado es el mismo que de a uno y la
 * cantidad de consultas no crece con cada fila.
 */

use App\Models\Ajuste;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\UsuarioPermiso;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Tesoreria;
use App\Support\Ordenes\PagosOrden;
use App\Support\Permisos\Jerarquia;
use App\Support\Permisos\Permisos;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    Contabilidad::olvidarCuentas();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
});

/** Consultas que hace $accion. */
function clConsultas(callable $accion): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $accion();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

it('precarga los permisos y niveles de varias personas con el mismo resultado que de a una', function () {
    $tecnico = e17Usuario('tecnico');
    $conPermiso = e17Usuario('asistente');
    UsuarioPermiso::query()->create(['user_id' => $conPermiso->id, 'permiso' => array_key_first(UsuarioPermiso::PERMISOS), 'otorgado_por' => $this->admin->id]);
    e17Usuario(null);
    e17Usuario('socio', ['activo' => false]);
    config(['permisos.superadministradores' => [$this->admin->id]]);
    Ajuste::guardar(Jerarquia::AJUSTE, [(string) $tecnico->id => 42], $this->admin);
    Jerarquia::olvidar();

    $datos = fn (User $u) => [$u->id, Permisos::rol($u), Permisos::capacidades($u), Permisos::esSuperadmin($u), Jerarquia::nivel($u)];
    $deAUna = User::query()->orderBy('id')->get()->map($datos)->all();
    $juntas = User::query()->orderBy('id')->get();
    expect(clConsultas(fn () => Jerarquia::precargar($juntas)))->toBe(3)
        ->and(clConsultas(function () use ($juntas, $datos, $deAUna) {
            expect($juntas->map($datos)->all())->toBe($deAUna);
        }))->toBe(0)
        ->and(collect($deAUna)->firstWhere(0, $tecnico->id)[4])->toBe(42);
});

it('muestra en el listado los totales de cada orden sin consultar una por una', function () {
    $una = e17Orden($this->admin);
    PagosOrden::registrar($una, 'sena', [['medio' => 'efectivo', 'importe' => '5000.00']], $this->admin);
    $listar = function () {
        auth()->forgetGuards();
        test()->actingAs($this->admin->fresh())->get(route('panel.ordenes.index'))->assertOk();
    };
    $listar();
    $conUna = clConsultas($listar);
    $otra = e17Orden($this->admin);
    PagosOrden::registrar($otra, 'sena', [['medio' => 'efectivo', 'importe' => '7000.00']], $this->admin);
    e17Orden($this->admin);

    $ordenes = OrdenReparacion::query()->get();
    $totales = CuentaCorriente::totalesDeOrigenes($ordenes);
    expect(clConsultas($listar))->toBe($conUna)
        ->and($totales)->toHaveCount(3)
        ->and($totales[$otra->id]['pagado'])->toBe('7000.00');
    foreach ($ordenes as $o) {
        expect($totales[$o->id])->toBe(CuentaCorriente::totalesDeOrigen($o));
    }
});

it('lista el saldo de cada cuenta, en pesos o en divisa, igual que el cálculo de una sola', function () {
    Divisas::crear(['codigo' => 'USDT', 'nombre' => 'Dólar Binance', 'valor' => '1750'], $this->admin);
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco Pesos', 'tipo' => 'banco'], $this->admin);
    $binance = Cuentas::crearCuenta(['nombre' => 'Binance', 'tipo' => 'billetera', 'moneda' => 'USDT'], $this->admin);
    Tesoreria::ingreso(['importe' => '500000', 'medio' => $banco->medio, 'cuenta_financiera_id' => $banco->id, 'concepto' => 'Fondo'], $this->admin);
    $this->actingAs($this->admin)->post(route('panel.finanzas.transferencias.store'), ['cuenta_origen_id' => $banco->id,
        'cuenta_destino_id' => $binance->id, 'importe' => '175000', 'cantidad_destino' => '100'])->assertSessionHasNoErrors();

    $saldos = collect(Cuentas::listar())->pluck('saldo', 'id');
    expect($saldos[$banco->id])->toBe('325000.00')->and($saldos[$binance->id])->toBe('100.00');
    foreach ($saldos as $id => $saldo) {
        expect($saldo)->toBe(Cuentas::saldo($id));
    }
});
