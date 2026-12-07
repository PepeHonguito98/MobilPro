<?php

/**
 * Etapa R0 — Motor de simulación en el servidor: aislamiento centralizado, bloqueo de
 * escrituras en la base real, ciclos transaccionales e idempotentes, fallos sin
 * movimientos parciales, exclusión mutua, recuperación, supervisión y control del panel.
 *
 * Corre con SQLite en memoria (real y demo). Las pruebas con procesos reales sobre
 * PostgreSQL se hacen aparte, contra copias controladas (ver el informe de R0).
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\SimulacionCiclo;
use App\Models\SimulacionEstado;
use App\Models\SimulacionEvento;
use App\Models\SimulacionMotor;
use App\Models\Venta;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Motor\AislamientoViolado;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\EjecutorCiclo;
use App\Support\Simulacion\Motor\GuardiaAislamiento;
use App\Support\Simulacion\Motor\LanzadorMotor;
use App\Support\Simulacion\Motor\Motor;
use App\Support\Simulacion\Motor\SupervisorMotor;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $marca = Marca::obtenerOCrear('SAMSUNG');
    foreach (['Galaxy A13', 'Galaxy A32', 'Galaxy A54 5G'] as $i => $modelo) {
        $d = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => $modelo, 'clave' => Dispositivo::claveDe('SAMSUNG', $modelo)]);
        $a = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => $modelo, 'marca_id' => $marca->id, 'precio_venta' => 20000 + $i * 5000,
            'stock' => 40, 'activo' => true, 'calidad' => 'OLED']);
        DB::table('articulo_dispositivo')->insert(['articulo_inventario_id' => $a->id, 'dispositivo_id' => $d->id, 'principal' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
    EquipoVenta::create(['dispositivo_id' => Dispositivo::first()->id, 'condicion' => 'usado', 'almacenamiento_gb' => 64, 'precio_venta' => 150000]);
    Proveedor::create(['nombre' => 'Proveedor Real', 'activo' => true]);
    PreparadorDemo::preparar();
    LanzadorMotor::$lanzamientosFingidos = 0;
    config(['simulacion.fallo_prueba' => null, 'simulacion.puntos_automaticos' => false]);
    // Bloque 1: toda operación pertenece a una corrida con reloj virtual. Para que los
    // ciclos sean deterministas: una operación por ciclo técnico y sin restricción de horario.
    r0CorridaDePrueba();
});

function r0CorridaDePrueba(): void
{
    ModoDemo::usar(fn () => Corridas::iniciar(Corridas::crear([
        'nombre' => 'Corrida de prueba R0', 'inicio' => '2026-12-07T10:30', 'escenario' => 'jornada', 'velocidad' => 1,
        'operaciones_por_hora' => 30, 'ritmo' => 'ciclo', 'fuera_de_horario' => true,
    ])));
}

/** Huella completa de la base real: el motor nunca debe cambiarla. */
function r0HuellaReal(): array
{
    $real = DB::connection(ModoDemo::conexionReal());
    $h = [];
    foreach (['clientes', 'ordenes_reparacion', 'ventas', 'cliente_movimientos', 'inventario_movimientos', 'caja_movimientos', 'asientos',
        'actividades', 'simulacion_eventos', 'simulacion_ciclos', 'simulacion_motor', 'numeradores'] as $t) {
        $h[$t] = $real->table($t)->count();
    }
    $h['stock'] = $real->table('articulos_inventario')->orderBy('id')->pluck('stock', 'id')->all();

    return $h;
}

/** Huella de los datos de negocio de la demo (para comprobar que un fallo no dejó nada). */
function r0HuellaDemo(): array
{
    return ModoDemo::usar(fn () => [
        'ordenes' => OrdenReparacion::count(), 'ventas' => Venta::count(), 'movimientos' => InventarioMovimiento::count(),
        'clientes' => DB::table('clientes')->count(), 'caja' => DB::table('caja_movimientos')->count(), 'cuenta' => DB::table('cliente_movimientos')->count(),
        'stock' => ArticuloInventario::orderBy('id')->pluck('stock', 'id')->all(), 'actividades' => DB::table('actividades')->count(),
    ]);
}

// ------------------------------------------------------------------ Aislamiento

