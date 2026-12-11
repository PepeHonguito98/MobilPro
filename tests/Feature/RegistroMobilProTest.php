<?php

/**
 * Registro y pantallas de cuenta (MobilPro).
 *
 * El registro público se cerró en la etapa 16A y se reabrió a pedido: crea cuentas SIN rol
 * (sin permisos) hasta que un administrador les asigne uno. Las reglas de contraseña
 * (ReglasContrasena) son las mismas para registrarse, restablecerla, la invitación y
 * «Cambiar contraseña». La consulta de contraseñas filtradas se simula con Http::fake.
 */

use App\Models\Auditoria;
use App\Models\User;
use App\Models\UsuarioPermiso;
use App\Models\UsuarioRol;
use App\Notifications\VerifyEmail;
use App\Support\Permisos\Permisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

const CLAVE_VALIDA = 'Taller#2026';

function datosRegistro(array $cambios = []): array
{
    return array_merge([
        'name' => 'Ana Pérez',
        'email' => 'ana@prueba.invalid',
        'password' => CLAVE_VALIDA,
        'password_confirmation' => CLAVE_VALIDA,
    ], $cambios);
}

/** Pedido de restablecimiento con un token válido para $user. */
function datosReset(User $user, array $cambios = []): array
{
    return array_merge([
        'token' => Password::createToken($user),
        'email' => $user->email,
        'password' => CLAVE_VALIDA,
        'password_confirmation' => CLAVE_VALIDA,
    ], $cambios);
}

beforeEach(function () {
    // Ninguna contraseña figura como filtrada salvo las que el test agregue a esta lista.
    $GLOBALS['claves_filtradas'] = [];
    Http::fake(['api.pwnedpasswords.com/*' => fn () => Http::response(
        implode("\n", array_map(fn ($c) => substr(strtoupper(sha1($c)), 5).':42', $GLOBALS['claves_filtradas'])),
        200,
    )]);
});

// ------------------------------------------------------------------ Registro público (reabierto)

