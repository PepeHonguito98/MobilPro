<?php

/**
 * P02 — Identidad visual: logos oficiales de Mobil Xpress, imagen propia, tamaños, colores
 * con modo oscuro y contraste, configuraciones de marca guardadas (crear, duplicar,
 * renombrar, activar, eliminar, volver a una versión) y permisos.
 */

use App\Models\Ajuste;
use App\Support\Ajustes\Apariencia;
use App\Support\Ajustes\ColorMarca;
use App\Support\Ajustes\Negocio;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->admin = e17Usuario('admin_programador');
    Storage::fake('local');
});

function p02Png(int $ancho, int $alto): string
{
    $fila = "\0".str_repeat("\x16\xe9\x76", $ancho);
    $chunk = fn (string $tipo, string $d) => pack('N', strlen($d)).$tipo.$d.pack('N', crc32($tipo.$d));

    return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $ancho, $alto, 8, 2, 0, 0, 0)).$chunk('IDAT', gzcompress(str_repeat($fila, $alto))).$chunk('IEND', '');
}

function p02Estado(): array
{
    Apariencia::olvidar();

    return Apariencia::estado();
}

test('los logos oficiales existen para cada forma y versión, y son SVG sin código', function () {
    foreach (array_keys(Apariencia::FORMAS) as $forma) {
        foreach (Apariencia::VARIANTES as [, $claro, $oscuro]) {
            foreach ([$claro, $oscuro] as $archivo) {
                $ruta = public_path("marca/mobil-xpress/{$forma}-{$archivo}.svg");
                expect(is_file($ruta))->toBeTrue("Falta {$ruta}");
                $svg = file_get_contents($ruta);
                expect($svg)->toStartWith('<svg')->not->toMatch('/<script|on[a-z]+\s*=|href|<image|<foreignObject/i');
            }
        }
    }
});

test('la configuración anterior se lee como «Configuración actual» sin escribir, y se conserva al convertirse', function () {
    $valor = ['version' => 38, 'colores' => Apariencia::COLORES_MARCA, 'logos' => ['menu' => 'marca/menu-a.png', 'compacto' => 'marca/compacto-b.png', 'comprobante' => 'marca/comprobante-c.png']];
    foreach ($valor['logos'] as $ruta) {
        Storage::disk('local')->put($ruta, p02Png(32, 32));
    }
    Ajuste::guardar(Apariencia::CLAVE, $valor, $this->admin);

    $estado = p02Estado();
    expect($estado['activo'])->toBe('actual')
        ->and($estado['perfiles']['actual']['nombre'])->toBe('Configuración actual')
        ->and($estado['perfiles']['actual']['colores'])->toBe(Apariencia::COLORES_MARCA)
        ->and(Apariencia::rutaLogo('menu'))->toBe('marca/menu-a.png')
        ->and(Apariencia::leer()['version'])->toBe(38)
        ->and(Ajuste::leer(Apariencia::CLAVE))->toBe($valor); // leer no escribe

    // Primer cambio: se convierte al formato nuevo, sin perder logos ni colores, y la versión anterior queda en el historial.
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.tamano', 'menu'), ['tamano' => 120])->assertSessionHasNoErrors();
    $guardado = Ajuste::leer(Apariencia::CLAVE);
    expect($guardado['activo'])->toBe('actual')
        ->and($guardado['perfiles']['actual']['logos']['menu'])->toBe(['fuente' => 'archivo', 'ruta' => 'marca/menu-a.png'])
        ->and($guardado['perfiles']['actual']['colores'])->toBe(Apariencia::COLORES_MARCA)
        ->and($guardado['perfiles']['actual']['tamanos']['menu'])->toBe(120)
        ->and($guardado['historial'])->toHaveCount(1)
        ->and($guardado['version'])->toBe(39)
        ->and(Storage::disk('local')->allFiles('marca'))->toHaveCount(3);
});

