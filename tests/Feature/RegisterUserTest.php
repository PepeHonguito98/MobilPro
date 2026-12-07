<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

// Etapa 16A: el registro público está cerrado (las cuentas las crea el administrador en
// Administración → Usuarios). Los casos de registro están en RegistroMobilProTest.

test('Verifies the user email from a signed verification link', function () {

    $user = User::factory()->unverified()->create();

    $verificationUrl = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]
    );

    $response = $this->actingAs($user)->get($verificationUrl);

    // MobilPro: después de verificar se entra al panel (antes, al tablero de CashTrackr).
    $response->assertRedirect(route('panel'));

    $user->refresh();
    expect($user->hasVerifiedEmail())->toBeTrue();
});

test('Does not allow an unverified user to access the dashboard', function () {

    $user = User::factory()->unverified()->create();

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertRedirect(route('verification.notice'));
});

test('Allow a verified user to enter the Dashboard', function () {

    $user = User::factory()->create([
        'email_verified_at' => now(),
    ]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertStatus(200);
});
