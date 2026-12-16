<?php

/**
 * «Local cerrado» (Preferencias): solo socios y programadores usan el sistema; el resto ve el cartel y vuelve solo.
 */

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\User;
use App\Support\Ajustes\LocalCerrado;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    $this->socio = e17Usuario('socio', ['name' => 'Socia']);
});

function lcComo(User $u): mixed
{
    auth()->forgetGuards();

    return test()->actingAs($u->fresh());
}

test('cerrado, solo entran socios y programadores', function (?string $rol, bool $entra) {
    $u = $rol === null ? User::factory()->create() : e17Usuario($rol);
    LocalCerrado::cambiar(true, $this->socio);

    $r = lcComo($u)->get(route('panel.ajustes.preferencias'));
    $entra ? $r->assertOk() : $r->assertRedirect(route('local.cerrado'));
    $c = lcComo($u)->get(route('local.cerrado'));
    $entra ? $c->assertRedirect(route('panel')) : $c->assertOk()->assertSee('Local cerrado');
})->with([['admin_programador', true], ['socio', true], ['vendedor', false], ['tecnico', false], ['asistente', false], [null, false]]);

test('quien ya estaba adentro no ve ni guarda nada: página, formulario, consulta en segundo plano y chat', function () {
    $vendedor = e17Usuario('vendedor');
    lcComo($vendedor)->get(route('panel.clientes.index'))->assertOk();
    LocalCerrado::cambiar(true, $this->socio);

    lcComo($vendedor)->post(route('panel.clientes.store'), ['nombre' => 'No', 'apellido' => 'Entra', 'categoria' => 'minorista'])->assertRedirect(route('local.cerrado'));
    expect(Cliente::query()->where('apellido', 'Entra')->exists())->toBeFalse();
    lcComo($vendedor)->get(route('panel.clientes.index'), ['X-Inertia' => 'true'])->assertStatus(409)->assertHeader('X-Inertia-Location', route('local.cerrado'));
    lcComo($vendedor)->getJson(route('panel.chat.mensajes'))->assertStatus(423)->assertJsonPath('local_cerrado', true);

    // Al abrir sigue con la misma sesión.
    LocalCerrado::cambiar(false, $this->socio);
    $this->get(route('local.cerrado'))->assertRedirect(route('panel'));
    $this->get(route('panel.clientes.index'))->assertOk();
});

test('con el local cerrado se puede cerrar sesión y la pantalla de ingreso sigue abierta', function () {
    LocalCerrado::cambiar(true, $this->socio);
    lcComo(e17Usuario('vendedor'))->post(route('logout.store'))->assertRedirect();
    $this->assertGuest();
    $this->get(route('login'))->assertOk();
    $this->get(route('local.cerrado'))->assertRedirect(route('panel'));
});

test('lo cierran y lo abren solo socios y programadores, y queda en la auditoría', function () {
    foreach (['vendedor', 'tecnico', 'asistente'] as $rol) {
        lcComo(e17Usuario($rol))->put(route('panel.ajustes.local'), ['cerrado' => true])->assertForbidden();
    }
    expect(LocalCerrado::activo())->toBeFalse();

    lcComo($this->socio)->put(route('panel.ajustes.local'), ['cerrado' => true])->assertSessionHasNoErrors()->assertRedirect();
    expect(LocalCerrado::activo())->toBeTrue();
    lcComo($this->socio)->put(route('panel.ajustes.local'), ['cerrado' => true])->assertSessionHasNoErrors();
    lcComo($this->socio)->get(route('panel.ajustes.preferencias'))->assertInertia(fn (Assert $p) => $p->where('local.cerrado', true)->where('local.por', 'Socia'));

    lcComo(e17Usuario('admin_programador'))->put(route('panel.ajustes.local'), ['cerrado' => false])->assertSessionHasNoErrors();
    expect(LocalCerrado::activo())->toBeFalse()
        ->and(Auditoria::query()->whereIn('accion', ['local.cerrado', 'local.abierto'])->orderBy('id')->pluck('accion')->all())->toBe(['local.cerrado', 'local.abierto']);
    lcComo(e17Usuario('vendedor'))->get(route('panel.ajustes.preferencias'))->assertInertia(fn (Assert $p) => $p->where('local', null));
});

test('un permiso individual no deja pasar con el local cerrado', function () {
    $vendedor = e17Usuario('vendedor');
    DB::table('usuario_permisos')->insert(['user_id' => $vendedor->id, 'permiso' => 'administrar', 'created_at' => now(), 'updated_at' => now()]);
    LocalCerrado::cambiar(true, $this->socio);
    lcComo($vendedor)->get(route('panel'))->assertRedirect(route('local.cerrado'));
});

test('el programador que trabaja en DEMO sigue entrando, pero desde DEMO no se cambia', function () {
    $p = e17Usuario('admin_programador');
    LocalCerrado::cambiar(true, $this->socio);
    $p->forceFill(['preferencias' => ['simulacion' => true]])->save();
    lcComo($p)->get(route('panel.ajustes.preferencias'))->assertOk();
    lcComo($p)->put(route('panel.ajustes.local'), ['cerrado' => false]);
    expect(LocalCerrado::activo())->toBeTrue();
});