test('sin configuración: logos oficiales predeterminados, colores originales y nada inyectado', function () {
    $f = Apariencia::paraFrontend();
    expect(Apariencia::estilo())->toBe('')
        ->and($f['logos']['menu']['claro'])->toEndWith('/marca/mobil-xpress/horizontal-1-color.svg')
        ->and($f['logos']['menu']['oscuro'])->toEndWith('/marca/mobil-xpress/horizontal-1-color-oscuro.svg')
        ->and($f['logos']['compacto']['claro'])->toEndWith('/marca/mobil-xpress/iso-color.svg')
        ->and($f['logos']['comprobante']['oscuro'])->toBe($f['logos']['comprobante']['claro'])
        ->and(Ajuste::leer(Apariencia::CLAVE))->toBeNull();
});

test('logo oficial: se elige forma y versión; en oscuro usa su par y en comprobantes siempre la clara', function () {
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.oficial', 'menu'), ['forma' => 'vertical', 'variante' => 'monocromo'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.oficial', 'comprobante'), ['forma' => 'principal', 'variante' => 'color'])->assertSessionHasNoErrors();
    Apariencia::olvidar();
    $logos = Apariencia::paraFrontend()['logos'];
    expect($logos['menu']['claro'])->toEndWith('vertical-negro.svg')->and($logos['menu']['oscuro'])->toEndWith('vertical-blanco.svg')
        ->and($logos['comprobante']['claro'])->toEndWith('principal-color.svg')->and($logos['comprobante']['oscuro'])->toEndWith('principal-color.svg')
        ->and(Apariencia::logoUrl('comprobante'))->toEndWith('principal-color.svg');

    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.oficial', 'menu'), ['forma' => 'otra', 'variante' => 'color'])->assertSessionHasErrors('forma');
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.oficial', 'menu'), ['forma' => 'iso', 'variante' => 'rosa'])->assertSessionHasErrors('variante');
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.oficial', 'otro'), ['forma' => 'iso', 'variante' => 'color'])->assertNotFound();
});

test('imagen propia y tamaño: se validan, se muestran y vuelven al predeterminado', function () {
    $this->actingAs($this->admin)->post(route('panel.ajustes.logo', 'compacto'), ['logo' => UploadedFile::fake()->createWithContent('iso.png', p02Png(64, 64))])
        ->assertSessionHasNoErrors();
    $ruta = Apariencia::rutaLogo('compacto');
    Storage::disk('local')->assertExists($ruta);
    $logo = Apariencia::paraFrontend()['logos']['compacto'];
    expect($logo['fuente'])->toBe('archivo')->and($logo['claro'])->toBe($logo['oscuro']);
    $this->actingAs($this->admin)->get($logo['claro'])->assertOk();

    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.tamano', 'compacto'), ['tamano' => 130])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.tamano', 'compacto'), ['tamano' => 300])->assertSessionHasErrors('tamano');
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.tamano', 'compacto'), ['tamano' => 10])->assertSessionHasErrors('tamano');
    Apariencia::olvidar();
    expect(Apariencia::logoTamano('compacto'))->toBe(130);

    $this->actingAs($this->admin)->delete(route('panel.ajustes.logo.quitar', 'compacto'))->assertSessionHasNoErrors();
    Apariencia::olvidar();
    expect(Apariencia::rutaLogo('compacto'))->toBeNull()->and(Apariencia::logoTamano('compacto'))->toBe(100)
        ->and(Apariencia::logoUrl('compacto'))->toEndWith('iso-color.svg');
});

