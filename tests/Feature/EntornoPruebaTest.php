<?php

/**
 * Elección de la base de datos: para todo el sistema o solo para el Programador, y base PRUEBA (copia de la real).
 */

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\User;
use App\Support\Demo\BarreraReal;
use App\Support\Demo\CopiaReal;
use App\Support\Demo\Entorno;
use App\Support\Demo\EscrituraBloqueada;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

class TrabajoEnPrueba implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Cliente::create(['nombre' => 'Trabajo', 'apellido' => 'Prueba']);
    }
}

beforeEach(function () {
    $this->sinRolImplicito();
    Storage::fake('local');
    $this->admin = e17Usuario('admin_programador');
    $this->vendedor = e17Usuario('vendedor');
});

function enPrueba(string $tabla): int
{
    return DB::connection('prueba')->table($tabla)->count();
}

function enReal(string $tabla): int
{
    return DB::connection(ModoDemo::conexionReal())->table($tabla)->count();
}

function datosCliente(string $apellido): array
{
    return ['nombre' => 'Ana', 'apellido' => $apellido, 'categoria' => 'minorista', 'telefono' => '3511234567'];
}

test('la copia trae los datos y los archivos de la real, queda fechada y auditada', function () {
    Cliente::create(['nombre' => 'Ana', 'apellido' => 'Real']);
    Storage::disk('local')->put('ordenes/1/a.jpg', 'foto');

    $this->actingAs($this->admin)->post(route('panel.ajustes.simulacion.copia'))->assertSessionHasNoErrors()->assertSessionHas('success');

    expect(enPrueba('clientes'))->toBe(1)
        ->and(enPrueba('users'))->toBe(enReal('users'))
        ->and(Storage::disk('local')->get(CopiaReal::carpeta().'/ordenes/1/a.jpg'))->toBe('foto')
        ->and(CopiaReal::verificada())->toBeTrue()
        ->and(Auditoria::where('accion', 'entorno.copia')->count())->toBe(1);
    $this->actingAs($this->admin)->get(route('panel.ajustes.preferencias'))->assertInertia(fn (Assert $p) => $p
        ->where('bases.sistema', 'produccion')->where('bases.propia', null)->where('bases.opciones.2', ['clave' => 'prueba', 'nombre' => 'PRUEBA', 'disponible' => true, 'pendientes' => 0]));
});

test('volver a copiar reemplaza lo cargado en PRUEBA', function () {
    CopiaReal::copiar();
    ModoDemo::usar(fn () => Cliente::create(['nombre' => 'De', 'apellido' => 'Ensayo']), Entorno::PRUEBA);
    expect(enPrueba('clientes'))->toBe(1);

    CopiaReal::copiar();
    expect(enPrueba('clientes'))->toBe(0)
        ->and(Storage::disk('local')->directories('prueba'))->toBe([CopiaReal::carpeta()]);
});

test('solo el Programador elige la base o hace la copia', function (string $rol) {
    $u = e17Usuario($rol);
    $this->actingAs($u)->put(route('panel.ajustes.simulacion'), ['alcance' => 'sistema', 'entorno' => 'produccion'])->assertForbidden();
    $this->actingAs($u)->post(route('panel.ajustes.simulacion.copia'))->assertForbidden();
    $this->actingAs($u)->get(route('panel.ajustes.preferencias'))->assertInertia(fn (Assert $p) => $p->where('bases', null));
    expect(CopiaReal::fecha())->toBeNull();

    // Una preferencia escrita a mano no lo cambia de base.
    $u->forceFill(['preferencias' => ['entorno' => 'prueba']])->save();
    expect(Entorno::de($u->fresh()))->toBe(Entorno::PRODUCCION);
})->with(['socio', 'vendedor', 'tecnico', 'asistente']);

test('la base de todo el sistema alcanza al personal, y la propia del Programador manda sobre ella', function () {
    CopiaReal::copiar();
    $elegir = fn (array $datos) => $this->actingAs($this->admin->fresh())->put(route('panel.ajustes.simulacion'), $datos)->assertSessionHasNoErrors();

    $elegir(['alcance' => 'propio', 'entorno' => 'produccion']);
    $elegir(['alcance' => 'sistema', 'entorno' => 'prueba']);
    expect(Entorno::de($this->vendedor))->toBe('prueba')->and(Entorno::de($this->admin->fresh()))->toBe('produccion')
        ->and(Auditoria::where('accion', 'entorno.sistema')->sole()->despues)->toBe(['base' => 'prueba']);

    $this->actingAs($this->vendedor)->post(route('panel.clientes.store'), datosCliente('Ensayo'))->assertSessionHasNoErrors();
    $this->actingAs($this->admin->fresh())->post(route('panel.clientes.store'), datosCliente('Verdadera'))->assertSessionHasNoErrors();
    expect(DB::connection('prueba')->table('clientes')->pluck('apellido')->all())->toBe(['Ensayo'])
        ->and(DB::table('clientes')->pluck('apellido')->all())->toBe(['Verdadera']);

    // «La del sistema» vuelve a seguir a la general.
    $elegir(['alcance' => 'propio', 'entorno' => null]);
    expect(Entorno::de($this->admin->fresh()))->toBe('prueba');
    $elegir(['alcance' => 'sistema', 'entorno' => 'produccion']);
    expect(Entorno::de($this->vendedor))->toBe('produccion');
});

