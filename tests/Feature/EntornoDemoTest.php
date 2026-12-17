<?php

/**
 * Entorno de trabajo (PRODUCCIÓN / DEMO): selector exclusivo del Programador y aislamiento
 * entre la base real y la de demostración.
 */

use App\Models\Auditoria;
use App\Models\Cliente;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\BarreraReal;
use App\Support\Demo\Entorno;
use App\Support\Demo\EscrituraBloqueada;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Ordenes\TallerOrden;
use App\Support\Ordenes\Tecnicos;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

class TrabajoCreaCliente implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        Cliente::create(['nombre' => 'Trabajo', 'apellido' => 'Cola']);
    }
}

class TrabajoAnidado implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        TrabajoCreaCliente::dispatch();
        Cliente::create(['nombre' => 'Después', 'apellido' => 'Del anidado']);
    }
}

class TrabajoQueFalla implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        throw new RuntimeException('falla');
    }
}

beforeEach(function () {
    $this->sinRolImplicito();
    $this->admin = e17Usuario('admin_programador');
});

function enDemo(User $u): User
{
    PreparadorDemo::preparar();
    $u->forceFill(['preferencias' => ['simulacion' => true]])->save();

    return $u->fresh();
}

function clientesReales(): int
{
    return DB::connection(ModoDemo::conexionReal())->table('clientes')->count();
}

test('solo el Programador cambia de entorno', function (string $rol) {
    PreparadorDemo::preparar();
    $u = e17Usuario($rol);

    $this->actingAs($u)->put(route('panel.ajustes.simulacion'), ['alcance' => 'propio', 'entorno' => 'demo'])->assertForbidden();
    expect($u->fresh()->enSimulacion())->toBeFalse();

    // Una preferencia vieja tampoco lo pasa a la demo.
    $u->forceFill(['preferencias' => ['simulacion' => true]])->save();
    expect(Entorno::de($u->fresh()))->toBe(Entorno::PRODUCCION);
})->with(['socio', 'vendedor', 'tecnico', 'asistente']);

test('el selector aparece según el rol verdadero y el cambio queda auditado en la base real', function () {
    PreparadorDemo::preparar();
    $this->actingAs($this->admin)->get(route('panel.ajustes.preferencias'))
        ->assertInertia(fn (Assert $p) => $p->where('entorno', ['clave' => 'produccion', 'puede_cambiar' => true])->where('modo_simulacion.disponible', true));
    $sesion = session()->getId();

    $this->actingAs($this->admin)->put(route('panel.ajustes.simulacion'), ['alcance' => 'propio', 'entorno' => 'demo'])->assertRedirect(route('panel.ajustes.preferencias'));

    expect(session()->getId())->not->toBe($sesion)
        ->and(Auditoria::where('accion', 'entorno.cambio')->sole()->despues)->toBe(['entorno' => 'demo']);
    $this->actingAs($this->admin->fresh())->get(route('panel'))
        ->assertInertia(fn (Assert $p) => $p->where('entorno.clave', 'demo')->where('simulacion.activa', true));
});

test('con Inertia el cambio de entorno recarga la aplicación entera', function () {
    PreparadorDemo::preparar();
    $this->actingAs($this->admin)->put(route('panel.ajustes.simulacion'), ['alcance' => 'propio', 'entorno' => 'demo'], ['X-Inertia' => 'true'])
        ->assertStatus(409)->assertHeader('X-Inertia-Location', route('panel.ajustes.preferencias'));
});

test('lo que se guarda en DEMO queda en la demo y lo de PRODUCCIÓN en la real', function () {
    $u = enDemo($this->admin);
    $this->actingAs($u)->post(route('panel.clientes.store'), ['nombre' => 'Ana', 'apellido' => 'Demo', 'categoria' => 'minorista', 'telefono' => '3511234567'])->assertSessionHasNoErrors();
    expect(clientesReales())->toBe(0)
        ->and(DB::connection('demo')->table('clientes')->count())->toBe(1)
        ->and(DB::getDefaultConnection())->toBe(ModoDemo::conexionReal());

    $u->forceFill(['preferencias' => ['simulacion' => false]])->save();
    $this->actingAs($u->fresh())->post(route('panel.clientes.store'), ['nombre' => 'Ana', 'apellido' => 'Real', 'categoria' => 'minorista', 'telefono' => '3511234568'])->assertSessionHasNoErrors();
    expect(clientesReales())->toBe(1)->and(DB::connection('demo')->table('clientes')->count())->toBe(1);
});

