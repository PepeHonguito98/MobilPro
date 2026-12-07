<?php

/**
 * Etapa 14 — Presencia, actividad y alertas, centro de operaciones, análisis, roles,
 * simulador (reinicio limpio y actividad marcada), fotos demo y rutas con ids inválidos.
 *
 * Base "real" = SQLite en memoria; demo = otra SQLite en memoria (phpunit.xml).
 */

use App\Models\Actividad;
use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\SimulacionEstado;
use App\Models\User;
use App\Models\UsuarioPermiso;
use App\Models\UsuarioPresencia;
use App\Models\UsuarioRol;
use App\Models\Venta;
use App\Support\Actividad\Presencia;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\FotosDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Inventario\Stock;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\EjecutorCiclo;
use App\Support\Simulacion\Simulador;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Ana Pérez']);
    $this->otro = User::factory()->create(['name' => 'Bruno Díaz']);
    UsuarioPermiso::query()->create(['user_id' => $this->user->id, 'permiso' => 'administrar']);
    $marca = Marca::obtenerOCrear('SAMSUNG');
    $this->dispositivo = Dispositivo::create(['marca_id' => $marca->id, 'modelo' => 'Galaxy A13', 'clave' => Dispositivo::claveDe('SAMSUNG', 'Galaxy A13')]);
    $this->articulo = ArticuloInventario::create(['marca' => 'SAMSUNG', 'modelo' => 'Galaxy A13', 'marca_id' => $marca->id, 'precio_venta' => 25000,
        'stock' => 2, 'stock_minimo' => 1, 'activo' => true, 'calidad' => 'OLED']);
    DB::table('articulo_dispositivo')->insert(['articulo_inventario_id' => $this->articulo->id, 'dispositivo_id' => $this->dispositivo->id, 'principal' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->cliente = Cliente::create(['nombre' => 'Laura', 'apellido' => 'Gómez']);
    Actividad::query()->delete(); // el cliente creado arriba no cuenta
});

function e14Latido(User $u, string $pestana, array $extra = [])
{
    return test()->actingAs($u)->postJson(route('panel.presencia.latido'), $extra + ['pestana' => $pestana, 'ruta' => '/panel/ordenes/nueva']);
}

// ------------------------------------------------------------------ Correcciones (7.B)

test('una ruta con id no numérico responde 404 y no llega a la base (antes era 500 en PostgreSQL)', function () {
    $this->actingAs($this->user)->get('/panel/clientes/abc')->assertNotFound();
    $this->actingAs($this->user)->get('/panel/ordenes/abc')->assertNotFound();
    $this->actingAs($this->user)->get('/panel/ventas/1x')->assertNotFound();
    $this->actingAs($this->user)->get('/panel/inventario/abc/editar')->assertNotFound();
    $this->actingAs($this->user)->get(route('panel.clientes.show', $this->cliente))->assertOk();

    foreach (['cliente', 'orden', 'venta', 'articulo', 'equipo', 'dispositivo', 'proveedor', 'cotizacion', 'repuesto', 'adjunto', 'contacto', 'movimiento'] as $p) {
        expect(Route::getPatterns()[$p] ?? null)->toBe('[0-9]+');
    }
});

// ------------------------------------------------------------------ Presencia

test('dos usuarios conectados aparecen con pantalla y rol; varias pestañas cuentan una sola vez', function () {
    UsuarioRol::query()->create(['user_id' => $this->otro->id, 'rol' => 'asistente']);
    e14Latido($this->user, 'pestana-uno-aaaa', ['ruta' => '/panel/inventario'])->assertOk();
    // Etapa 16A: los contadores solo los recibe quien ve la actividad (no el asistente).
    e14Latido($this->otro, 'pestana-dos-aaaa', ['inactivo_ms' => 60_000])->assertOk()->assertJsonPath('conectados', 0);
    e14Latido($this->otro, 'pestana-dos-bbbb', ['ruta' => '/panel/ventas/nueva'])->assertOk();
    e14Latido($this->user, 'pestana-uno-aaaa', ['ruta' => '/panel/inventario'])->assertOk()->assertJsonPath('conectados', 2);

    $lista = collect(Presencia::lista($this->user))->keyBy('nombre');
    expect($lista)->toHaveCount(2)
        ->and($lista['Bruno Díaz']['estado'])->toBe('conectado')
        ->and($lista['Bruno Díaz']['rol_texto'])->toBe('Asistente')
        ->and($lista['Bruno Díaz']['pestanas'])->toBe(2)
        ->and($lista['Bruno Díaz']['haciendo'])->toBe('Registrando una venta')
        ->and($lista['Ana Pérez']['modulo'])->toBe('Inventario')
        ->and($lista['Ana Pérez']['rol_texto'])->toBe('Sin rol asignado')
        ->and($lista['Ana Pérez']['iniciales'])->toBe('AP');
});

