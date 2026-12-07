<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

test('Muestra la pantalla de login', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Login/Login'));
});

test('Permite a un usuario iniciar sesión con credenciales válidas', function () {

    $user = User::factory()->create([
        'password' => bcrypt('Elu@2024'),
    ]);

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'Elu@2024',
    ]);

    $response->assertRedirect(route('panel'));
    $this->assertAuthenticatedAs($user);
});

test('Permite a un usuario autenticado acceder al dashboard', function () {

    $user = User::factory()->create([
        'email_verified_at' => now(),
    ]);

    $response = $this->actingAs($user)->get(route('dashboard'));
    $response->assertStatus(200);
});

test('No permite a un usuario iniciar sesión con credenciales inválidas', function () {

    $user = User::factory()->create([
        'password' => bcrypt('Elu@2024'),
    ]);

    $response = $this->from(route('login'))->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrongpassword',
    ]);

    $response->assertRedirect(route('login'));

    $response->assertSessionHas('error', 'El email o la contraseña no son correctos.');

    $this->assertGuest();
});

test('No permite que un usuario no autenticado acceda al dashboard', function () {

    // Creamos un usuario sin verificar
    $user = User::factory()->unverified()->create([
        'password' => bcrypt('Elu@2024'),
    ]);

    $response = $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'Elu@2024',
    ]);

    $response->assertRedirect(route('panel'));
    $this->assertAuthenticated();

    $dashboardResponse = $this->get(route('dashboard'));
    $dashboardResponse->assertRedirect(route('verification.notice'));
});

test('No permite que un email no autenticado acceda al dashboard', function () {

    $user = User::factory()->create([
        'email_verified_at' => null,
    ]);

    $response = $this->actingAs($user)->get(route('dashboard'));
    $response->assertRedirect(route('verification.notice'));
});

test('No permite a un usuario inexistente iniciar sesión', function () {

    $response = $this->from(route('login'))->post(route('login.store'), [
        'email' => 'nonexistent@example.com',
        'password' => 'wrongpassword',
    ]);

    // Etapa 16A: no se revela si el email existe (mismo mensaje que una contraseña incorrecta).
    $response->assertRedirect(route('login'));
    $response->assertSessionHas('error', 'El email o la contraseña no son correctos.');
    $this->assertGuest();
});