test('si la base DEMO no está disponible no se pasa a la real: se rechaza el pedido', function () {
    $this->admin->forceFill(['preferencias' => ['simulacion' => true]])->save(); // sin preparar la demo
    $u = $this->admin->fresh();

    $this->actingAs($u)->get(route('panel.clientes.index'))->assertRedirect(route('panel.ajustes.preferencias'));
    $this->actingAs($u)->post(route('panel.clientes.store'), ['nombre' => 'Ana', 'apellido' => 'Perez', 'categoria' => 'minorista', 'telefono' => '3511234567'])
        ->assertStatus(303)->assertSessionHas('error');
    $this->actingAs($u)->getJson(route('panel.clientes.index'))->assertStatus(503);
    expect(clientesReales())->toBe(0);

    // Y se puede volver a PRODUCCIÓN.
    $this->actingAs($u)->get(route('panel.ajustes.preferencias'))->assertOk();
    $this->actingAs($u)->put(route('panel.ajustes.simulacion'), ['alcance' => 'propio', 'entorno' => 'produccion'])->assertSessionHasNoErrors();
    expect($u->fresh()->enSimulacion())->toBeFalse();
});

test('si la base real tiene la marca de demo (configuración ambigua) no se opera', function () {
    $u = enDemo($this->admin);
    DB::table('datos_demo')->insert(['tipo' => 'preparacion', 'ref' => 'base', 'registro_id' => 0, 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($u)->post(route('panel.clientes.store'), ['nombre' => 'Ana', 'apellido' => 'Perez', 'categoria' => 'minorista', 'telefono' => '3511234567'])->assertSessionHas('error');
    expect(clientesReales())->toBe(0)->and(DB::connection('demo')->table('clientes')->count())->toBe(0);
});

test('la barrera rechaza cualquier escritura en la base real hecha desde DEMO', function () {
    Route::middleware(['web', 'auth'])->post('/panel/prueba-barrera', function () {
        DB::connection(ModoDemo::conexionReal())->table('clientes')->insert(['nombre' => 'Fuga', 'apellido' => 'Real', 'created_at' => now(), 'updated_at' => now()]);

        return 'ok';
    });
    $this->actingAs(enDemo($this->admin))->post('/panel/prueba-barrera')->assertStatus(303)->assertSessionHas('error', EscrituraBloqueada::MENSAJE);
    expect(clientesReales())->toBe(0);

    // Fuera del pedido la barrera no queda puesta.
    Cliente::create(['nombre' => 'Ana', 'apellido' => 'Real']);
    expect(clientesReales())->toBe(1);
});

test('la barrera reconoce lecturas, tablas técnicas y todo lo demás', function (string $sql, bool $permitida) {
    expect(BarreraReal::permitida($sql))->toBe($permitida);
})->with([
    ['select * from "users" for update', true],
    ['insert into "sessions" ("id") values (?)', true],
    ['update "cache" set "value" = ?', true],
    ['delete from "cache_locks" where "key" = ?', true],
    ['insert into "auditoria" ("id") values (?) returning "id"', true],
    ['insert into "ordenes_reparacion" ("id") values (?)', false],
    ['insert or ignore into "ventas" ("id") values (?)', false],
    ['update "users" set "name" = ?', false],
    ['update "sessions_x" set "a" = ?', false],
    ['update "sessions"."ventas" set "a" = ?', false],
    ['truncate table "sessions"', false],
    ['delete from "auditoria"', false],
    ['explain select 1', true],
    ['explain analyze delete from ventas', false],
    ['select 1; delete from ventas', false],
    ['with x as (delete from ventas returning *) select * from x', false],
]);

test('en DEMO no se cambian usuarios ni configuración real, pero sí las preferencias personales', function () {
    $u = enDemo($this->admin);
    $otro = e17Usuario('vendedor');

    $this->actingAs($u)->patch(route('panel.usuarios.estado', $otro), ['activo' => false, 'motivo' => 'prueba'])->assertSessionHas('error', EscrituraBloqueada::MENSAJE);
    $this->actingAs($u)->put(route('panel.ajustes.negocio'), ['nombre' => 'Otro'])->assertSessionHas('error', EscrituraBloqueada::MENSAJE);
    $this->actingAs($u)->put(route('settings.profile.update'), ['name' => 'x'])->assertSessionHas('error', EscrituraBloqueada::MENSAJE);
    expect($otro->fresh()->activo)->toBeTrue();

    $this->actingAs($u)->put(route('panel.preferencias.modo'), ['modo' => 'avanzado'])->assertSessionHasNoErrors();
    expect($u->fresh()->preferencias['modo'])->toBe('avanzado')->and($u->fresh()->enSimulacion())->toBeTrue();
});

test('una pestaña que muestra otro entorno no opera: se recarga', function () {
    $datos = ['nombre' => 'Ana', 'apellido' => 'Perez', 'categoria' => 'minorista', 'telefono' => '3511234567'];
    $vieja = [Entorno::ENCABEZADO => 'demo'];

    // Pestaña en DEMO, cuenta ya en PRODUCCIÓN: no se escribe en la real.
    $this->actingAs($this->admin)->post(route('panel.clientes.store'), $datos, $vieja + ['X-Inertia' => 'true'])
        ->assertStatus(409)->assertHeader('X-Inertia-Location', route('panel'));
    $this->actingAs($this->admin)->postJson(route('panel.clientes.store'), $datos, $vieja)->assertStatus(409);
    expect(clientesReales())->toBe(0);

    $this->actingAs($this->admin)->post(route('panel.clientes.store'), $datos, [Entorno::ENCABEZADO => 'produccion'])->assertSessionHasNoErrors();
    expect(clientesReales())->toBe(1);
});

test('las fotos de una orden de la demo se guardan aparte de las reales', function () {
    Storage::fake('local');
    $u = enDemo($this->admin);
    $this->actingAs($u);
    ModoDemo::usar(fn () => $this->datos = e17Base());
    [$cliente, $dispositivo] = $this->datos;
    $this->post(route('panel.ordenes.store'), e17Recepcion([
        'cliente_id' => $cliente->id, 'dispositivo_id' => $dispositivo->id, 'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'no', 'funda' => 'no', 'desbloqueo' => 'no_informado',
        'categoria_cliente' => 'minorista',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'),
        'falla_declarada' => 'No carga',
    ]))->assertSessionHasNoErrors();
    expect(OrdenReparacion::count())->toBe(0);
    $ruta = ModoDemo::usar(function () use ($u) {
        $orden = OrdenReparacion::query()->sole();
        TallerOrden::adjuntar($orden, [UploadedFile::fake()->create('a.jpg', 10, 'image/jpeg')], 'recepcion', $u);

        return $orden->adjuntos()->latest('id')->value('ruta');
    });
    expect($ruta)->toStartWith('demo/ordenes/');
});

test('un trabajo en cola creado en DEMO se ejecuta en la demo y uno de PRODUCCIÓN en la real', function () {
    PreparadorDemo::preparar();
    // Lo peor: un trabajo de la demo que igual llegó a la cola de la base real.
    config(['queue.default' => 'database']);
    ModoDemo::usar(fn () => Queue::connection('database')->push(new TrabajoCreaCliente));
    expect(DB::table('jobs')->count())->toBe(1);
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

    expect(clientesReales())->toBe(0)
        ->and(DB::connection('demo')->table('clientes')->count())->toBe(1)
        ->and(DB::getDefaultConnection())->toBe(ModoDemo::conexionReal());

    Queue::connection('database')->push(new TrabajoCreaCliente);
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);
    expect(clientesReales())->toBe(1)->and(DB::connection('demo')->table('clientes')->count())->toBe(1);
});

test('un trabajo de la demo que despacha otro sigue en la demo, y la cola vuelve a como estaba', function () {
    PreparadorDemo::preparar();
    config(['queue.default' => 'database']);
    ModoDemo::usar(fn () => Queue::connection('database')->push(new TrabajoAnidado));
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

    expect(clientesReales())->toBe(0)
        ->and(DB::connection('demo')->table('clientes')->count())->toBe(2)
        ->and(DB::getDefaultConnection())->toBe(ModoDemo::conexionReal())
        ->and(config('queue.default'))->toBe('database');
});

test('un trabajo de la demo que falla no deja al proceso en la demo', function () {
    PreparadorDemo::preparar();
    config(['queue.default' => 'database']);
    ModoDemo::usar(fn () => Queue::connection('database')->push(new TrabajoQueFalla));
    $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1]);

    expect(DB::getDefaultConnection())->toBe(ModoDemo::conexionReal())->and(config('queue.default'))->toBe('database');
});

