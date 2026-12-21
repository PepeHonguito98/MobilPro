<?php

use App\Models\Auditoria;
use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Invariantes;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Support\Facades\DB;

/*
 * MODO AVATAR: eliminar cuentas de usuario (por ejemplo, las de pruebas viejas). Lo que registró la cuenta pasa a otra
 * elegida; lo que la base deja en blanco queda en blanco y su rol, permisos y notificaciones se borran.
 */

beforeEach(function () {
    $this->sinRolImplicito();
    // Id 1: superadministrador principal (como en la base real).
    $this->admin = e17Usuario('admin_programador', ['name' => 'Admin Principal']);
    expect($this->admin->id)->toBe(1);
    $this->socio = e17Usuario('socio', ['name' => 'Socia']);
    $this->prueba = e17Usuario('vendedor', ['name' => 'E2E Vendedor']);
});

function auComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

function auAvatar(User $u): void
{
    $u->forceFill(['preferencias' => ['avatar' => true]])->save();
}

test('elimina una cuenta de prueba: sus registros pasan a otra cuenta, el rol y las notificaciones se borran y queda constancia', function () {
    $orden = e17Orden($this->prueba);
    Tesoreria::ingreso(['importe' => '5000', 'medio' => 'efectivo', 'concepto' => 'Fondo de prueba'], $this->prueba);
    DB::table('notificaciones')->insert(['user_id' => $this->prueba->id, 'tipo' => 'orden_lista', 'orden_id' => $orden->id,
        'historial_id' => $orden->historial()->value('id'), 'datos' => '{}', 'created_at' => now()]);
    Auditoria::registrar('usuario.editar', $this->socio, null, null, null, $this->prueba);
    $datos = ['destino_id' => $this->admin->id, 'motivo' => 'Cuenta de pruebas viejas', 'confirmacion' => 'e2e vendedor'];

    auComo($this->admin)->delete(route('panel.avatar.usuarios.eliminar', $this->prueba->id), $datos)->assertForbidden();
    auAvatar($this->admin);
    auComo($this->admin)->getJson(route('panel.avatar.usuarios.usos', $this->prueba->id))->assertOk()
        ->assertJsonFragment(['tabla' => 'ordenes_reparacion', 'columna' => 'recibido_por', 'cantidad' => 1, 'regla' => 'pasar']);
    auComo($this->admin)->delete(route('panel.avatar.usuarios.eliminar', $this->prueba->id), ['confirmacion' => 'E2E Vendedor', 'motivo' => 'Cuenta de pruebas viejas'])
        ->assertSessionHasErrors('destino_id');
    auComo($this->admin)->delete(route('panel.avatar.usuarios.eliminar', $this->prueba->id), [...$datos, 'confirmacion' => 'otro'])->assertSessionHasErrors('confirmacion');
    expect(User::query()->find($this->prueba->id))->not->toBeNull();

    auComo($this->admin)->delete(route('panel.avatar.usuarios.eliminar', $this->prueba->id), $datos)
        ->assertSessionHasNoErrors()->assertRedirect(route('panel.usuarios.index'));

    expect(User::query()->find($this->prueba->id))->toBeNull()
        ->and(OrdenReparacion::query()->find($orden->id)->recibido_por)->toBe($this->admin->id)
        ->and(CajaMovimiento::query()->where('concepto', 'Fondo de prueba')->sole()->user_id)->toBe($this->admin->id)
        ->and(UsuarioRol::query()->where('user_id', $this->prueba->id)->exists())->toBeFalse()
        ->and(DB::table('notificaciones')->where('user_id', $this->prueba->id)->exists())->toBeFalse()
        ->and(Auditoria::query()->where('accion', 'usuario.editar')->sole()->actor_id)->toBeNull()
        ->and(Auditoria::query()->where('accion', 'usuario.eliminado')->sole()->motivo)->toBe('Cuenta de pruebas viejas');
    $x = AvatarIntervencion::query()->where('operacion', 'usuario_eliminar')->sole();
    expect($x->motivo)->toBe('Cuenta de pruebas viejas')->and($x->nuevo['texto'])->toContain('pasaron a Admin Principal');

    Contabilidad::sincronizar();
    foreach (['balance', 'reversiones', 'caja'] as $control) {
        expect(Invariantes::$control()['estado'])->toBe('ok', $control);
    }
});

test('una cuenta sin registros se elimina sin elegir destino', function () {
    auAvatar($this->admin);
    auComo($this->admin)->delete(route('panel.avatar.usuarios.eliminar', $this->prueba->id), ['motivo' => 'Cuenta sin uso', 'confirmacion' => 'E2E Vendedor'])
        ->assertSessionHasNoErrors();
    expect(User::query()->find($this->prueba->id))->toBeNull();
});

test('no se elimina la propia cuenta, ni el superadministrador, ni otro Programador sin ser superadministrador', function () {
    $otroProgramador = e17Usuario('admin_programador', ['name' => 'Otro Programador']);
    $tercero = e17Usuario('admin_programador', ['name' => 'Tercero']);
    auAvatar($otroProgramador);
    $base = ['motivo' => 'Prueba de protección', 'destino_id' => $this->socio->id];

    auComo($otroProgramador)->delete(route('panel.avatar.usuarios.eliminar', $otroProgramador->id), $base + ['confirmacion' => 'Otro Programador'])
        ->assertSessionHasErrors('usuario');
    auComo($otroProgramador)->delete(route('panel.avatar.usuarios.eliminar', $this->admin->id), $base + ['confirmacion' => 'Admin Principal'])
        ->assertSessionHasErrors('usuario');
    auComo($otroProgramador)->delete(route('panel.avatar.usuarios.eliminar', $tercero->id), $base + ['confirmacion' => 'Tercero'])
        ->assertSessionHasErrors('usuario');
    expect(User::query()->whereKey([$otroProgramador->id, $this->admin->id, $tercero->id])->count())->toBe(3);

    // El superadministrador sí elimina a otro Programador.
    auAvatar($this->admin);
    auComo($this->admin)->delete(route('panel.avatar.usuarios.eliminar', $tercero->id), $base + ['confirmacion' => 'Tercero'])->assertSessionHasNoErrors();
    expect(User::query()->find($tercero->id))->toBeNull();
});