test('la guardia exige la conexión demo efectiva y rechaza la real o una configuración ambigua', function () {
    // Fuera del modo demo (conexión por defecto = real): se rechaza.
    expect(fn () => GuardiaAislamiento::verificar())->toThrow(AislamientoViolado::class, 'no la de demostración');

    // En la demo verificada: pasa.
    ModoDemo::usar(fn () => GuardiaAislamiento::verificar());

    // Si la base configurada como real tiene la marca de demo, la configuración es ambigua.
    DB::table('datos_demo')->insert(['tipo' => 'preparacion', 'ref' => 'x', 'registro_id' => 0, 'created_at' => now(), 'updated_at' => now()]);
    expect(fn () => ModoDemo::usar(fn () => GuardiaAislamiento::verificar()))->toThrow(AislamientoViolado::class, 'ambigua');
    DB::table('datos_demo')->where('tipo', 'preparacion')->delete();

    // Sin la marca de base preparada en la demo: se rechaza.
    ModoDemo::usar(fn () => DB::table('datos_demo')->where('tipo', 'preparacion')->delete());
    expect(fn () => ModoDemo::usar(fn () => GuardiaAislamiento::verificar()))->toThrow(AislamientoViolado::class, 'marca');
});

test('un ciclo fuera de la demo no se ejecuta y la base real queda igual', function () {
    $antes = r0HuellaReal();
    expect(fn () => EjecutorCiclo::ejecutar())->toThrow(AislamientoViolado::class);
    expect(r0HuellaReal())->toBe($antes);
});

test('durante un ciclo la base real queda en solo lectura: un intento de escritura detiene todo sin dejar nada', function () {
    $real = r0HuellaReal();
    $demo = r0HuellaDemo();
    config(['simulacion.fallo_prueba' => 'escritura_real']);

    expect(fn () => ModoDemo::usar(fn () => EjecutorCiclo::ejecutar()))->toThrow(AislamientoViolado::class, 'Se bloqueó una escritura en la base real');

    // La escritura se rechazó ANTES de ejecutarse y la operación del ciclo se deshizo entera.
    expect(r0HuellaReal())->toBe($real)
        ->and(r0HuellaDemo())->toBe($demo)
        ->and(ModoDemo::usar(fn () => [SimulacionCiclo::count(), (int) SimulacionEstado::actual()->pasos]))->toBe([0, 0]);
});

test('en modo demo las colas corren en línea (nunca en la cola de la base real) y al salir se restaura', function () {
    $cola = config('queue.default');
    expect(ModoDemo::usar(fn () => config('queue.default')))->toBe('sync')
        ->and(config('queue.default'))->toBe($cola);
});

// ------------------------------------------------------------------ Ciclos

test('cada ciclo es único, trazable y deja contadores, eventos y estado coherentes en la misma transacción', function () {
    $real = r0HuellaReal();
    $resultados = ModoDemo::usar(fn () => array_map(fn () => EjecutorCiclo::ejecutar(), range(1, 8)));

    expect(array_column($resultados, 'numero'))->toBe(range(1, 8))
        ->and(count(array_unique(array_column($resultados, 'uuid'))))->toBe(8);
    ModoDemo::usar(function () {
        $m = SimulacionMotor::actual();
        expect(SimulacionCiclo::count())->toBe(8)
            ->and(SimulacionEstado::actual()->pasos)->toBe(8)
            ->and($m->ciclos)->toBe(8)
            ->and($m->exitosas + $m->fallidas + $m->sin_operacion)->toBe(8)
            ->and($m->ultimo_ciclo_numero)->toBe(8)
            ->and(SimulacionCiclo::where('estado', 'en_curso')->count())->toBe(0);
        // Cada evento de operación pertenece a un ciclo existente y tiene duración.
        $operaciones = SimulacionEvento::where('tipo', 'operacion')->get();
        expect($operaciones->count())->toBeGreaterThan(0)
            ->and($operaciones->whereNull('ciclo_id')->count())->toBe(0)
            ->and($operaciones->whereNull('duracion_ms')->count())->toBe(0)
            ->and(SimulacionCiclo::whereIn('id', $operaciones->pluck('ciclo_id')->unique())->count())->toBe($operaciones->pluck('ciclo_id')->unique()->count());
    });
    expect(r0HuellaReal())->toBe($real);
});