test('colores: modo oscuro con escala propia y acento legible; el cálculo coincide con la vista previa', function () {
    // Valores de referencia: resources/js/lib/tema.ts tiene que dar exactamente lo mismo.
    expect(ColorMarca::principalOscuro('#0c0a60'))->toBe('#636299')
        ->and(ColorMarca::principalOscuro('#465fff'))->toBe('#465fff')
        ->and(ColorMarca::textoLegible('#16e976', '#ffffff'))->toBe('#0c8242')
        ->and(ColorMarca::textoLegible('#16e976', ColorMarca::SUPERFICIE_OSCURA))->toBe('#16e976')
        ->and(ColorMarca::textoLegible('#fb6514', '#ffffff'))->toBe('#bf4d0f')
        ->and(round(ColorMarca::contraste('#636299', '#ffffff'), 1))->toBeGreaterThanOrEqual(4.5)
        ->and(round(ColorMarca::contraste('#636299', ColorMarca::SUPERFICIE_OSCURA), 1))->toBeGreaterThanOrEqual(3.0);

    $this->actingAs($this->admin)->put(route('panel.ajustes.colores'), Apariencia::COLORES_MARCA)->assertSessionHasNoErrors();
    Apariencia::olvidar();
    $estilo = Apariencia::estilo();
    expect($estilo)->toContain(':root{--color-brand-500:#0c0a60')
        ->toContain('html.dark{--color-brand-500:#636299')
        ->toContain('--color-secundario:#022e4b')
        ->toContain('--color-acento:#16e976;--color-acento-texto:#0c8242')
        ->toContain('html.dark{')->toContain('--color-acento-texto:#16e976')
        ->not->toContain('--color-red')->not->toContain('--color-green');
    // La página la imprime en el <head> para todos (también tras cerrar sesión y entrar con otro usuario).
    auth()->logout();
    $otro = e17Usuario('vendedor');
    $this->actingAs($otro)->get(route('panel'))->assertOk()->assertSee('html.dark{--color-brand-500:#636299', false);
});

test('configuraciones: crear, duplicar, renombrar, activar, editar sin activar y eliminar', function () {
    $this->actingAs($this->admin)->put(route('panel.ajustes.colores'), Apariencia::COLORES_MARCA);
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'Fiestas'])->assertSessionHasNoErrors();
    $fiestas = collect(p02Estado()['perfiles'])->search(fn ($p) => $p['nombre'] === 'Fiestas');
    expect($fiestas)->toBeString()->and(p02Estado()['perfiles'][$fiestas]['colores'])->toBe(Apariencia::COLORES_ORIGINALES);

    // Nombre repetido (sin distinguir mayúsculas) → error.
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'fiestas'])->assertSessionHasErrors('nombre');

    // Duplicar copia todo.
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'Mobil Xpress', 'copiar_de' => 'actual'])->assertSessionHasNoErrors();
    $copia = collect(p02Estado()['perfiles'])->search(fn ($p) => $p['nombre'] === 'Mobil Xpress');
    expect(p02Estado()['perfiles'][$copia]['colores'])->toBe(Apariencia::COLORES_MARCA);

    // Editar una configuración que no está activa no cambia lo que ve el sistema.
    $this->actingAs($this->admin)->put(route('panel.ajustes.colores'), ['principal' => '#b91c1c', 'secundario' => '#1d2939', 'acento' => '#fb6514', 'perfil' => $fiestas])
        ->assertSessionHasNoErrors();
    Apariencia::olvidar();
    expect(Apariencia::leer()['colores'])->toBe(Apariencia::COLORES_MARCA)->and(Apariencia::estilo())->not->toContain('#b91c1c');

    // Activar: todo el sistema pasa a usarla.
    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.activar', $fiestas))->assertSessionHasNoErrors();
    Apariencia::olvidar();
    expect(Apariencia::leer()['colores']['principal'])->toBe('#b91c1c')->and(Apariencia::estilo())->toContain('--color-brand-500:#b91c1c')
        ->and(Apariencia::paraFrontend()['perfil']['nombre'])->toBe('Fiestas');

    // Renombrar.
    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.renombrar', $fiestas), ['nombre' => 'Fiestas 2026'])->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.renombrar', $fiestas), ['nombre' => 'Mobil Xpress'])->assertSessionHasErrors('nombre');
    expect(p02Estado()['perfiles'][$fiestas]['nombre'])->toBe('Fiestas 2026');

    // La activa no se elimina; otra sí (con su historial).
    $this->actingAs($this->admin)->delete(route('panel.ajustes.marcas.destroy', $fiestas))->assertSessionHasErrors('perfil');
    $this->actingAs($this->admin)->delete(route('panel.ajustes.marcas.destroy', 'actual'))->assertSessionHasNoErrors();
    expect(p02Estado()['perfiles'])->toHaveCount(2)->toHaveKey($fiestas)->not->toHaveKey('actual')
        ->and(collect(p02Estado()['historial'])->pluck('perfil')->unique()->all())->not->toContain('actual');

    // Perfiles inexistentes.
    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.activar', 'pnoexiste'))->assertNotFound();
    $this->actingAs($this->admin)->put(route('panel.ajustes.colores'), Apariencia::COLORES_MARCA + ['perfil' => 'pnoexiste'])->assertSessionHasErrors('perfil');
});

