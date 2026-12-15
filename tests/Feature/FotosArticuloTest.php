<?php

/** Fotos opcionales de los artículos del inventario: carga, principal, quitar, permisos y base sin migrar. */

use App\Models\ArticuloFoto;
use App\Models\ArticuloInventario;
use App\Models\User;
use App\Support\Esquema\ArticuloFotos;
use App\Support\Inventario\FotosArticulo;
use App\Support\Inventario\ImportadorHerramientas;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->sinRolImplicito();
    Storage::fake('local');
    ArticuloFotos::olvidar();
    $this->admin = e17Usuario('admin_programador');
    $this->articulo = faArticulo('Alcohol isopropílico');
});

afterEach(function () {
    ArticuloFotos::olvidar();
    ImportadorHerramientas::usarCarpetas(null);
});

function faArticulo(string $nombre): ArticuloInventario
{
    return ArticuloInventario::create(['categoria' => 'otro', 'modelo' => $nombre, 'precio_venta' => 1000, 'stock' => 1, 'stock_minimo' => 0, 'en_camino' => 0, 'activo' => true]);
}

/** PNG real de 1×1: esta instalación de PHP no tiene GD para generar imágenes de prueba. */
function faFoto(string $nombre = 'foto.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($nombre, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
}

function faSubir(User $u, ArticuloInventario $a, array $fotos): mixed
{
    return test()->actingAs($u)->from(route('panel.inventario.edit', $a))->post(route('panel.inventario.fotos.store', $a), ['fotos' => $fotos]);
}

