<?php

/**
 * Etapa 13 — Base de demostración aislada, datos demo y simulador operativo.
 *
 * En los tests la base "real" es la SQLite en memoria de siempre y la demo es otra
 * SQLite en memoria (DB_DEMO_DRIVER=sqlite en phpunit.xml).
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\SimulacionEstado;
use App\Models\SimulacionEvento;
use App\Models\User;
use App\Models\Venta;
use App\Support\Demo\CargaDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Inventario\Stock;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\EjecutorCiclo;
use App\Support\Simulacion\Motor\LanzadorMotor;
use App\Support\Simulacion\Simulador;
use Database\Seeders\DemoOperativaSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create();
    $marca = Marca::obtenerOCrear('SAMSUNG');
    $this->articulos = [];
    foreach (['Galaxy A13', 'Galaxy A32', 'Galaxy A54 5G'] as $i => $modelo) {
        $d = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe('SAMSUNG', $modelo)]);
        $a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => $modelo, 'marca_id' => $marca->id, 'precio_venta' => 20000 + $i * 5000,
            'stock' => 40, 'activo' => true, 'calidad' => 'OLED']);
        DB::table('articulo_dispositivo')->insert(['articulo_inventario_id' => $a->id, 'dispositivo_id' => $d->id, 'principal' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->articulos[] = $a;
    }
    $this->equipo = EquipoVenta::create(['dispositivo_id' => Dispositivo::first()->id, 'condicion' => 'usado', 'almacenamiento_gb' => 64, 'precio_venta' => 150000]);
    Proveedor::create(['nombre' => 'Proveedor Real', 'activo' => true]);
});

/** Huella de la base real: lo que el modo demo nunca debe cambiar. */
function e13HuellaReal(): array
{
    $real = DB::connection(ModoDemo::conexionReal());

    return [
        'clientes' => $real->table('clientes')->count(),
        'ordenes' => $real->table('ordenes_reparacion')->count(),
        'ventas' => $real->table('ventas')->count(),
        'movimientos_cuenta' => $real->table('cliente_movimientos')->count(),
        'movimientos_stock' => $real->table('inventario_movimientos')->count(),
        'stock' => $real->table('articulos_inventario')->orderBy('id')->pluck('stock', 'id')->all(),
        'stock_equipos' => $real->table('equipos_venta')->orderBy('id')->pluck('stock', 'id')->all(),
        'numeradores' => $real->table('numeradores')->count(),
    ];
}

function e13Preparar(): void
{
    PreparadorDemo::preparar();
}

function e13ActivarSimulacion(User $u): void
{
    $u->forceFill(['preferencias' => ['simulacion' => true]])->save();
}

test('demo:preparar copia solo datos de referencia, usuarios sin contraseña utilizable y los actores', function () {
    Cliente::create(['nombre' => 'Cliente', 'apellido' => 'Real']);
    $antes = e13HuellaReal();

    $this->artisan('demo:preparar')->assertSuccessful();

    $demo = DB::connection('demo');
    expect(ModoDemo::disponible())->toBeTrue()
        ->and($demo->table('articulos_inventario')->count())->toBe(3)
        ->and($demo->table('articulo_dispositivo')->count())->toBe(3)
        ->and($demo->table('dispositivos')->count())->toBe(3)
        ->and($demo->table('proveedores')->count())->toBe(Proveedor::count())
        ->and($demo->table('tipos_trabajo')->count())->toBe(DB::table('tipos_trabajo')->count())
        // Nunca se copian clientes ni operaciones reales.
        ->and($demo->table('clientes')->count())->toBe(0)
        ->and($demo->table('users')->where('id', $this->user->id)->value('email'))->toBe($this->user->email)
        ->and(Hash::check('password', $demo->table('users')->where('id', $this->user->id)->value('password')))->toBeFalse()
        ->and($demo->table('users')->whereIn('id', array_keys(PreparadorDemo::ACTORES))->count())->toBe(5)
        ->and(e13HuellaReal())->toBe($antes);

    // Repetirlo no duplica nada.
    $this->artisan('demo:preparar')->assertSuccessful();
    expect($demo->table('articulos_inventario')->count())->toBe(3);
});