test('versiones: se vuelve a una anterior y la actual queda en el historial', function () {
    $this->actingAs($this->admin)->put(route('panel.ajustes.colores'), Apariencia::COLORES_MARCA);
    $this->actingAs($this->admin)->put(route('panel.ajustes.colores'), ['principal' => '#000000', 'secundario' => '#000000', 'acento' => '#000000']);
    $historial = p02Estado()['historial'];
    expect($historial)->toHaveCount(2);
    $conMarca = collect($historial)->first(fn ($h) => $h['datos']['colores'] === Apariencia::COLORES_MARCA);

    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.version', $conMarca['id']))->assertSessionHasNoErrors();
    Apariencia::olvidar();
    expect(Apariencia::leer()['colores'])->toBe(Apariencia::COLORES_MARCA)
        ->and(collect(p02Estado()['historial'])->pluck('datos.colores.principal')->all())->toContain('#000000');
    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.version', 'hnoexiste'))->assertNotFound();
});

test('archivos subidos: se comparten entre configuraciones y se borran recién cuando nadie los usa', function () {
    $this->actingAs($this->admin)->post(route('panel.ajustes.logo', 'menu'), ['logo' => UploadedFile::fake()->createWithContent('a.png', p02Png(64, 32))]);
    $ruta = Apariencia::rutaLogo('menu');
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'Copia', 'copiar_de' => 'actual']);
    $copia = collect(p02Estado()['perfiles'])->search(fn ($p) => $p['nombre'] === 'Copia');

    // La vista previa de otra configuración sirve su logo propio.
    $this->actingAs($this->admin)->get(route('panel.marca.logo', ['tipo' => 'menu', 'perfil' => $copia]))->assertOk();
    $this->actingAs($this->admin)->get(route('panel.marca.logo', ['tipo' => 'menu', 'perfil' => 'pnoexiste']))->assertNotFound();

    $this->actingAs($this->admin)->delete(route('panel.ajustes.marcas.destroy', $copia));
    Storage::disk('local')->assertExists($ruta); // la activa lo sigue usando

    // Cuando el historial ya no lo guarda y ningún perfil lo usa, se borra.
    $this->actingAs($this->admin)->delete(route('panel.ajustes.logo.quitar', 'menu'));
    for ($i = 0; $i < Apariencia::HISTORIAL_POR_PERFIL; $i++) {
        $this->actingAs($this->admin)->put(route('panel.ajustes.logo.tamano', 'menu'), ['tamano' => 60 + $i * 5]);
    }
    Storage::disk('local')->assertMissing($ruta);
});