test('un fallo dentro del ciclo no deja movimientos parciales, queda registrado como fallido y el motor puede seguir', function () {
    ModoDemo::usar(fn () => ControlMotor::escenario('mostrador')); // ventas: escriben venta, stock, caja y cuenta
    $antes = r0HuellaDemo();
    config(['simulacion.fallo_prueba' => 'tras_operacion']);

    $r = ModoDemo::usar(fn () => EjecutorCiclo::ejecutar());

    expect($r['resultado'])->toBe('fallido')->and($r['error'])->toContain('Fallo controlado')
        ->and(r0HuellaDemo())->toBe($antes); // nada a medias: ni venta, ni stock, ni caja, ni actividad
    ModoDemo::usar(function () {
        $c = SimulacionCiclo::sole();
        $m = SimulacionMotor::actual();
        expect($c->estado)->toBe('fallido')->and($c->error)->toContain('Fallo controlado')
            ->and($m->fallidas)->toBe(1)->and($m->exitosas)->toBe(0)->and($m->fallos_consecutivos)->toBe(1)
            ->and($m->ultimo_error)->toContain('Fallo controlado')
            ->and(SimulacionEvento::where('tipo', 'error')->where('ciclo_id', $c->id)->count())->toBe(1)
            ->and(SimulacionEvento::where('tipo', 'operacion')->count())->toBe(0);
    });

    // Sin el fallo, el siguiente ciclo funciona y la racha de fallos vuelve a cero.
    config(['simulacion.fallo_prueba' => null]);
    $r2 = ModoDemo::usar(fn () => EjecutorCiclo::ejecutar());
    expect($r2['numero'])->toBe(2)->and($r2['resultado'])->not->toBe('fallido')
        ->and(ModoDemo::usar(fn () => SimulacionMotor::actual()->fallos_consecutivos))->toBe(0);
});

test('idempotencia: un número de ciclo ya usado nunca se repite ni se ejecuta dos veces', function () {
    ModoDemo::usar(function () {
        // Otro proceso ya registró el ciclo 1 (el estado quedó atrás).
        SimulacionCiclo::create(['numero' => 1, 'uuid' => (string) Str::uuid(), 'estado' => 'exitoso', 'inicio' => now()]);
        expect(fn () => SimulacionCiclo::create(['numero' => 1, 'uuid' => (string) Str::uuid(), 'estado' => 'exitoso', 'inicio' => now()]))
            ->toThrow(QueryException::class);

        $r = EjecutorCiclo::ejecutar();
        expect($r['numero'])->toBe(2)
            ->and(SimulacionCiclo::pluck('numero')->sort()->values()->all())->toBe([1, 2])
            ->and(SimulacionEstado::actual()->pasos)->toBe(2);
    });
});

// ------------------------------------------------------------------ Proceso del motor

test('el comando del motor ejecuta ciclos en la demo, registra su actividad y se detiene limpio sin tocar la real', function () {
    $real = r0HuellaReal();

    $this->artisan('simulacion:motor', ['--ciclos' => 3, '--intervalo' => 200])
        ->expectsOutputToContain('Motor iniciado')
        ->expectsOutputToContain('Completó los 3 ciclos pedidos')
        ->assertExitCode(0);

    ModoDemo::usar(function () {
        $m = SimulacionMotor::actual();
        expect($m->estado)->toBe('detenida')->and($m->token)->toBeNull()->and($m->pid)->toBeNull()
            ->and($m->ciclos)->toBe(3)->and($m->version)->toBe(Motor::VERSION)->and($m->latido_at)->not->toBeNull()
            ->and(SimulacionCiclo::count())->toBe(3)
            ->and(SimulacionEvento::where('tipo', 'motor')->pluck('accion')->all())->toBe(['Motor iniciado', 'Motor detenido']);
    });
    expect(DB::getDefaultConnection())->toBe(ModoDemo::conexionReal()) // el proceso vuelve a la conexión real
        ->and(r0HuellaReal())->toBe($real);
});

test('exclusión mutua: con otro motor activo, un segundo motor no ejecuta nada', function () {
    ModoDemo::usar(fn () => SimulacionMotor::actual()->fill(['estado' => 'corriendo', 'token' => (string) Str::uuid(), 'pid' => 4242, 'latido_at' => now()])->save());

    $this->artisan('simulacion:motor', ['--ciclos' => 2, '--intervalo' => 200])
        ->expectsOutputToContain('Ya hay un motor activo')
        ->assertExitCode(2);

    ModoDemo::usar(fn () => expect([SimulacionCiclo::count(), SimulacionMotor::actual()->pid, SimulacionMotor::actual()->estado])->toBe([0, 4242, 'corriendo']));
});