test('demo:cargar crea 100 clientes, 20 órdenes y 20 ventas en la base demo, sin tocar la real, y es idempotente', function () {
    e13Preparar();
    $antes = e13HuellaReal();

    $this->artisan('demo:cargar')->assertSuccessful();

    ModoDemo::usar(function () {
        expect(Cliente::count())->toBe(100)
            ->and(OrdenReparacion::count())->toBe(20)
            ->and(OrdenReparacion::distinct()->count('estado'))->toBe(12)
            ->and(Venta::count())->toBe(20)
            ->and(Venta::where('estado', 'pendiente')->count())->toBeGreaterThan(0) // ventas a crédito
            ->and(OrdenReparacion::first()->numero)->toMatch('/^OR-[FM]-[0-9]{6}$/') // etapa 16B: mismos formatos que la real
            ->and(Venta::first()->numero)->toMatch('/^VT-[0-9]{6}$/')
            // Etapa 16B: la carga asigna un tipo de cliente explícito a cada orden y la serie lo respeta.
            ->and(OrdenReparacion::whereNull('categoria_cliente')->count())->toBe(0)
            ->and(OrdenReparacion::get()->every(fn ($o) => str_starts_with($o->numero, $o->categoria_cliente === 'mayorista' ? 'OR-M-' : 'OR-F-')))->toBeTrue()
            ->and(OrdenReparacion::has('tiposTrabajo')->count())->toBe(20)
            // Clientes con compras y reparaciones a la vez.
            ->and(Cliente::whereIn('id', OrdenReparacion::select('cliente_id'))->whereIn('id', Venta::whereNotNull('cliente_id')->select('cliente_id'))->count())->toBeGreaterThanOrEqual(10)
            ->and(Cliente::has('datosFiscales')->count())->toBeGreaterThan(20)
            ->and(Cliente::has('contactos', '>', 1)->count())->toBeGreaterThan(20)
            // Las ventas descuentan el stock de la COPIA.
            ->and(InventarioMovimiento::where('tipo', 'venta')->count())->toBeGreaterThanOrEqual(20)
            ->and((int) ArticuloInventario::sum('stock'))->toBeLessThan(120);
    });
    expect(e13HuellaReal())->toBe($antes)
        ->and((int) ArticuloInventario::sum('stock'))->toBe(120)
        ->and($this->equipo->fresh()->stock)->toBeNull();

    $this->artisan('demo:cargar')->assertSuccessful();
    ModoDemo::usar(fn () => expect([Cliente::count(), OrdenReparacion::count(), Venta::count()])->toBe([100, 20, 20]));
});

test('las seeds de demostración se niegan a escribir en la base real', function () {
    $antes = e13HuellaReal();
    app(DemoOperativaSeeder::class)->run();
    expect(e13HuellaReal())->toBe($antes)
        ->and(fn () => CargaDemo::cargar())->toThrow(RuntimeException::class);
});