test('permisos: sin "ajustes.sistema" no se toca la identidad; el programador puede todo', function () {
    $vendedor = e17Usuario('vendedor');
    $rutas = [
        ['put', route('panel.ajustes.logo.oficial', 'menu'), ['forma' => 'iso', 'variante' => 'color']],
        ['put', route('panel.ajustes.logo.tamano', 'menu'), ['tamano' => 100]],
        ['post', route('panel.ajustes.marcas.store'), ['nombre' => 'X']],
        ['put', route('panel.ajustes.marcas.renombrar', 'actual'), ['nombre' => 'X']],
        ['put', route('panel.ajustes.marcas.activar', 'actual'), []],
        ['delete', route('panel.ajustes.marcas.destroy', 'actual'), []],
        ['put', route('panel.ajustes.marcas.version', 'h1'), []],
    ];
    foreach ($rutas as [$metodo, $url, $datos]) {
        $this->actingAs($vendedor)->{$metodo}($url, $datos)->assertForbidden();
    }
    expect(Ajuste::leer(Apariencia::CLAVE))->toBeNull();

    expect($this->admin->can('ajustes.sistema'))->toBeTrue();
    $this->actingAs($this->admin)->get(route('panel.ajustes'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('apariencia.activo', 'actual')->has('apariencia.perfiles', 1)->has('apariencia.oficiales.iso.color'));
});

test('comprobantes: usan el logo de comprobantes de la configuración activa', function () {
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.oficial', 'comprobante'), ['forma' => 'horizontal-2', 'variante' => 'color']);
    Apariencia::olvidar();
    expect(Apariencia::logoUrl('comprobante'))->toEndWith('horizontal-2-color.svg');
    $this->actingAs($this->admin)->get(route('panel'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('apariencia.logos.comprobante.claro', Apariencia::logoUrl('comprobante')));
});

// ------------------------------------------------------------------ La clínica del Celular

test('marca La clínica: archivos del logo presentes y PNG reales', function () {
    foreach (['horizontal-claro', 'horizontal-oscuro', 'iso-claro', 'iso-oscuro'] as $archivo) {
        $ruta = public_path("marca/la-clinica/{$archivo}.png");
        expect(is_file($ruta))->toBeTrue("Falta {$ruta}")
            ->and(substr((string) file_get_contents($ruta), 0, 8))->toBe("\x89PNG\r\n\x1a\n");
    }
    expect(Apariencia::PLANTILLAS)->toHaveKeys(['mobil-xpress', 'la-clinica']);
});

test('marca La clínica: se crea desde la plantilla, se activa, cambia nombre y vuelve a Mobil Xpress', function () {
    $coloresAntes = Apariencia::leer()['colores'];
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'La clínica del Celular', 'plantilla' => 'la-clinica'])
        ->assertSessionHasNoErrors();
    $clinica = collect(p02Estado()['perfiles'])->search(fn ($p) => $p['nombre'] === 'La clínica del Celular');
    $perfil = p02Estado()['perfiles'][$clinica];
    expect($perfil['colores'])->toBe(Apariencia::PLANTILLAS['la-clinica']['colores'])
        ->and($perfil['nombre_comercial'])->toBe('La clínica del Celular')
        ->and($perfil['logos']['menu']['marca'] ?? null)->toBe('la-clinica');

    // Plantilla desconocida o junto con «copiar de»: error.
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'X', 'plantilla' => 'otra'])->assertSessionHasErrors('plantilla');
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'Y', 'plantilla' => 'la-clinica', 'copiar_de' => 'actual'])
        ->assertSessionHasErrors('plantilla');

    // Antes de activarla, el sistema sigue con Mobil Xpress.
    Apariencia::olvidar();
    expect(Apariencia::nombreComercialActivo())->toBeNull();

    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.activar', $clinica))->assertSessionHasNoErrors();
    Apariencia::olvidar();
    expect(Apariencia::nombreComercialActivo())->toBe('La clínica del Celular')
        ->and(Apariencia::paraFrontend()['logos']['menu']['claro'])->toContain('marca/la-clinica/horizontal-')
        ->and(Apariencia::estilo())->toContain('#e65e11');

    // El nombre del negocio de la configuración llega a los comprobantes.
    expect(Negocio::nombreComercial())->toBe('La clínica del Celular');
    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.nombre-comercial', $clinica), ['nombre_comercial' => 'La Clínica del Celular · Centro'])
        ->assertSessionHasNoErrors();
    Apariencia::olvidar();
    expect(Negocio::nombreComercial())->toBe('La Clínica del Celular · Centro');
    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.nombre-comercial', $clinica), ['nombre_comercial' => str_repeat('a', 81)])
        ->assertSessionHasErrors('nombre_comercial');

    // Un logo oficial de otra marca dentro de la misma configuración.
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.oficial', 'compacto'), ['marca' => 'la-clinica', 'forma' => 'iso', 'variante' => 'color', 'perfil' => $clinica])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.oficial', 'compacto'), ['marca' => 'la-clinica', 'forma' => 'vertical', 'variante' => 'color', 'perfil' => $clinica])
        ->assertSessionHasErrors('forma');
    $this->actingAs($this->admin)->put(route('panel.ajustes.logo.oficial', 'compacto'), ['marca' => 'otra', 'forma' => 'iso', 'variante' => 'color', 'perfil' => $clinica])
        ->assertSessionHasErrors('marca');

    // Volver a Mobil Xpress: la configuración original sigue intacta.
    $original = collect(p02Estado()['perfiles'])->search(fn ($p) => $p['nombre'] !== 'La clínica del Celular');
    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.activar', $original))->assertSessionHasNoErrors();
    Apariencia::olvidar();
    expect(Apariencia::leer()['colores'])->toBe($coloresAntes)
        ->and(Apariencia::nombreComercialActivo())->toBeNull()
        ->and(Apariencia::paraFrontend()['logos']['menu']['claro'])->toContain('marca/mobil-xpress/');
});

