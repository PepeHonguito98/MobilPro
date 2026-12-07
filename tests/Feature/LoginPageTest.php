<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->password = 'Elu@2024';
    $this->user = User::factory()->create([
        'password' => bcrypt($this->password),
        'email_verified_at' => now(),
    ]);
});

// --- Pantalla ---------------------------------------------------------------

test('La pantalla de login se renderiza con el componente Login/Login', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Login/Login')
            ->where('flash.error', null)
        );
});

test('La ruta de inicio y /auth/login muestran la misma pantalla', function () {
    $this->get('/auth/login')
        ->assertInertia(fn (Assert $page) => $page->component('Login/Login'));
});

// --- Credenciales válidas ---------------------------------------------------

test('Con credenciales válidas redirige al panel y autentica al usuario', function () {
    $this->post(route('login.store'), [
        'email' => $this->user->email,
        'password' => $this->password,
    ])->assertRedirect(route('panel'));

    $this->assertAuthenticatedAs($this->user);
});

test('Sin marcar "mantener la sesión" no se crea la cookie de recuerdo', function () {
    $response = $this->post(route('login.store'), [
        'email' => $this->user->email,
        'password' => $this->password,
        'remember' => false,
    ]);

    $response->assertCookieMissing(Auth::guard()->getRecallerName());
});

test('Marcando "mantener la sesión" se crea la cookie de recuerdo', function () {
    $response = $this->post(route('login.store'), [
        'email' => $this->user->email,
        'password' => $this->password,
        'remember' => true,
    ]);

    $response->assertCookie(Auth::guard()->getRecallerName());
    $this->assertAuthenticatedAs($this->user);
});

// --- Credenciales inválidas -------------------------------------------------

test('Con contraseña incorrecta vuelve al login con el mensaje de error', function () {
    $this->from(route('login'))
        ->post(route('login.store'), [
            'email' => $this->user->email,
            'password' => 'contraseña-mala',
        ])
        ->assertRedirect(route('login'));

    // El mensaje llega a React como prop compartida (flash.error).
    $this->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Login/Login')
            ->where('flash.error', 'El email o la contraseña no son correctos.')
        );

    $this->assertGuest();
});

test('Con email inexistente da el mismo mensaje que una contraseña incorrecta (etapa 16A)', function () {
    $this->from(route('login'))
        ->post(route('login.store'), [
            'email' => 'nadie@example.com',
            'password' => 'lo-que-sea',
        ])
        ->assertRedirect(route('login'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('error', 'El email o la contraseña no son correctos.');

    $this->assertGuest();
});

// --- Validación -------------------------------------------------------------

test('Enviar el formulario vacío marca email y contraseña como obligatorios', function () {
    $this->from(route('login'))
        ->post(route('login.store'), [])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email', 'password']);

    $this->assertGuest();
});

test('Un email con formato inválido se rechaza', function () {
    $this->from(route('login'))
        ->post(route('login.store'), [
            'email' => 'no-es-un-email',
            'password' => $this->password,
        ])
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});
