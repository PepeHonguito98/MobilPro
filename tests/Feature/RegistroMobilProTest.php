<?php

/**
 * Registro y pantallas de cuenta (MobilPro).
 *
 * Etapa 16A: el registro público está CERRADO. Las rutas /register existen solo para que
 * los enlaces viejos no fallen: ningún pedido crea usuarios. Las reglas de contraseña que
 * usaba el registro ahora valen para restablecerla (y para la invitación), y se prueban
 * por esa vía. La consulta de contraseñas filtradas (uncompromised) se simula con Http::fake.
 */

use App\Http\Controllers\Auth\RegisterController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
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

// ------------------------------------------------------------------ Registro cerrado

test('la página de registro ya no existe: sin sesión manda al login con un aviso', function () {
    $this->get(route('register'))
        ->assertRedirect(route('login'))
        ->assertSessionHas('error', RegisterController::AVISO);
});

test('un POST directo al registro no crea usuarios (vacío, válido o duplicado)', function (array $datos) {
    User::factory()->create(['email' => 'existente@prueba.invalid']);

    $this->post(route('register.store'), $datos)->assertRedirect(route('login'));
    $this->postJson(route('register.store'), $datos)->assertRedirect(route('login'));

    expect(User::count())->toBe(1);
    $this->assertGuest();
})->with([
    'vacío' => [[]],
    'válido' => [['name' => 'Ana Pérez', 'email' => 'ana@prueba.invalid', 'password' => CLAVE_VALIDA, 'password_confirmation' => CLAVE_VALIDA]],
    'duplicado' => [['name' => 'Ana', 'email' => 'existente@prueba.invalid', 'password' => CLAVE_VALIDA, 'password_confirmation' => CLAVE_VALIDA]],
]);

test('con sesión iniciada, el registro manda al panel sin cambiar la sesión', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $this->get(route('register'))->assertRedirect(route('panel'));
    $this->post(route('register.store'), datosRegistro())->assertRedirect(route('panel'));

    $this->assertAuthenticatedAs($user);
    expect(User::count())->toBe(1);
});

test('el login ya no ofrece registrarse', function () {
    $html = $this->get(route('login'))->assertOk()->getContent();

    expect($html)->not->toContain('Registrate')
        ->and(file_get_contents(resource_path('js/pages/Login/Login.tsx')))->not->toContain("route('register')")
        ->and(file_exists(resource_path('js/pages/Registro/Registro.tsx')))->toBeFalse();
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