test('la página de registro es la de MobilPro', function () {
    $this->get(route('register'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Registro/Registro'));
});

test('registrarse crea la cuenta SIN rol, activa, con la contraseña cifrada, inicia sesión y pide verificar el email', function () {
    $this->sinRolImplicito();
    Notification::fake();

    $this->post(route('register.store'), datosRegistro(['email' => '  Ana@Prueba.Invalid ']))
        ->assertRedirect(route('verification.notice'));

    $user = User::query()->where('email', 'ana@prueba.invalid')->sole();
    $this->assertAuthenticatedAs($user);
    expect($user->activo)->toBeTrue()
        ->and($user->email_verified_at)->toBeNull()
        ->and(Hash::check(CLAVE_VALIDA, $user->password))->toBeTrue()
        ->and(UsuarioRol::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(Permisos::rol($user))->toBeNull()
        ->and(Permisos::capacidades($user))->toBe([])
        ->and(Auditoria::query()->where('accion', 'usuario.registro')->where('entidad_id', $user->id)->exists())->toBeTrue();
    Notification::assertSentTo($user, VerifyEmail::class);
});

test('nadie puede asignarse un rol, permisos o el estado desde el registro', function (array $extra) {
    $this->sinRolImplicito();
    Notification::fake();

    $this->post(route('register.store'), datosRegistro($extra))->assertRedirect(route('verification.notice'));

    $user = User::query()->where('email', 'ana@prueba.invalid')->sole();
    expect(UsuarioRol::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(UsuarioPermiso::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(Permisos::rol($user))->toBeNull()
        ->and(Permisos::esSuperadmin($user))->toBeFalse();
})->with([
    'admin_programador' => [['rol' => 'admin_programador']],
    'administrador / socio' => [['rol' => 'socio', 'role' => 'admin']],
    'técnico' => [['rol' => 'tecnico']],
    'permisos y estado' => [['permisos' => ['usuarios.administrar'], 'activo' => '0', 'email_verified_at' => now()->toDateTimeString()]],
]);

test('un email ya registrado (sin distinguir mayúsculas) no crea otra cuenta', function () {
    User::factory()->create(['email' => 'existente@prueba.invalid']);

    $this->post(route('register.store'), datosRegistro(['email' => 'EXISTENTE@prueba.invalid']))
        ->assertSessionHasErrors(['email' => 'Ya existe una cuenta con ese email.']);

    expect(User::count())->toBe(1);
    $this->assertGuest();
});

test('el registro valida los datos y exige las reglas de contraseña de MobilPro', function (array $cambios, string $campo) {
    $GLOBALS['claves_filtradas'] = ['Filtrada#2026'];

    $this->post(route('register.store'), datosRegistro($cambios))->assertSessionHasErrors($campo);

    expect(User::count())->toBe(0);
    $this->assertGuest();
})->with([
    'sin nombre' => [['name' => ''], 'name'],
    'email inválido' => [['email' => 'no-es-un-email'], 'email'],
    'corta' => [['password' => 'Ab#1', 'password_confirmation' => 'Ab#1'], 'password'],
    'sin símbolo' => [['password' => 'Taller2026', 'password_confirmation' => 'Taller2026'], 'password'],
    'no coincide' => [['password_confirmation' => 'Otra#2026x'], 'password'],
    'filtrada' => [['password' => 'Filtrada#2026', 'password_confirmation' => 'Filtrada#2026'], 'password'],
]);

test('si el email de verificación no se puede enviar, la cuenta queda creada y se avisa', function () {
    Notification::shouldReceive('send')->andThrow(new RuntimeException('SMTP caído'));
    Notification::shouldReceive('sendNow')->andThrow(new RuntimeException('SMTP caído'));

    $this->post(route('register.store'), datosRegistro())
        ->assertRedirect(route('verification.notice'))
        ->assertSessionHas('error');

    expect(User::query()->where('email', 'ana@prueba.invalid')->exists())->toBeTrue();
});

test('con sesión iniciada, el registro manda al panel sin cambiar la sesión', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('register'))->assertRedirect(route('panel'));
    $this->post(route('register.store'), datosRegistro())->assertRedirect(route('panel'));

    $this->assertAuthenticatedAs($user);
    expect(User::count())->toBe(1);
});

test('el login ofrece registrarse', function () {
    $this->get(route('login'))->assertOk();

    expect(file_get_contents(resource_path('js/pages/Login/Login.tsx')))->toContain("route('register')")->toContain('Registrate')
        ->and(file_exists(resource_path('js/pages/Registro/Registro.tsx')))->toBeTrue();
});

// ------------------------------------------------------------------ Verificación de email

test('sin verificar el email, el panel manda al aviso de verificación (página de MobilPro)', function () {
    $user = User::factory()->unverified()->create(['email' => 'ana@prueba.invalid']);

    $this->actingAs($user)->get(route('panel'))->assertRedirect(route('verification.notice'));
    $this->actingAs($user)->get(route('verification.notice'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Registro/VerificarEmail')->where('email', 'ana@prueba.invalid'));
});

test('una cuenta ya verificada que abre el aviso va directo al panel', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('verification.notice'))->assertRedirect(route('panel'));
});

// ------------------------------------------------------------------ Recuperar y restablecer

test('las pantallas de recuperar y restablecer contraseña son las de MobilPro', function () {
    $this->get(route('password.request'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Login/OlvideContrasena'));

    $this->get(route('password.reset', ['token' => 'abc', 'email' => 'ana@prueba.invalid']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Login/RestablecerContrasena')
            ->where('token', 'abc')
            ->where('email', 'ana@prueba.invalid')
            ->where('invitacion', false));
});

test('restablecer la contraseña funciona con el token del correo y la guarda cifrada', function () {
    $user = User::factory()->create(['email' => 'ana@prueba.invalid']);

    $this->post(route('password.update'), datosReset($user))
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('login'));

    $hash = $user->fresh()->password;
    expect($hash)->not->toBe(CLAVE_VALIDA)->and(Hash::check(CLAVE_VALIDA, $hash))->toBeTrue();

    $this->post(route('login.store'), ['email' => 'ana@prueba.invalid', 'password' => CLAVE_VALIDA])->assertRedirect(route('panel'));
    $this->assertAuthenticatedAs($user);
});

test('restablecer exige las mismas reglas que tenía el registro', function (string $clave, string $mensaje) {
    $user = User::factory()->create(['email' => 'ana@prueba.invalid']);
    $antes = $user->password;

    $this->post(route('password.update'), datosReset($user, ['password' => $clave, 'password_confirmation' => $clave]))
        ->assertSessionHasErrors('password');

    expect(session('errors')->get('password'))->toContain($mensaje)
        ->and($user->fresh()->password)->toBe($antes);
})->with([
    'corta' => ['Ab#1', 'La contraseña debe tener al menos 8 caracteres.'],
    'sin mayúscula' => ['taller#2026', 'La contraseña debe tener al menos una mayúscula y una minúscula.'],
    'sin número' => ['Taller#Abcd', 'La contraseña debe tener al menos un número.'],
    'sin símbolo' => ['Taller2026x', 'La contraseña debe tener al menos un símbolo.'],
]);

test('restablecer rechaza contraseñas distintas y contraseñas filtradas', function () {
    $user = User::factory()->create(['email' => 'ana@prueba.invalid']);

    $this->post(route('password.update'), datosReset($user, ['password_confirmation' => 'Otra#2026x']))
        ->assertSessionHasErrors(['password' => 'Las contraseñas no coinciden.']);

    $GLOBALS['claves_filtradas'] = [CLAVE_VALIDA];
    $this->post(route('password.update'), datosReset($user))
        ->assertSessionHasErrors(['password' => 'Esa contraseña apareció en una filtración de datos conocida. Elegí otra.']);
});

test('la contraseña no queda guardada en la sesión cuando restablecer falla', function () {
    $user = User::factory()->create(['email' => 'ana@prueba.invalid']);
    $this->post(route('password.update'), datosReset($user, ['password' => 'corta', 'password_confirmation' => 'corta']));

    expect(session()->getOldInput())->not->toHaveKey('password')
        ->and(session()->getOldInput())->not->toHaveKey('password_confirmation');
});

test('un token inválido o de otro email da un mensaje genérico y no cambia nada', function () {
    $user = User::factory()->create(['email' => 'ana@prueba.invalid']);
    $antes = $user->password;

    $this->post(route('password.update'), datosReset($user, ['token' => 'inventado']))
        ->assertSessionHasErrors(['token' => 'El enlace es inválido o venció. Pedí uno nuevo.']);
    $this->post(route('password.update'), datosReset($user, ['email' => 'nadie@prueba.invalid']))
        ->assertSessionHasErrors(['token' => 'El enlace es inválido o venció. Pedí uno nuevo.']);

    expect($user->fresh()->password)->toBe($antes);
});

test('pedir el enlace para restablecer la contraseña tiene límite de intentos', function () {
    foreach (range(1, 5) as $i) {
        $this->post(route('password.email'), ['email' => 'nadie@example.com'])->assertStatus(302);
    }
    $this->post(route('password.email'), ['email' => 'nadie@example.com'])->assertStatus(429);
});

test('restablecer la contraseña tiene límite de intentos', function () {
    foreach (range(1, 10) as $i) {
        $this->post(route('password.update'), ['token' => 'x', 'email' => 'nadie@example.com'])->assertStatus(302);
    }
    $this->post(route('password.update'), ['token' => 'x', 'email' => 'nadie@example.com'])->assertStatus(429);
});

test('los intentos fallidos de ingreso no bloquean el pedido de recuperación', function () {
    foreach (range(1, 10) as $i) {
        $this->post(route('login.store'), ['email' => 'nadie@example.com', 'password' => 'x']);
    }
    $this->post(route('login.store'), ['email' => 'nadie@example.com', 'password' => 'x'])->assertStatus(429);
    $this->post(route('password.email'), ['email' => 'nadie@example.com'])->assertStatus(302);
});
