<?php

/**
 * Cuentas › Socios: el socio nuevo se elige entre los usuarios activos del sistema que todavía no son socios.
 */

use App\Models\AvatarIntervencion;
use App\Models\Socio;
use App\Models\User;
use App\Support\Finanzas\Contabilidad;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Socios;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador', ['name' => 'Programador']);
});

function suComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

test('ofrece los usuarios activos que no son socios y solo acepta uno de ellos', function () {
    e17Usuario('socio', ['name' => 'Sole']);
    e17Usuario('vendedor', ['name' => 'Inactivo', 'activo' => false]);
    Socios::crear('Programador', $this->admin);

    suComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('usuarios_socio', ['Sole']));

    suComo($this->admin)->post(route('panel.finanzas.socios.store'), ['nombre' => 'Alguien inventado'])->assertSessionHasErrors('nombre');
    suComo($this->admin)->post(route('panel.finanzas.socios.store'), ['nombre' => 'Inactivo'])->assertSessionHasErrors('nombre');
    suComo($this->admin)->post(route('panel.finanzas.socios.store'), ['nombre' => 'Sole'])->assertSessionHasNoErrors();

    expect(Socio::query()->orderBy('nombre')->pluck('nombre')->all())->toBe(['Programador', 'Sole']);
    suComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertInertia(fn ($p) => $p->where('usuarios_socio', []));
});

test('MODO AVATAR: elimina un socio; si tiene aportes o retiros, pasan al socio elegido', function () {
    $banco = Cuentas::crearCuenta(['nombre' => 'Banco Prueba', 'tipo' => 'banco'], $this->admin);
    $ana = Socios::crear('Ana', $this->admin);
    $beto = Socios::crear('Beto', $this->admin);
    $vacio = Socios::crear('Sin movimientos', $this->admin);
    Socios::mover(['tipo' => 'aporte', 'socio_id' => $ana->id, 'cuenta_financiera_id' => $banco->id, 'importe' => '5000',
        'cuenta_contrapartida_id' => Contabilidad::cuenta('capital')], $this->admin);

    // Con el modo apagado, no.
    suComo($this->admin)->delete(route('panel.avatar.socios.eliminar', $vacio), ['motivo' => 'Cargado por error', 'confirmacion' => 'Sin movimientos'])
        ->assertForbidden();

    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    suComo($this->admin)->get(route('panel.finanzas.cuentas'))->assertInertia(fn ($p) => $p->where('socios.0.movimientos', 1));
    suComo($this->admin)->delete(route('panel.avatar.socios.eliminar', $vacio), ['motivo' => 'Cargado por error', 'confirmacion' => 'Sin movimientos'])
        ->assertSessionHasNoErrors();
    suComo($this->admin)->delete(route('panel.avatar.socios.eliminar', $ana), ['motivo' => 'Socio duplicado', 'confirmacion' => 'Ana'])
        ->assertSessionHasErrors('destino_id');
    suComo($this->admin)->delete(route('panel.avatar.socios.eliminar', $ana), ['motivo' => 'Socio duplicado', 'confirmacion' => 'Ana', 'destino_id' => $beto->id])
        ->assertSessionHasNoErrors();

    expect(Socio::query()->pluck('nombre')->all())->toBe(['Beto'])
        ->and(DB::table('movimientos_socios')->pluck('socio_id')->all())->toBe([$beto->id])
        ->and(AvatarIntervencion::query()->where('operacion', 'socio_eliminar')->count())->toBe(2);
});

test('MODO AVATAR: un socio o una cuenta con nombre largo se elimina (la referencia de la intervención entra en 30 caracteres)', function () {
    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    $socio = Socios::crear('Pablo Alejandro Mansilla Ferro', $this->admin);
    $cuenta = Cuentas::crearCuenta(['nombre' => 'Mercado Pago de la sucursal centro', 'tipo' => 'billetera'], $this->admin);

    suComo($this->admin)->delete(route('panel.avatar.socios.eliminar', $socio), ['motivo' => 'Cargado por error', 'confirmacion' => $socio->nombre])
        ->assertSessionHasNoErrors();
    suComo($this->admin)->delete(route('panel.avatar.cuentas.eliminar', $cuenta), ['motivo' => 'Cargada por error', 'confirmacion' => $cuenta->nombre])
        ->assertSessionHasNoErrors();

    expect(AvatarIntervencion::query()->pluck('referencia')->every(fn ($r) => mb_strlen($r) <= 30))->toBeTrue()
        ->and(AvatarIntervencion::query()->count())->toBe(2);
});

test('MODO AVATAR: elimina una entidad; sus cuentas quedan sin entidad', function () {
    $entidad = Cuentas::crearEntidad(['nombre' => 'Banco con un nombre bastante largo', 'tipo' => 'banco'], $this->admin);
    $cuenta = Cuentas::crearCuenta(['nombre' => 'Cuenta del banco', 'tipo' => 'banco', 'entidad_id' => $entidad->id], $this->admin);

    suComo($this->admin)->delete(route('panel.avatar.entidades.eliminar', $entidad), ['motivo' => 'Cargada por error', 'confirmacion' => $entidad->nombre])
        ->assertForbidden();
    $this->admin->forceFill(['preferencias' => ['avatar' => true]])->save();
    suComo($this->admin)->delete(route('panel.avatar.entidades.eliminar', $entidad), ['motivo' => 'Cargada por error', 'confirmacion' => 'otro'])
        ->assertSessionHasErrors('confirmacion');
    suComo($this->admin)->delete(route('panel.avatar.entidades.eliminar', $entidad), ['motivo' => 'Cargada por error', 'confirmacion' => $entidad->nombre])
        ->assertSessionHasNoErrors();

    expect(DB::table('entidades_financieras')->count())->toBe(0)
        ->and($cuenta->fresh()->entidad_id)->toBeNull()
        ->and(AvatarIntervencion::query()->where('operacion', 'entidad_eliminar')->sole()->referencia)->toHaveLength(30);
});
