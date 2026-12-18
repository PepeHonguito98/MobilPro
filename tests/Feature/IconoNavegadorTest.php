<?php

use App\Models\User;
use App\Support\Ajustes\Apariencia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Ícono de la pestaña del navegador: el isotipo («Menú lateral contraído») de la configuración de marca activa. */
beforeEach(function () {
    $this->user = User::factory()->create();
});

test('con la configuración inicial, el login trae el isotipo de Mobil Xpress y no el ícono de Laravel', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee('marca/mobil-xpress/iso-color.svg', false)
        ->assertSee('type="image/svg+xml"', false)
        ->assertDontSee('/favicon.ico', false)
        ->assertDontSee('/favicon.svg', false);
});

test('al activar La clínica del Celular, el panel y el login traen su isotipo', function () {
    $id = Apariencia::crearPerfil('La clínica del Celular', $this->user, null, 'la-clinica');
    Apariencia::activarPerfil($id, $this->user);
    Apariencia::olvidar();

    $this->actingAs($this->user)->get(route('panel'))->assertOk()
        ->assertSee('marca/la-clinica/iso-claro.png', false)->assertSee('type="image/png"', false);

    auth()->logout();
    Apariencia::olvidar();
    $this->get(route('login'))->assertSee('marca/la-clinica/iso-claro.png', false);
});

test('un isotipo subido se usa con sesión; sin sesión, el oficial de la marca', function () {
    Storage::fake('local');
    Apariencia::guardarLogo('compacto', UploadedFile::fake()->createWithContent('iso.png', (string) file_get_contents(public_path('marca/la-clinica/iso-claro.png'))), $this->user);
    Apariencia::olvidar();

    expect(Apariencia::iconoNavegador(true)['url'])->toContain('/panel/marca/logo/compacto')
        ->and(Apariencia::iconoNavegador(true)['tipo'])->toBe('image/png')
        ->and(Apariencia::iconoNavegador(false)['url'])->toContain('marca/mobil-xpress/iso-color.svg');
});
