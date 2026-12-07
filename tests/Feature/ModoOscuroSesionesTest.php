<?php

/**
 * Modo oscuro, panel flotante del programador (vista previa de roles) y sesiones (cierre,
 * cambio de usuario y pantalla de sesión vencida para el 419).
 */

use App\Models\User;
use App\Models\UsuarioPermiso;
use App\Models\UsuarioRol;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
});

function msUsuario(string $rol): User
{
    $u = User::factory()->create();
    UsuarioRol::create(['user_id' => $u->id, 'rol' => $rol]);

    return $u->fresh();
}

function msProgramador(): User
{
    $u = msUsuario('admin_programador');
    config(['permisos.superadministradores' => [$u->id]]);

    return $u;
}

// --- Modo oscuro -----------------------------------------------------------------------------

test('modo oscuro: se aplica antes de pintar en el panel y en las pantallas de error, con una sola hoja de estilos', function () {
    foreach (['layouts/inertia.blade.php', 'errors/layout.blade.php'] as $vista) {
        expect(file_get_contents(resource_path("views/$vista")))->toContain("localStorage.getItem('mobilpro.tema') === 'oscuro'");
    }
    expect(file_get_contents(resource_path('css/admin.css')))->toContain("@import './tema-oscuro.css'");
    $css = file_get_contents(resource_path('css/tema-oscuro.css'));
    expect($css)->toContain('@custom-variant dark (&:where(.dark, .dark *));')->toContain('.dark {')->toContain('--color-gray-50:')->toContain('.dark .bg-white');
    expect(file_get_contents(resource_path('js/layouts/admin/Header.tsx')))->toContain('<BotonTema />');
});

// --- Sesiones ---------------------------------------------------------------------------------

test('cerrar sesión como vendedor, técnico o administrador: sale, invalida la sesión y vuelve al login con aviso', function (string $rol) {
    $u = msUsuario($rol);
    $this->actingAs($u)->post(route('logout.store'))
        ->assertRedirect(route('login'))->assertSessionHas('success');
    $this->assertGuest();
    // Otra cuenta entra validando sus credenciales (no se comparte la sesión anterior).
    $otro = User::factory()->create(['password' => 'clave-segura-123']);
    $this->post(route('login.store'), ['email' => $otro->email, 'password' => 'clave-segura-123']);
    $this->assertAuthenticatedAs($otro);
})->with(['vendedor', 'tecnico', 'admin_programador']);

test('cambiar de usuario cierra la sesión y pide la otra cuenta; con una contraseña incorrecta no entra', function () {
    $u = msUsuario('vendedor');
    $this->actingAs($u)->post(route('logout.store'), ['cambiar' => '1'])
        ->assertRedirect(route('login'))->assertSessionHas('success', 'Sesión cerrada. Ingresá con la otra cuenta.');
    $this->assertGuest();
    $otro = User::factory()->create(['password' => 'clave-segura-123']);
    $this->post(route('login.store'), ['email' => $otro->email, 'password' => 'otra-cosa']);
    $this->assertGuest();
});

test('pantalla de sesión vencida: sin sesión ofrece iniciar sesión; con sesión abierta, volver al panel o cambiar de usuario', function () {
    $this->get(route('sesion.vencida'))->assertOk()->assertSee('Tu sesión terminó')->assertSee(route('login'), false)->assertDontSee('Volver al panel');
    $this->actingAs(msUsuario('vendedor'))->get(route('sesion.vencida'))->assertOk()
        ->assertSee('La página quedó desactualizada')->assertSee('Volver al panel')->assertSee('Ingresar con otro usuario')->assertSee('name="_token"', false);
});

test('419: sin sesión lleva a la pantalla propia (también con Inertia); con sesión e Inertia vuelve con aviso; JSON y otros errores no cambian', function () {
    Route::middleware('web')->post('/_prueba-419', fn () => abort(419));
    Route::middleware('web')->post('/_prueba-403', fn () => abort(403));

    // Formulario común sin sesión (p. ej. «Cerrar sesión» con un token viejo).
    $this->post('/_prueba-419')->assertRedirect(route('sesion.vencida'));
    // Inertia sin sesión: recarga completa hacia la pantalla (sin bucles: es un GET sin CSRF).
    $this->withHeaders(['X-Inertia' => 'true'])->post('/_prueba-419')->assertStatus(409)->assertHeader('X-Inertia-Location', route('sesion.vencida'));
    // JSON (presencia, búsquedas): sigue respondiendo 419.
    $this->postJson('/_prueba-419')->assertStatus(419);
    // Otros errores no se tocan.
    $this->post('/_prueba-403')->assertForbidden();
    // Inertia con sesión abierta: vuelve atrás con un aviso.
    $this->actingAs(msUsuario('vendedor'))->from('/panel')->withHeaders(['X-Inertia' => 'true'])->post('/_prueba-419')
        ->assertRedirect('/panel')->assertSessionHas('error');
});