test('las pantallas principales abren en DEMO', function (string $url) {
    $u = enDemo($this->admin);
    $this->actingAs($u)->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p->where('entorno.clave', 'demo'));
})->with(['/panel', '/panel/ordenes', '/panel/ordenes/nueva', '/panel/ventas', '/panel/clientes', '/panel/inventario?por_pagina=100', '/panel/equipos',
    '/panel/dispositivos', '/panel/proveedores', '/panel/tablero', '/panel/analisis', '/panel/operaciones', '/panel/finanzas/caja', '/panel/finanzas/gastos',
    '/panel/contabilidad', '/panel/chat', '/panel/notificaciones', '/panel/usuarios', '/panel/ajustes', '/panel/ajustes/preferencias']);

test('en DEMO no se cambian el perfil ni la contraseña de la cuenta real', function () {
    $u = enDemo($this->admin);
    $this->actingAs($u)->put(route('settings.profile.update'), ['name' => 'Otro', 'email' => 'otro@x.test'])->assertSessionHas('error', EscrituraBloqueada::MENSAJE);
    expect($u->fresh()->name)->not->toBe('Otro');
});

test('con la base DEMO caída, Ajustes no muestra los catálogos reales', function () {
    $this->admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($this->admin->fresh())->get(route('panel.ajustes'))->assertRedirect(route('panel.ajustes.preferencias'));
});