test('inactividad, pérdida de conexión, pestaña cerrada y cierre de sesión', function () {
    // Sin usar hace 6 minutos: inactivo.
    e14Latido($this->otro, 'pestana-dos-aaaa', ['inactivo_ms' => 6 * 60_000])->assertOk();
    expect(collect(Presencia::lista($this->user))->firstWhere('id', $this->otro->id)['estado'])->toBe('inactivo');

    // Sin latido hace más de 2 minutos (se cortó la conexión o se suspendió la PC): desconectado.
    $this->travel(3)->minutes();
    $fila = collect(Presencia::lista($this->user))->firstWhere('id', $this->otro->id);
    expect($fila['estado'])->toBe('desconectado')->and($fila['haciendo'])->toBeNull();

    // Vuelve; cierra la pestaña: desconectado enseguida.
    e14Latido($this->otro, 'pestana-dos-aaaa')->assertOk();
    $this->actingAs($this->otro)->postJson(route('panel.presencia.salir'), ['pestana' => 'pestana-dos-aaaa'])->assertOk();
    expect(collect(Presencia::lista($this->user))->firstWhere('id', $this->otro->id)['estado'])->toBe('desconectado');

    // Cerrar sesión cierra las pestañas de ESA sesión (otra sesión del mismo usuario sigue).
    foreach (['sesion-a' => 'pestana-ses-aaaa', 'sesion-b' => 'pestana-ses-bbbb'] as $sesion => $pestana) {
        Presencia::latido($this->otro, $sesion, ['pestana' => $pestana], false);
    }
    Presencia::cerrarSesion($this->otro, 'sesion-a');
    expect(UsuarioPresencia::query()->where('user_id', $this->otro->id)->whereNull('cerrada_at')->pluck('pestana')->all())->toBe(['pestana-ses-bbbb']);
    // El cierre de sesión de Laravel dispara lo mismo (evento Logout).
    $this->actingAs($this->otro)->post(route('logout.store'))->assertRedirect();
    $this->assertGuest();

    // Usuarios registrados que nunca se conectaron no aparecen.
    User::factory()->create(['name' => 'Nunca Entró']);
    expect(collect(Presencia::lista($this->user))->pluck('nombre'))->not->toContain('Nunca Entró');
});

test('el latido no estira la sesión para siempre: sin uso durante su vida útil, la sesión se cierra', function () {
    $minutos = (int) config('session.lifetime');
    e14Latido($this->otro, 'pestana-dos-aaaa', ['inactivo_ms' => ($minutos + 1) * 60_000])
        ->assertStatus(401)->assertJsonPath('sesion_vencida', true);
    $this->assertGuest();
});

test('el latido valida la pestaña y exige sesión', function () {
    $this->postJson(route('panel.presencia.latido'), ['pestana' => 'pestana-uno-aaaa'])->assertUnauthorized();
    e14Latido($this->user, '../../etc')->assertUnprocessable();
});

// ------------------------------------------------------------------ Actividad y alertas