test('la protección CSRF sigue activa en el grupo web y el logout no está exceptuado', function () {
    expect(app(Kernel::class)->getMiddlewareGroups()['web'])->toContain(PreventRequestForgery::class);
    $excepto = (new ReflectionClass(PreventRequestForgery::class))->getProperty('except');
    $instancia = app(PreventRequestForgery::class);
    expect($excepto->getValue($instancia))->not->toContain('auth/logout')->not->toContain('/auth/logout');
});

// --- Vista previa de roles ---------------------------------------------------------------------

test('solo el programador recibe el panel flotante; un vendedor no lo ve y el servidor le rechaza la vista previa', function () {
    $vendedor = msUsuario('vendedor');
    $this->actingAs($vendedor)->get(route('panel'))->assertInertia(fn (Assert $p) => $p->where('programador', null));
    $this->put(route('panel.vista-previa-rol'), ['rol' => 'admin_programador'])->assertForbidden();
    expect(session(VistaPreviaRol::CLAVE))->toBeNull()->and(Permisos::rol($vendedor->fresh()))->toBe('vendedor');

    // Un admin_programador que NO es el superadministrador protegido tampoco.
    $otroAdmin = msUsuario('admin_programador');
    config(['permisos.superadministradores' => [999999]]);
    auth()->forgetGuards();
    $this->actingAs($otroAdmin)->put(route('panel.vista-previa-rol'), ['rol' => 'vendedor'])->assertForbidden();
});

test('vista previa: muestra los roles reales, restringe al rol elegido sin cambiar permisos reales y se sale volviendo a la normalidad', function () {
    $prog = msProgramador();
    $rolesAntes = UsuarioRol::query()->orderBy('id')->get(['user_id', 'rol'])->toArray();
    $permisosAntes = UsuarioPermiso::query()->count();

    $this->actingAs($prog)->get(route('panel'))->assertInertia(fn (Assert $p) => $p
        ->where('programador.vista_previa', null)
        ->where('programador.roles', fn ($roles) => collect($roles)->pluck('valor')->all() === array_keys(Permisos::ROLES))
        ->where('capacidades', fn ($c) => count($c) === count(Permisos::CAPACIDADES)));

    // Rol inexistente: rechazado.
    $this->put(route('panel.vista-previa-rol'), ['rol' => 'inventado'])->assertSessionHasErrors('rol');

    $this->put(route('panel.vista-previa-rol'), ['rol' => 'vendedor'])->assertRedirect(route('panel'));
    $soloVendedor = collect(array_keys(Permisos::CAPACIDADES))->diff(VistaPreviaRol::capacidadesDe('vendedor'))->first();
    $this->get(route('panel'))->assertInertia(fn (Assert $p) => $p
        ->where('programador.vista_previa.clave', 'vendedor')
        ->where('rol.clave', 'vendedor')
        ->where('capacidades', fn ($c) => collect($c)->sort()->values()->all() === collect(VistaPreviaRol::capacidadesDe('vendedor'))->sort()->values()->all()));
    // El servidor también limita: lo que el vendedor no puede, el programador en vista previa tampoco.
    expect(Gate::forUser($prog)->allows($soloVendedor))->toBeFalse()->and(Gate::forUser($prog)->allows('ventas.crear'))->toBeTrue()
        ->and($prog->tieneCapacidad($soloVendedor))->toBeFalse();
    // Identidad y datos reales intactos.
    expect(Permisos::esSuperadmin($prog))->toBeTrue()
        ->and(UsuarioRol::query()->orderBy('id')->get(['user_id', 'rol'])->toArray())->toBe($rolesAntes)
        ->and(UsuarioPermiso::query()->count())->toBe($permisosAntes);

    // Salir: vuelve todo.
    $this->put(route('panel.vista-previa-rol'), ['rol' => null])->assertSessionHas('success');
    expect(session(VistaPreviaRol::CLAVE))->toBeNull()->and(Gate::forUser($prog)->allows($soloVendedor))->toBeTrue();
});

test('cerrar sesión termina la vista previa', function () {
    $prog = msProgramador();
    $this->actingAs($prog)->put(route('panel.vista-previa-rol'), ['rol' => 'tecnico']);
    expect(session(VistaPreviaRol::CLAVE))->toBe('tecnico');
    $this->post(route('logout.store'));
    expect(session(VistaPreviaRol::CLAVE))->toBeNull();
    $this->actingAs($prog)->get(route('panel'))->assertInertia(fn (Assert $p) => $p->where('programador.vista_previa', null));
});