test('recuperación: si el motor anterior murió (latido vencido), el nuevo toma el bloqueo y continúa sin repetir ciclos', function () {
    ModoDemo::usar(function () {
        EjecutorCiclo::ejecutar();
        EjecutorCiclo::ejecutar();
        SimulacionMotor::actual()->fill(['estado' => 'corriendo', 'token' => (string) Str::uuid(), 'pid' => 4242, 'latido_at' => now()->subMinutes(5)])->save();
        // Sin PostgreSQL no hay candado que consultar: un latido vencido se informa como detenido.
        expect(SupervisorMotor::diagnostico()['salud'])->toBe('detenido_inesperadamente');
    });

    $this->artisan('simulacion:motor', ['--ciclos' => 2, '--intervalo' => 200])
        ->expectsOutputToContain('Recuperación')
        ->assertExitCode(0);

    ModoDemo::usar(function () {
        expect(SimulacionCiclo::orderBy('numero')->pluck('numero')->all())->toBe([1, 2, 3, 4])
            ->and(SimulacionEvento::where('tipo', 'motor')->where('accion', 'like', 'Se recuperó%')->count())->toBe(1)
            ->and(SimulacionMotor::actual()->estado)->toBe('detenida');
    });
});

test('lanzado desde el panel, el motor solo arranca si el pedido de inicio sigue vigente', function () {
    // Estado «detenida» (alguien canceló antes de que arrancara): no opera.
    $this->artisan('simulacion:motor', ['--ciclos' => 2, '--intervalo' => 200, '--desde-panel' => true])
        ->expectsOutputToContain('ya no está vigente')
        ->assertExitCode(0);
    expect(ModoDemo::usar(fn () => SimulacionCiclo::count()))->toBe(0);
});

test('demasiados fallos seguidos detienen el motor con estado de error visible', function () {
    config(['simulacion.fallo_prueba' => 'tras_operacion', 'simulacion.max_fallos_consecutivos' => 3]);
    $this->artisan('simulacion:motor', ['--ciclos' => 10, '--intervalo' => 200])->assertExitCode(1);

    ModoDemo::usar(function () {
        $d = SupervisorMotor::diagnostico();
        expect($d['estado'])->toBe('error')->and($d['salud'])->toBe('error')->and($d['fallidas'])->toBe(3)
            ->and($d['ultimo_error'])->toContain('Fallo controlado')->and($d['aviso'])->not->toBeNull()
            ->and(SimulacionCiclo::where('estado', 'fallido')->count())->toBe(3);
    });
});

test('un intento de escritura en la real dentro del motor lo detiene con error y la real no cambia', function () {
    $real = r0HuellaReal();
    config(['simulacion.fallo_prueba' => 'escritura_real']);
    $this->artisan('simulacion:motor', ['--ciclos' => 5, '--intervalo' => 200])->assertExitCode(4);

    expect(r0HuellaReal())->toBe($real);
    ModoDemo::usar(fn () => expect([SimulacionMotor::actual()->estado, SimulacionCiclo::count()])->toBe(['error', 0])
        ->and(SimulacionMotor::actual()->ultimo_error)->toContain('Se bloqueó una escritura en la base real'));
});

// ------------------------------------------------------------------ Supervisión y panel

test('la salud contrasta el estado guardado con el latido real del proceso', function () {
    ModoDemo::usar(function () {
        $m = SimulacionMotor::actual();
        $caso = function (array $datos) use ($m) {
            $m->fill($datos)->save();

            return SupervisorMotor::diagnostico()['salud'];
        };
        $token = (string) Str::uuid();
        expect($caso(['estado' => 'corriendo', 'token' => $token, 'latido_at' => now()]))->toBe('funcionando')
            ->and($caso(['estado' => 'pausada', 'latido_at' => now()]))->toBe('pausado')
            // La base dice «corriendo» pero el proceso no late. En SQLite (sin candado consultable)
            // se informa como detenido; con PostgreSQL, si el candado sigue tomado, «sin respuesta».
            ->and($caso(['estado' => 'corriendo', 'latido_at' => now()->subMinutes(2)]))->toBe('detenido_inesperadamente')
            ->and($caso(['estado' => 'detenida', 'token' => null, 'latido_at' => null]))->toBe('detenido')
            ->and($caso(['estado' => 'iniciando', 'solicitado_at' => now()]))->toBe('iniciando')
            // Estabilización R0: un arranque vencido no queda «Iniciando…»: pasa a error de
            // lanzamiento con el motivo, visible en el panel.
            ->and($caso(['estado' => 'iniciando', 'token' => null, 'solicitado_at' => now()->subMinutes(2)]))->toBe('error_lanzamiento')
            ->and(SimulacionMotor::actual()->lanzamiento_error)->toContain('no confirmó su arranque')
            ->and($caso(['estado' => 'error', 'lanzamiento_error' => null]))->toBe('error');
    });
});