test('sin fotos el artículo se crea y se lista como siempre', function () {
    $this->actingAs($this->admin)->post(route('panel.inventario.store'), [
        'categoria' => 'otro', 'nombre' => 'Cinta', 'precio_venta' => 10, 'stock' => 0, 'stock_minimo' => 0, 'en_camino' => 0,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->get(route('panel.inventario', ['clasificacion' => 'otros']))
        ->assertInertia(fn (Assert $p) => $p->has('articulos.data', 2)->where('articulos.data.0.fotos', []));
    expect(ArticuloFoto::count())->toBe(0);
});

test('un artículo nuevo se guarda con las fotos elegidas y la primera es la principal', function () {
    $this->actingAs($this->admin)->post(route('panel.inventario.store'), [
        'categoria' => 'otro', 'nombre' => 'Cinta', 'precio_venta' => 10, 'stock' => 0, 'stock_minimo' => 0, 'en_camino' => 0,
        'fotos' => [faFoto('a.png'), faFoto('b.png')],
    ])->assertSessionHasNoErrors();

    $fotos = ArticuloFoto::orderBy('orden')->get();
    expect($fotos->pluck('nombre_original')->all())->toBe(['a.png', 'b.png'])
        ->and($fotos->pluck('principal')->all())->toBe([true, false])
        ->and($fotos[0]->articulo_inventario_id)->toBe(ArticuloInventario::where('modelo', 'Cinta')->value('id'));
    Storage::disk('local')->assertExists($fotos->pluck('ruta')->all());
});

test('si una foto del alta no es válida no se crea el artículo', function () {
    // Archivo real: el simulado de Laravel deduce el tipo por el nombre y no por el contenido.
    $texto = tempnam(sys_get_temp_dir(), 'foto');
    File::put($texto, 'esto no es una imagen');
    $this->actingAs($this->admin)->post(route('panel.inventario.store'), [
        'categoria' => 'otro', 'nombre' => 'Cinta', 'precio_venta' => 10, 'stock' => 0, 'stock_minimo' => 0, 'en_camino' => 0,
        'fotos' => [new UploadedFile($texto, 'nota.jpg', 'image/jpeg', null, true)],
    ])->assertSessionHasErrors('fotos.0');
    File::delete($texto);

    expect(ArticuloInventario::where('modelo', 'Cinta')->exists())->toBeFalse();
});

test('el listado y el formulario reciben las fotos con la principal primero', function () {
    faSubir($this->admin, $this->articulo, [faFoto(), faFoto()])->assertSessionHasNoErrors();
    $segunda = ArticuloFoto::orderByDesc('orden')->first();

    $this->put(route('panel.inventario.fotos.principal', [$this->articulo, $segunda->id]))->assertSessionHasNoErrors();

    expect(ArticuloFoto::where('principal', true)->pluck('id')->all())->toBe([$segunda->id]);
    $this->get(route('panel.inventario', ['clasificacion' => 'otros']))
        ->assertInertia(fn (Assert $p) => $p->has('articulos.data.0.fotos', 2)->where('articulos.data.0.fotos.0.id', $segunda->id));
    $this->get(route('panel.inventario.edit', $this->articulo))
        ->assertInertia(fn (Assert $p) => $p->where('max_fotos', 5)->where('fotos.0.id', $segunda->id)->where('fotos.0.principal', true));
});

test('no admite más de cinco fotos por artículo ni deja archivos sueltos', function () {
    faSubir($this->admin, $this->articulo, [faFoto(), faFoto(), faFoto(), faFoto()])->assertSessionHasNoErrors();

    faSubir($this->admin, $this->articulo, [faFoto(), faFoto()])->assertSessionHasErrors('fotos');

    expect(ArticuloFoto::count())->toBe(4)->and(Storage::disk('local')->allFiles())->toHaveCount(4);
});

test('al quitar la principal pasa a serlo la siguiente y se borra el archivo', function () {
    faSubir($this->admin, $this->articulo, [faFoto(), faFoto()]);
    [$primera, $segunda] = ArticuloFoto::orderBy('orden')->get()->all();

    $this->delete(route('panel.inventario.fotos.destroy', [$this->articulo, $primera->id]))->assertSessionHasNoErrors();

    expect(ArticuloFoto::pluck('principal', 'id')->all())->toBe([$segunda->id => true]);
    Storage::disk('local')->assertMissing($primera->ruta);
    Storage::disk('local')->assertExists($segunda->ruta);
});

test('rechaza archivos que no son fotos', function () {
    faSubir($this->admin, $this->articulo, [UploadedFile::fake()->create('lista.pdf', 10, 'application/pdf')])->assertSessionHasErrors('fotos.0');

    expect(ArticuloFoto::count())->toBe(0);
});

test('una foto solo se ve o cambia desde su propio artículo', function () {
    faSubir($this->admin, $this->articulo, [faFoto()]);
    $foto = ArticuloFoto::sole();
    $otro = faArticulo('Otro');

    $this->get(route('panel.inventario.fotos.show', [$this->articulo, $foto->id]))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get(route('panel.inventario.fotos.show', [$otro, $foto->id]))->assertNotFound();
    $this->put(route('panel.inventario.fotos.principal', [$otro, $foto->id]))->assertNotFound();
    $this->delete(route('panel.inventario.fotos.destroy', [$otro, $foto->id]))->assertNotFound();
    expect(ArticuloFoto::count())->toBe(1);
});

test('ver exige inventario.ver y cambiar exige inventario.editar', function () {
    faSubir($this->admin, $this->articulo, [faFoto()]);
    $foto = ArticuloFoto::sole();
    $ver = route('panel.inventario.fotos.show', [$this->articulo, $foto->id]);
    $lector = e17Usuario('vendedor');
    expect($lector->can('inventario.ver'))->toBeTrue()->and($lector->can('inventario.editar'))->toBeFalse();

    $this->actingAs($lector)->get($ver)->assertOk();
    faSubir($lector, $this->articulo, [faFoto()])->assertForbidden();
    $this->put(route('panel.inventario.fotos.principal', [$this->articulo, $foto->id]))->assertForbidden();
    $this->delete(route('panel.inventario.fotos.destroy', [$this->articulo, $foto->id]))->assertForbidden();

    $this->actingAs(e17Usuario(null))->get($ver)->assertForbidden();
    auth()->logout();
    $this->get($ver)->assertRedirect(route('login'));
    expect(ArticuloFoto::count())->toBe(1);
});

test('sin la migración el inventario funciona como antes, sin fotos', function () {
    Schema::drop('articulo_fotos');
    ArticuloFotos::olvidar();

    $this->actingAs($this->admin)->get(route('panel.inventario', ['clasificacion' => 'otros']))
        ->assertOk()->assertInertia(fn (Assert $p) => $p->where('articulos.data.0.fotos', []));
    $this->get(route('panel.inventario.edit', $this->articulo))->assertInertia(fn (Assert $p) => $p->where('max_fotos', null));
    $this->get(route('panel.inventario.fotos.show', [$this->articulo, 1]))->assertNotFound();
});

test('las fotos de la importación de herramientas se suman una sola vez y el original queda', function () {
    $carpeta = sys_get_temp_dir().'/mobilpro-fotos-'.uniqid();
    ImportadorHerramientas::usarCarpetas($carpeta, $carpeta);
    $original = $carpeta.'/'.(Str::slug((string) DB::connection()->getDatabaseName(), '_') ?: 'base').'/'.$this->articulo->id.'.png';
    File::ensureDirectoryExists(dirname($original));
    File::put($original, faFoto()->getContent());

    try {
        $this->artisan('inventario:fotos-importadas', ['--dry-run' => true])->expectsOutputToContain('Se sumarían 1')->assertSuccessful();
        expect(ArticuloFoto::count())->toBe(0);

        $this->artisan('inventario:fotos-importadas')->expectsOutputToContain('Se sumaron 1')->assertSuccessful();
        $this->artisan('inventario:fotos-importadas')->expectsOutputToContain('Se sumaron 0')->assertSuccessful();

        expect(ArticuloFoto::sole()->principal)->toBeTrue()
            ->and(File::exists($original))->toBeTrue()
            ->and(FotosArticulo::deArticulos([$this->articulo->id])[$this->articulo->id])->toHaveCount(1);
    } finally {
        File::deleteDirectory($carpeta);
    }
});