test('la auditoría identifica lo hecho en DEMO', function () {
    PreparadorDemo::preparar();
    $a = ModoDemo::usar(fn () => Auditoria::registrar('orden.cambio', $this->admin, ['x' => 1], ['x' => 2], null, $this->admin));
    $b = Auditoria::registrar('orden.cambio', $this->admin, ['x' => 1], ['x' => 2], null, $this->admin);
    expect($a->fresh()->despues)->toBe(['x' => 2, 'entorno' => 'demo'])->and($b->fresh()->despues)->toBe(['x' => 2]);
});

test('el simulador de personas está retirado: sus pantallas no existen y el motor no arranca', function () {
    config(['simulacion.personas' => false, 'simulacion.habilitada' => false]);
    $u = enDemo($this->admin);

    $this->actingAs($u)->get('/panel/simulacion/centro')->assertNotFound();
    $this->actingAs($u)->postJson('/panel/simulacion/control', ['accion' => 'iniciar'])->assertNotFound();
    $this->actingAs($u)->get(route('panel'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('simulador', false));
    $this->actingAs($u)->get(route('panel.operaciones'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('actores', []));
    // Los usuarios de prueba siguen disponibles en la demo.
    ModoDemo::usar(fn () => expect(Tecnicos::asignables()->pluck('id'))->toContain(1_000_002));
});

test('por defecto el simulador de personas está apagado', function () {
    expect(file_get_contents(config_path('simulacion.php')))->toContain("env('SIMULACION_PERSONAS', false)");
});