test('el panel: estado e historial paginado; solo con permiso; reiniciar exige el motor detenido', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $vendedor = e17Usuario('vendedor');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();

    ModoDemo::usar(fn () => array_map(fn () => EjecutorCiclo::ejecutar(), range(1, 12)));
    $estado = $this->actingAs($admin)->getJson(route('panel.simulacion.estado'))->assertOk()
        ->assertJsonPath('motor.ciclos', 12)->assertJsonPath('completo', true)->json();
    expect($estado['motor'])->not->toHaveKey('token')->not->toHaveKey('host');

    // Incremental: después del último id no hay nada nuevo.
    $ultimo = $estado['eventos'][0]['id'];
    $this->actingAs($admin)->getJson(route('panel.simulacion.estado', ['despues_id' => $ultimo]))->assertOk()
        ->assertJsonPath('completo', false)->assertJsonCount(0, 'eventos');
    // Historial hacia atrás, paginado.
    $pagina = $this->actingAs($admin)->getJson(route('panel.simulacion.eventos', ['antes_id' => $ultimo, 'limite' => 5]))->assertOk()->assertJsonCount(5, 'eventos')->json();
    expect($pagina['hay_mas'])->toBeTrue()->and($pagina['eventos'][0]['id'])->toBeLessThan($ultimo);

    // Sin permiso: ni estado ni control (la ruta y el servicio lo impiden).
    auth()->forgetGuards();
    $vendedor->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($vendedor)->getJson(route('panel.simulacion.estado'))->assertForbidden();
    $this->actingAs($vendedor)->postJson(route('panel.simulacion.control'), ['accion' => 'iniciar'])->assertForbidden();
    expect(fn () => ModoDemo::usar(fn () => ControlMotor::iniciar($vendedor)))->toThrow(AuthorizationException::class)
        ->and(LanzadorMotor::$lanzamientosFingidos)->toBe(0);

    // Con un motor vivo no se reinicia.
    auth()->forgetGuards();
    ModoDemo::usar(fn () => SimulacionMotor::actual()->fill(['estado' => 'corriendo', 'token' => (string) Str::uuid(), 'latido_at' => now()])->save());
    $this->actingAs($admin)->postJson(route('panel.simulacion.control'), ['accion' => 'reiniciar', 'confirmacion' => 'REINICIAR'])
        ->assertStatus(422)->assertJsonValidationErrors('accion');
    // Detener con el proceso vivo lo pasa a «deteniendo» (el proceso termina solo).
    $this->actingAs($admin)->postJson(route('panel.simulacion.control'), ['accion' => 'detener'])->assertOk()->assertJsonPath('motor.estado', 'deteniendo');
    expect(ModoDemo::usar(fn () => SimulacionCiclo::count()))->toBe(12);
});

test('pausar y reanudar desde el panel cambian el estado que obedece el motor sin perder nada', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    ModoDemo::usar(function () {
        EjecutorCiclo::ejecutar();
        SimulacionMotor::actual()->fill(['estado' => 'corriendo', 'token' => (string) Str::uuid(), 'latido_at' => now()])->save();
    });

    $this->actingAs($admin)->postJson(route('panel.simulacion.control'), ['accion' => 'pausar'])->assertOk()
        ->assertJsonPath('motor.estado', 'pausada')->assertJsonPath('motor.salud', 'pausado')->assertJsonPath('motor.ciclos', 1);
    $this->actingAs($admin)->postJson(route('panel.simulacion.control'), ['accion' => 'reanudar'])->assertOk()
        ->assertJsonPath('motor.estado', 'corriendo')->assertJsonPath('motor.ciclos', 1);
    expect(LanzadorMotor::$lanzamientosFingidos)->toBe(0); // había proceso: no se lanzó otro
});

test('el comando de control muestra el estado real sin navegador', function () {
    $this->artisan('simulacion:control', ['accion' => 'estado'])
        ->expectsOutputToContain('Detenido')
        ->assertExitCode(0);
    $this->artisan('simulacion:control', ['accion' => 'borrar'])->assertExitCode(2);
});