test('no se elige una base que no está disponible ni se vuelve a copiar la que usan todos', function () {
    $this->actingAs($this->admin)->put(route('panel.ajustes.simulacion'), ['alcance' => 'sistema', 'entorno' => 'prueba'])->assertSessionHasErrors('entorno');
    expect(Entorno::delSistema())->toBe('produccion');

    CopiaReal::copiar();
    Entorno::elegirDelSistema('prueba', $this->admin);
    $this->actingAs($this->admin)->post(route('panel.ajustes.simulacion.copia'))->assertSessionHasErrors('copia');
});

test('con la base del sistema caída no se pasa a la real', function () {
    Entorno::elegirDelSistema('prueba', $this->admin); // sin copia hecha

    $this->actingAs($this->vendedor)->get(route('panel.clientes.index'))->assertStatus(503)->assertSee('avisale al Programador');
    $this->actingAs($this->vendedor)->postJson(route('panel.clientes.store'), datosCliente('X'))->assertStatus(503);
    $this->actingAs($this->admin)->get(route('panel'))->assertRedirect(route('panel.ajustes.preferencias'));
    $this->actingAs($this->admin)->get(route('panel.ajustes.preferencias'))->assertOk();
    expect(enReal('clientes'))->toBe(0);
});

test('una base con la marca de copia en la real es ambigua y no se usa', function () {
    CopiaReal::copiar();
    DB::table('datos_demo')->insert(['tipo' => 'copia_prueba', 'ref' => 'base', 'registro_id' => 0, 'created_at' => now(), 'updated_at' => now()]);
    expect(CopiaReal::verificada())->toBeFalse();
});

test('borrar una foto en PRUEBA no borra la real, y al salir vuelve el disco de siempre', function () {
    // La ruta guardada en la base es la misma en la real y en la copia.
    $ruta = 'inventario/1/foto.jpg';
    Storage::disk('local')->put($ruta, 'foto');
    CopiaReal::copiar();

    ModoDemo::usar(function () use ($ruta) {
        expect(Storage::disk('local')->get($ruta))->toBe('foto');
        Storage::disk('local')->delete($ruta);
        expect(Storage::disk('local')->exists($ruta))->toBeFalse();
    }, Entorno::PRUEBA);

    expect(Storage::disk('local')->get($ruta))->toBe('foto')
        ->and(Storage::disk('local')->exists(CopiaReal::carpeta().'/inventario/1/foto.jpg'))->toBeFalse();
});

test('una cuenta creada después de la copia puede trabajar en PRUEBA', function () {
    CopiaReal::copiar();
    Entorno::elegirDelSistema('prueba', $this->admin);
    $nueva = e17Usuario('vendedor');

    $this->actingAs($nueva)->post(route('panel.clientes.store'), datosCliente('Nueva'))->assertSessionHasNoErrors();
    expect(DB::connection('prueba')->table('users')->where('id', $nueva->id)->exists())->toBeTrue()->and(enPrueba('clientes'))->toBe(1);
});

test('en PRUEBA la configuración real es de solo lectura y la base real no se escribe', function () {
    CopiaReal::copiar();
    Entorno::elegirDelSistema('prueba', $this->admin);

    $this->actingAs($this->admin)->put(route('panel.ajustes.negocio'), ['nombre' => 'Otro'])->assertSessionHas('error', EscrituraBloqueada::MENSAJE);
    expect(fn () => BarreraReal::durante(fn () => DB::table('clientes')->insert(['nombre' => 'Fuga', 'apellido' => 'Real'])))->toThrow(EscrituraBloqueada::class);
    expect(enReal('clientes'))->toBe(0);
});

test('un trabajo en cola creado en PRUEBA se ejecuta en PRUEBA', function () {
    CopiaReal::copiar();
    config(['queue.default' => 'database']);
    ModoDemo::usar(fn () => Queue::connection('database')->push(new TrabajoEnPrueba), Entorno::PRUEBA);
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

    expect(enPrueba('clientes'))->toBe(1)->and(enReal('clientes'))->toBe(0)->and(DB::getDefaultConnection())->toBe(ModoDemo::conexionReal());
});

test('DEMO también se puede elegir para todo el sistema', function () {
    PreparadorDemo::preparar();
    $this->actingAs($this->admin)->put(route('panel.ajustes.simulacion'), ['alcance' => 'sistema', 'entorno' => 'demo'])->assertSessionHasNoErrors();
    $this->actingAs($this->vendedor)->post(route('panel.clientes.store'), datosCliente('Demo'))->assertSessionHasNoErrors();
    expect(enReal('clientes'))->toBe(0)->and(DB::connection('demo')->table('clientes')->count())->toBe(1);
});

test('las pantallas principales abren en PRUEBA y se identifican', function (string $url) {
    CopiaReal::copiar();
    Entorno::elegirPropio($this->admin, 'prueba');
    $this->actingAs(User::find($this->admin->id))->get($url)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('entorno.clave', 'prueba')->whereType('simulacion.copia', 'string'));
})->with(['/panel', '/panel/ordenes', '/panel/ordenes/nueva', '/panel/ventas', '/panel/clientes', '/panel/inventario', '/panel/tablero', '/panel/analisis',
    '/panel/operaciones', '/panel/finanzas/caja', '/panel/contabilidad', '/panel/usuarios', '/panel/ajustes', '/panel/ajustes/preferencias',
    '/panel/faltantes', '/panel/modulos']);

test('en PRUEBA el reseteo está bloqueado: para empezar de nuevo se vuelve a copiar', function () {
    CopiaReal::copiar();
    Entorno::elegirPropio($this->admin, 'prueba');
    $this->actingAs(User::find($this->admin->id))->get(route('panel.reseteo.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('entorno.tipo', 'prueba')->where('entorno.permitido', false));
});