test('las operaciones reales generan actividad: orden, cambio de estado, venta, pago y alerta de stock sin duplicar', function () {
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), [
        'cliente_id' => $this->cliente->id, 'dispositivo_id' => $this->dispositivo->id, 'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'si', 'funda' => 'no', 'desbloqueo' => 'no_informado', 'falla_declarada' => 'No carga', 'categoria_cliente' => 'minorista', 'como_se_dano' => 'Caída', 'precio_modalidad' => 'fijo', 'precio_desde' => '90000',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'),
        'checklist' => [['item' => 'enciende', 'resultado' => 'funciona']],
    ])->assertSessionHasNoErrors();
    $orden = OrdenReparacion::sole();
    $this->actingAs($this->user)->post(route('panel.ordenes.estado', $orden), ['estado' => 'en_diagnostico'])->assertSessionHasNoErrors();

    // Venta que deja el módulo en 0: venta + pago + "sin stock" (una sola alerta).
    $this->actingAs($this->user)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $this->articulo->id, 'cantidad' => 2]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '50000']], 'descuento' => '0',
    ])->assertSessionHasNoErrors();

    $acciones = Actividad::query()->orderBy('id')->pluck('accion')->all();
    expect($acciones)->toContain('orden_creada', 'orden_estado', 'venta_registrada', 'pago_registrado', 'sin_stock')
        ->and(Actividad::query()->where('accion', 'sin_stock')->count())->toBe(1)
        ->and(Actividad::query()->where('simulada', true)->count())->toBe(0)
        ->and(Actividad::query()->where('accion', 'venta_registrada')->value('user_id'))->toBe($this->user->id);

    // Un movimiento más sobre el mismo producto sin stock no repite la alerta…
    Stock::mover($this->articulo->fresh(), 1, 'ajuste_manual', null, $this->user, 'Conteo');
    Stock::mover($this->articulo->fresh(), -1, 'ajuste_manual', null, $this->user, 'Dañado');
    expect(Actividad::query()->where('accion', 'sin_stock')->count())->toBe(2); // se resolvió y volvió a pasar: alerta nueva

    // …y nunca hay dos alertas vigentes con la misma clave.
    expect(Actividad::query()->whereNotNull('clave')->selectRaw('clave, COUNT(*) c')->groupBy('clave')->having('c', '>', 1)->count())->toBe(0);
});

test('las alertas se marcan como leídas por usuario; los inicios de sesión solo los ve quien administra', function () {
    $this->actingAs($this->user)->post(route('panel.ordenes.store'), [
        'cliente_id' => $this->cliente->id, 'dispositivo_id' => $this->dispositivo->id, 'tipo_dispositivo' => 'celular',
        'estado_encendido' => 'enciende', 'porta_sim' => 'no', 'chip_memoria' => 'si', 'funda' => 'no', 'desbloqueo' => 'no_informado', 'falla_declarada' => 'Pantalla rota', 'categoria_cliente' => 'minorista', 'como_se_dano' => 'Caída', 'precio_modalidad' => 'fijo', 'precio_desde' => '90000',
        'fecha_ingreso' => now(CuentaCorriente::ZONA)->subHour()->format('Y-m-d\TH:i'),
    ])->assertSessionHasNoErrors();
    Stock::mover($this->articulo->fresh(), -1, 'ajuste_manual', null, $this->user, 'Dañado'); // queda 1 = mínimo: stock bajo
    RegistroActividad::registrar('sesion', 'inicio_sesion', 'info', 'Inició sesión', ['usuario' => $this->user, 'solo_admin' => true]);

    $admin = $this->actingAs($this->user)->getJson(route('panel.operaciones.novedades', ['desde' => 0]))->assertOk();
    expect(collect($admin->json('eventos'))->pluck('accion'))->toContain('inicio_sesion', 'stock_bajo', 'orden_creada')
        ->and($admin->json('contadores.alertas_sin_leer'))->toBe(1);

    // Etapa 16A: un socio ve la actividad pero no los eventos reservados a quien administra.
    UsuarioRol::query()->create(['user_id' => $this->otro->id, 'rol' => 'socio']);
    $otro = $this->actingAs($this->otro)->getJson(route('panel.operaciones.novedades', ['desde' => 0]))->assertOk();
    expect(collect($otro->json('eventos'))->pluck('accion'))->not->toContain('inicio_sesion');

    $id = Actividad::query()->where('accion', 'stock_bajo')->value('id');
    $this->actingAs($this->user)->postJson(route('panel.operaciones.leidas'), ['ids' => [$id]])->assertOk()->assertJsonPath('contadores.alertas_sin_leer', 0);
    // Leída para quien la marcó, no para los demás.
    $this->actingAs($this->otro)->getJson(route('panel.operaciones.novedades'))->assertJsonPath('contadores.alertas_sin_leer', 1);
    $this->actingAs($this->otro)->postJson(route('panel.operaciones.leidas'), ['todas' => true])->assertJsonPath('contadores.alertas_sin_leer', 0);

    // Historial con filtros y "desde" para novedades.
    $max = (int) Actividad::max('id');
    $this->actingAs($this->user)->getJson(route('panel.operaciones.novedades', ['desde' => $max]))->assertJsonCount(0, 'eventos');
    $h = $this->actingAs($this->user)->getJson(route('panel.operaciones.historial', ['modulo' => 'inventario']))->assertOk();
    expect(collect($h->json('eventos'))->pluck('modulo')->unique()->all())->toBe(['inventario']);
});