test('el modo simulación es por usuario: quien lo activa ve la base demo y el resto la real', function () {
    e13Preparar();
    ModoDemo::usar(fn () => Cliente::create(['nombre' => 'Cliente', 'apellido' => 'Demo']));
    Cliente::create(['nombre' => 'Cliente', 'apellido' => 'Real']);
    $otro = User::factory()->create();

    // Activarlo desde Preferencias.
    $this->actingAs($this->user)->put(route('panel.ajustes.simulacion'), ['alcance' => 'propio', 'entorno' => 'demo'])->assertSessionHasNoErrors();
    expect($this->user->fresh()->enSimulacion())->toBeTrue();

    $this->actingAs($this->user)->get(route('panel.clientes.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('simulacion.activa', true)->where('clientes.data.0.nombre_completo', 'Cliente Demo'));
    // Ajustes siempre muestra lo real (y dice que la simulación está pedida).
    $this->actingAs($this->user)->get(route('panel.ajustes.preferencias'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('simulacion.activa', false)->where('simulacion.solicitada', true));

    auth()->logout();
    $this->actingAs($otro)->get(route('panel.clientes.index'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('simulacion.activa', false)->where('clientes.data.0.nombre_completo', 'Cliente Real'));

    // Desactivarlo vuelve a lo real, sin borrar nada.
    auth()->logout();
    $this->actingAs($this->user)->put(route('panel.ajustes.simulacion'), ['alcance' => 'propio', 'entorno' => 'produccion']);
    $this->actingAs($this->user)->get(route('panel.clientes.index'))
        ->assertInertia(fn (Assert $p) => $p->where('simulacion.activa', false)->where('clientes.data.0.nombre_completo', 'Cliente Real'));
    expect(ModoDemo::usar(fn () => Cliente::count()))->toBe(1);
});

test('en modo simulación las fichas (rutas con {id}) se buscan en la base demo, no en la real', function () {
    e13Preparar();
    $demo = ModoDemo::usar(fn () => Cliente::create(['nombre' => 'Solo', 'apellido' => 'EnDemo']));
    expect(Cliente::find($demo->id))->toBeNull(); // no existe en la real
    e13ActivarSimulacion($this->user);

    $this->actingAs($this->user)->get(route('panel.clientes.show', $demo->id))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('simulacion.activa', true)->where('cliente.nombre', 'Solo'));

    // Sin simulación, el mismo id no existe.
    $this->actingAs($this->user)->put(route('panel.ajustes.simulacion'), ['alcance' => 'propio', 'entorno' => 'produccion']);
    $this->actingAs($this->user)->get(route('panel.clientes.show', $demo->id))->assertNotFound();
});

test('sin base demo preparada no se puede activar la simulación', function () {
    $this->actingAs($this->user)->put(route('panel.ajustes.simulacion'), ['alcance' => 'propio', 'entorno' => 'demo'])->assertSessionHasErrors('entorno');
    expect($this->user->fresh()->enSimulacion())->toBeFalse();
});

test('una venta hecha en modo simulación descuenta stock de la copia, numera DEMO y no toca la base real', function () {
    e13Preparar();
    e13ActivarSimulacion($this->user);
    $antes = e13HuellaReal();
    $articulo = $this->articulos[0];

    $this->actingAs($this->user)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $articulo->id, 'cantidad' => 2]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '40000']], 'descuento' => '0',
    ])->assertSessionHasNoErrors();

    expect(e13HuellaReal())->toBe($antes)
        ->and($articulo->fresh()->stock)->toBe(40)
        ->and(ModoDemo::usar(fn () => [ArticuloInventario::find($articulo->id)->stock, Venta::sole()->numero]))
        ->toBe([38, 'VT-000001']); // etapa 16B: contador propio de la base demo
});

test('el simulador ejecuta operaciones reales y coherentes en la base demo sin tocar la real', function () {
    e13Preparar();
    $antes = e13HuellaReal();

    ModoDemo::usar(function () {
        ControlMotor::escenario('reparacion');
        foreach (range(1, 14) as $_) {
            EjecutorCiclo::ejecutar();
        }
    });

    ModoDemo::usar(function () {
        $orden = OrdenReparacion::orderBy('id')->first();
        expect($orden)->not->toBeNull()
            ->and($orden->numero)->toMatch('/^OR-[FM]-[0-9]{6}$/')
            // Etapa 16B: el simulador elige el tipo de cliente explícitamente y la serie lo respeta.
            ->and($orden->categoria_cliente)->toBeIn(['minorista', 'mayorista'])
            ->and(substr($orden->numero, 0, 5))->toBe($orden->categoria_cliente === 'mayorista' ? 'OR-M-' : 'OR-F-');
        // Continuidad: el historial de la orden sigue el flujo sin saltos ni contradicciones.
        $camino = $orden->historial()->orderBy('id')->pluck('estado_nuevo')->all();
        expect(array_slice($camino, 0, 4))->toBe(['recibido', 'en_diagnostico', 'esperando_aprobacion', $camino[3]])
            ->and(in_array($camino[3], ['en_reparacion', 'sin_reparacion'], true))->toBeTrue()
            ->and($orden->historial()->where('excepcion', true)->count())->toBe(0);
        if ($camino[3] === 'en_reparacion') {
            expect($camino)->toContain('en_control_calidad')->toContain('listo_para_retirar');
            // Usó el módulo compatible: un movimiento de stock en la copia.
            expect(InventarioMovimiento::where('tipo', 'uso_reparacion')->count())->toBe(1);
        }
        $eventos = SimulacionEvento::where('tipo', 'operacion')->orderBy('id')->get();
        expect($eventos->count())->toBeGreaterThanOrEqual(10)
            ->and($eventos->first()->rol)->toBe('recepcion')
            ->and($eventos->pluck('actor')->unique()->intersect(['Recepción', 'Técnico 1', 'Técnico 2'])->count())->toBeGreaterThanOrEqual(2)
            ->and(Simulador::paraMostrar($eventos->first())['referencia'])->toBe($orden->numero);
    });
    expect(e13HuellaReal())->toBe($antes);
});