test('marca La clínica: solo quien administra el sistema puede crearla o cambiar el nombre', function () {
    $vendedor = e17Usuario('vendedor');
    $this->actingAs($vendedor)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'La clínica', 'plantilla' => 'la-clinica'])->assertForbidden();
    $actual = array_key_first(p02Estado()['perfiles']);
    $this->actingAs($vendedor)->put(route('panel.ajustes.marcas.nombre-comercial', $actual), ['nombre_comercial' => 'X'])->assertForbidden();
});

// ------------------------------------------------------------------ Identidades predeterminadas

test('identidades predeterminadas: Mobil Xpress y La clínica siempre disponibles, sin escribir la base', function () {
    // Base sin configuración guardada (como recién instalada o después de reiniciar).
    expect(Ajuste::query()->where('clave', 'apariencia')->exists())->toBeFalse();
    Apariencia::olvidar();
    $catalogo = collect(Apariencia::paraAjustes()['catalogo_plantillas'])->keyBy('clave');

    expect($catalogo->keys()->all())->toBe(['mobil-xpress', 'la-clinica'])
        ->and($catalogo['la-clinica']['nombre_comercial'])->toBe('La clínica del Celular')
        ->and($catalogo['la-clinica']['colores'])->toBe(['principal' => '#0b2043', 'secundario' => '#0b2043', 'acento' => '#e65e11'])
        ->and($catalogo['la-clinica']['logo_menu']['claro'])->toContain('marca/la-clinica/horizontal-claro.png')
        ->and($catalogo['mobil-xpress']['colores'])->toBe(Apariencia::COLORES_MARCA)
        ->and($catalogo['mobil-xpress']['logo_menu']['claro'])->toContain('marca/mobil-xpress/')
        ->and($catalogo['la-clinica']['creadas'])->toBe([]);
    // Leer el catálogo no guarda nada.
    expect(Ajuste::query()->where('clave', 'apariencia')->exists())->toBeFalse();

    // También en la pantalla de Ajustes.
    $this->actingAs($this->admin)->get(route('panel.ajustes'))->assertOk()
        ->assertInertia(fn ($p) => $p->has('apariencia.catalogo_plantillas', 2)
            ->where('apariencia.catalogo_plantillas.1.nombre', 'La clínica del Celular'));
});