test('el centro de operaciones y el análisis se muestran con datos reales del backend', function () {
    e14Latido($this->otro, 'pestana-dos-aaaa')->assertOk();
    $this->actingAs($this->user)->get(route('panel.operaciones'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Operaciones/Index')
        ->where('demo', false)
        ->has('presencia', 1)
        ->where('presencia.0.nombre', 'Bruno Díaz')
        ->has('niveles', 5));

    $this->actingAs($this->user)->post(route('panel.ventas.store'), [
        'lineas' => [['tipo' => 'articulo', 'id' => $this->articulo->id, 'cantidad' => 1]],
        'pagos' => [['medio' => 'efectivo', 'importe' => '25000']], 'descuento' => '0',
    ])->assertSessionHasNoErrors();

    $this->actingAs($this->user)->get(route('panel.analisis'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Analisis/Index')
        ->where('ventas.cantidad', 1)
        ->where('ventas.total', '25000.00')
        ->where('ventas.cobrado_ventas', '25000.00')
        ->where('ventas.modulos_vendidos', 1)
        ->where('modulos_usados.0.id', $this->articulo->id)
        ->where('stock.bajo', 1));
});

test('solo quien administra asigna roles (etapa 16A: en Administración → Usuarios)', function () {
    UsuarioRol::query()->create(['user_id' => $this->otro->id, 'rol' => 'socio']);
    $datos = fn (string $rol) => ['nombre' => 'Bruno Díaz', 'email' => $this->otro->email, 'rol' => $rol];
    $this->actingAs($this->otro)->put(route('panel.usuarios.update', $this->user), ['nombre' => 'Ana Pérez', 'email' => $this->user->email, 'rol' => 'tecnico'])->assertForbidden();
    $this->actingAs($this->user)->put(route('panel.usuarios.update', $this->otro), $datos('tecnico'))->assertSessionHasNoErrors();
    expect($this->otro->fresh()->rol())->toBe('tecnico')->and($this->otro->fresh()->tienePermiso('administrar'))->toBeFalse();
    $this->actingAs($this->user)->put(route('panel.usuarios.update', $this->otro), $datos('gerente'))->assertSessionHasErrors('rol');
    expect($this->otro->fresh()->rol())->toBe('tecnico');
});

// ------------------------------------------------------------------ Simulador

test('el simulador recorre los cuatro escenarios con operaciones coherentes y su actividad queda marcada en la demo', function () {
    PreparadorDemo::preparar();
    $realAntes = [DB::table('actividades')->count(), (int) ArticuloInventario::sum('stock'), Venta::count()];

    ModoDemo::usar(function () {
        foreach (['jornada', 'taller', 'mostrador', 'reparacion'] as $escenario) {
            ControlMotor::escenario($escenario);
            foreach (range(1, 12) as $_) {
                EjecutorCiclo::ejecutar();
            }
        }
        expect(Actividad::query()->count())->toBeGreaterThan(10)
            ->and(Actividad::query()->where('simulada', false)->count())->toBe(0)
            ->and(DB::table('articulos_inventario')->where('stock', '<', 0)->count())->toBe(0)
            ->and(DB::table('equipos_venta')->where('stock', '<', 0)->count())->toBe(0)
            ->and(Stock::diferencias())->toBe([])
            ->and(Venta::query()->where('total', '<=', 0)->count())->toBe(0)
            ->and(OrdenReparacion::query()->count())->toBeGreaterThan(0);
        // Cada venta tiene sus líneas y sus pagos no superan el total.
        foreach (Venta::with('detalles', 'pagos')->get() as $v) {
            expect($v->detalles->count())->toBeGreaterThan(0)
                ->and((float) $v->pagos->sum('importe'))->toBeLessThanOrEqual((float) $v->total + 0.001);
        }
    });

    expect([DB::table('actividades')->count(), (int) ArticuloInventario::sum('stock'), Venta::count()])->toBe($realAntes);
});

test('etapa R0: el intervalo entre ciclos se configura desde el panel y solo acepta valores permitidos', function () {
    PreparadorDemo::preparar();
    $this->user->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($this->user)->getJson(route('panel.simulacion.estado'))->assertJsonPath('motor.intervalo_ms', 5000);
    $this->actingAs($this->user)->postJson(route('panel.simulacion.control'), ['accion' => 'intervalo', 'valor' => '10000'])->assertOk()->assertJsonPath('motor.intervalo_ms', 10000);
    $this->actingAs($this->user)->postJson(route('panel.simulacion.control'), ['accion' => 'intervalo', 'valor' => '7'])->assertStatus(422);
    $this->actingAs($this->user)->getJson(route('panel.simulacion.estado'))->assertJsonPath('motor.intervalo_ms', 10000);
});

test('reiniciar deja la demo en el estado inicial, sin duplicar, y conserva escenario y velocidad', function () {
    $this->articulo->update(['stock' => 60]);
    PreparadorDemo::preparar();
    $this->artisan('demo:cargar')->assertSuccessful();
    $realAntes = [Cliente::count(), (int) ArticuloInventario::sum('stock'), DB::table('actividades')->count()];

    $inicial = ModoDemo::usar(fn () => [Cliente::count(), OrdenReparacion::count(), Venta::count(), (int) ArticuloInventario::sum('stock')]);
    expect(array_slice($inicial, 0, 2))->toBe([100, 20])->and($inicial[2])->toBeGreaterThan(0);

    ModoDemo::usar(function () use ($inicial) {
        ControlMotor::escenario('mostrador');
        foreach (range(1, 10) as $_) {
            EjecutorCiclo::ejecutar();
        }
        expect(Venta::count())->toBeGreaterThan($inicial[2]);
        ControlMotor::reiniciar();
        ControlMotor::reiniciar(); // dos veces: sigue igual
    });

    ModoDemo::usar(function () use ($inicial) {
        expect([Cliente::count(), OrdenReparacion::count(), Venta::count(), (int) ArticuloInventario::sum('stock')])->toBe($inicial)
            ->and(Actividad::count())->toBe(0)
            ->and(DB::table('simulacion_eventos')->count())->toBe(0)
            ->and(DB::table('simulacion_ciclos')->count())->toBe(0)
            ->and(SimulacionEstado::actual()->only(['estado', 'escenario', 'velocidad', 'pasos']))
            ->toBe(['estado' => 'detenida', 'escenario' => 'jornada', 'velocidad' => 1, 'pasos' => 0]); // etapa 21: escenario y velocidad vuelven al inicio
    });
    expect([Cliente::count(), (int) ArticuloInventario::sum('stock'), DB::table('actividades')->count()])->toBe($realAntes);
});

// ------------------------------------------------------------------ Fotos demo

test('las fotos ilustrativas solo existen en el modo simulación', function () {
    expect(FotosDemo::para('equipo', 'SAMSUNG', 1))->toBeNull();
    $this->actingAs($this->user)->get(route('panel.fotos-demo', 'cualquiera.jpg'))->assertNotFound();
    $this->actingAs($this->user)->get(route('panel.inventario'))->assertInertia(fn (Assert $p) => $p->where('articulos.data.0.foto', null));
});