test('jornada completa: ventas, mercadería y ajustes con stock de la copia', function () {
    e13Preparar();
    $antes = e13HuellaReal();

    ModoDemo::usar(function () {
        ControlMotor::escenario('mostrador');
        foreach (range(1, 25) as $_) {
            EjecutorCiclo::ejecutar();
        }
        $categorias = SimulacionEvento::pluck('categoria')->unique()->values()->all();
        expect($categorias)->toContain('venta')
            ->and(Venta::count())->toBeGreaterThan(0)
            ->and(Stock_diferencias_demo())->toBe([]);
        if (in_array('mercaderia', $categorias, true)) {
            expect(InventarioMovimiento::where('tipo', 'ingreso_mercaderia')->where('origen_type', 'proveedor')->count())->toBeGreaterThan(0);
        }
    });
    expect(e13HuellaReal())->toBe($antes);
});

/** Stock::diferencias sobre la conexión actual (la demo): todo cambio de stock tiene su movimiento. */
function Stock_diferencias_demo(): array
{
    return Stock::diferencias();
}

test('etapa R0: el panel observa y controla el motor (no ejecuta pasos) y responde solo en modo simulación', function () {
    e13Preparar();
    LanzadorMotor::$lanzamientosFingidos = 0;

    // Sin modo simulación: 409 y nada se ejecuta ni se lanza.
    $this->actingAs($this->user)->getJson(route('panel.simulacion.estado'))->assertStatus(409);
    $this->actingAs($this->user)->postJson(route('panel.simulacion.control'), ['accion' => 'iniciar'])->assertStatus(409);
    expect(LanzadorMotor::$lanzamientosFingidos)->toBe(0);

    e13ActivarSimulacion($this->user);
    $this->actingAs($this->user)->getJson(route('panel.simulacion.estado'))->assertOk()
        ->assertJsonPath('motor.estado', 'detenida')->assertJsonPath('motor.salud', 'detenido');
    // Iniciar registra el pedido y lanza un proceso (fingido en los tests); el navegador no ejecuta ciclos.
    $this->actingAs($this->user)->postJson(route('panel.simulacion.control'), ['accion' => 'iniciar'])->assertOk()
        ->assertJsonPath('motor.estado', 'iniciando')->assertJsonPath('motor.ciclos', 0);
    expect(LanzadorMotor::$lanzamientosFingidos)->toBe(1)
        ->and(ModoDemo::usar(fn () => SimulacionEstado::actual()->pasos))->toBe(0);
    // Pausar o reanudar algo que no está corriendo / en pausa se rechaza.
    $this->actingAs($this->user)->postJson(route('panel.simulacion.control'), ['accion' => 'pausar'])->assertStatus(422);
    $this->actingAs($this->user)->postJson(route('panel.simulacion.control'), ['accion' => 'reanudar'])->assertStatus(422);
    // Detener sin proceso vivo lo deja detenido.
    $this->actingAs($this->user)->postJson(route('panel.simulacion.control'), ['accion' => 'detener'])->assertOk()->assertJsonPath('motor.estado', 'detenida');
    // La ruta del paso del navegador ya no existe.
    $this->actingAs($this->user)->postJson('/panel/simulacion/paso')->assertNotFound();

    $this->actingAs($this->user)->postJson(route('panel.simulacion.control'), ['accion' => 'reiniciar', 'confirmacion' => 'REINICIAR'])->assertOk();
    $this->actingAs($this->user)->postJson(route('panel.simulacion.control'), ['accion' => 'borrar'])->assertStatus(422);
    $this->actingAs($this->user)->postJson(route('panel.simulacion.control'), ['accion' => 'velocidad', 'valor' => '4'])->assertStatus(422);
});