test('identidades predeterminadas: cada plantilla crea una configuración independiente que no se activa', function () {
    $activaAntes = p02Estado()['activo'];
    $coloresActivos = Apariencia::leer()['colores'];

    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'Mobil Xpress', 'plantilla' => 'mobil-xpress'])
        ->assertSessionHasNoErrors()->assertSessionHas('success', fn ($m) => str_contains($m, 'No está activa'));
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'La clínica del Celular', 'plantilla' => 'la-clinica'])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'La clínica del Celular 2', 'plantilla' => 'la-clinica'])
        ->assertSessionHasNoErrors();

    $estado = p02Estado();
    $id = fn (string $nombre) => collect($estado['perfiles'])->search(fn ($p) => $p['nombre'] === $nombre);
    [$mx, $lc, $lc2] = [$id('Mobil Xpress'), $id('La clínica del Celular'), $id('La clínica del Celular 2')];

    // Ninguna se activó; la activa sigue igual.
    expect($estado['activo'])->toBe($activaAntes)
        ->and(Apariencia::leer()['colores'])->toBe($coloresActivos)
        ->and($estado['perfiles'][$mx]['plantilla'])->toBe('mobil-xpress')
        ->and($estado['perfiles'][$lc]['plantilla'])->toBe('la-clinica')
        ->and($estado['perfiles'][$mx]['colores'])->toBe(Apariencia::COLORES_MARCA);

    // Editar una no cambia las otras (ni la plantilla).
    $this->actingAs($this->admin)->put(route('panel.ajustes.colores'), ['principal' => '#b91c1c', 'secundario' => '#1d2939', 'acento' => '#fb6514', 'perfil' => $lc])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.nombre-comercial', $lc), ['nombre_comercial' => 'Sucursal Norte'])->assertSessionHasNoErrors();
    $estado = p02Estado();
    expect($estado['perfiles'][$lc]['colores']['principal'])->toBe('#b91c1c')
        ->and($estado['perfiles'][$lc2]['colores']['principal'])->toBe('#0b2043')
        ->and($estado['perfiles'][$lc2]['nombre_comercial'])->toBe('La clínica del Celular')
        ->and($estado['perfiles'][$mx]['colores'])->toBe(Apariencia::COLORES_MARCA)
        ->and(Apariencia::PLANTILLAS['la-clinica']['colores']['principal'])->toBe('#0b2043')
        ->and($estado['activo'])->toBe($activaAntes);

    // El catálogo muestra qué configuraciones salieron de cada plantilla; duplicar no hereda el origen.
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'Copia', 'copiar_de' => $lc])->assertSessionHasNoErrors();
    Apariencia::olvidar();
    $catalogo = collect(Apariencia::paraAjustes()['catalogo_plantillas'])->keyBy('clave');
    expect(collect($catalogo['la-clinica']['creadas'])->pluck('nombre')->sort()->values()->all())->toBe(['La clínica del Celular', 'La clínica del Celular 2'])
        ->and(collect($catalogo['mobil-xpress']['creadas'])->pluck('nombre')->all())->toBe(['Mobil Xpress']);
});

test('identidades predeterminadas: los comprobantes usan el nombre y el logo de la identidad activa', function () {
    $orden = e17Orden($this->admin);
    $negocio = Negocio::leer()['nombre_comercial'];

    // Mobil Xpress (activa): nombre de Negocio y logo de Mobil Xpress.
    $this->actingAs($this->admin)->post(route('panel.ajustes.marcas.store'), ['nombre' => 'La clínica del Celular', 'plantilla' => 'la-clinica']);
    $this->actingAs($this->admin)->get(route('panel.ordenes.comprobante', [$orden, 'recepcion']))->assertOk()
        ->assertInertia(fn ($p) => $p->where('taller.nombre', $negocio)
            ->where('logo', fn ($u) => str_contains($u, 'marca/mobil-xpress/'))
            ->where('apariencia.nombre_comercial', $negocio));

    // Al activar La clínica: su nombre y su logo, también en el resto de la interfaz.
    $lc = collect(p02Estado()['perfiles'])->search(fn ($p) => $p['nombre'] === 'La clínica del Celular');
    $this->actingAs($this->admin)->put(route('panel.ajustes.marcas.activar', $lc))->assertSessionHasNoErrors();
    Apariencia::olvidar();
    $this->actingAs($this->admin)->get(route('panel.ordenes.comprobante', [$orden, 'recepcion']))->assertOk()
        ->assertInertia(fn ($p) => $p->where('taller.nombre', 'La clínica del Celular')
            ->where('logo', fn ($u) => str_contains($u, 'marca/la-clinica/horizontal-claro.png'))
            ->where('apariencia.nombre_comercial', 'La clínica del Celular')
            ->where('apariencia.logos.menu.claro', fn ($u) => str_contains($u, 'marca/la-clinica/')));
});
