<?php

/**
 * Simulador integral — bloque 2: R3 (empleados virtuales), R4 (comportamiento y
 * productividad) y R5 (nómina y costos laborales), integrados con R0–R2.
 *
 * SQLite en memoria (real y demo). El reloj virtual se mueve con tick() (avance normal) y
 * avanzar() (avance manual); el motor como proceso se prueba con el comando real.
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\OrdenControlCalidad;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\SimulacionAsignacion;
use App\Models\SimulacionClienteEspera;
use App\Models\SimulacionComision;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEmpleadoTarea;
use App\Models\SimulacionEvento;
use App\Models\SimulacionJornada;
use App\Models\SimulacionLiquidacion;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionPuntoControl;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Models\Venta;
use App\Support\Actividad\RegistroActividad;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Demo\ReinicioDemo;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Corridas\PuntosControl;
use App\Support\Simulacion\Corridas\ResultadosCorrida;
use App\Support\Simulacion\Motor\LanzadorMotor;
use App\Support\Simulacion\Motor\PasoSimulacion;
use App\Support\Simulacion\Personal\CatalogoPersonal;
use App\Support\Simulacion\Personal\ComportamientoEmpleados;
use App\Support\Simulacion\Personal\Empleados;
use App\Support\Simulacion\Personal\Nomina;
use App\Support\Simulacion\Personal\Personal;
use App\Support\Simulacion\Personal\UsuariosVirtuales;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

const B2_ZONA = 'America/Argentina/Buenos_Aires';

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
    Personal::olvidar();
    LanzadorMotor::$lanzamientosFingidos = 0;
    LanzadorMotor::$respuestaFingida = null;
    config(['simulacion.fallo_prueba' => null, 'simulacion.puntos_automaticos' => false, 'simulacion.confirmacion_ms' => 0]);
});

afterEach(function () {
    foreach (ModoDemo::usar(fn () => SimulacionPuntoControl::query()->pluck('archivo')) as $archivo) {
        if ($archivo) {
            @unlink(storage_path('app/'.$archivo));
        }
    }
});

/** Horario de lunes a viernes (o los días indicados), con descanso no pago. */
function b2Horario(string $entrada = '09:00', string $salida = '18:00', array $dias = [1, 2, 3, 4, 5], ?array $descanso = ['inicio' => '13:00', 'minutos' => 60, 'pago' => false]): array
{
    $h = [];
    foreach (range(1, 7) as $d) {
        $h[(string) $d] = in_array($d, $dias, true) ? ['entrada' => $entrada, 'salida' => $salida] : null;
    }

    return ['dias' => $h, 'descanso' => $descanso ?? ['inicio' => null, 'minutos' => 0, 'pago' => false]];
}

function b2Datos(array $cambios = []): array
{
    return array_merge([
        'nombre' => 'Ana', 'apellido' => 'Prueba', 'rol' => 'tecnico', 'capacidades' => ['diagnostico', 'cotizacion', 'reparacion', 'control_calidad'],
        'especialidades' => [], 'habilidades' => ['tecnica' => 3, 'atencion' => 3, 'ventas' => 3, 'administracion' => 3, 'calidad' => 3],
        'experiencia_meses' => 36, 'autonomia' => 5, 'productividad' => 100, 'dificultad_maxima' => 5, 'max_ordenes' => 6, 'horario' => b2Horario(),
        'asistencia_pct' => 100, 'puntualidad_pct' => 100, 'permite_extra' => false, 'max_extra_min' => 0, 'objetivos' => [], 'modalidad' => 'mensual',
        'sueldo' => 1040000, 'comisiones' => [], 'bono_presentismo' => 0,
    ], $cambios);
}

function b2Empleado(array $cambios = []): SimulacionEmpleado
{
    return ModoDemo::usar(fn () => Empleados::crear(b2Datos($cambios)));
}

/** Calendario fijo: lunes a viernes 09:00–18:00, sábado 09:00–13:00. 2026-12-07 es lunes. */
function b2Corrida(array $datos = [], array $calendario = []): SimulacionCorrida
{
    $semana = [];
    foreach (range(1, 5) as $d) {
        $semana[$d] = ['apertura' => '09:00', 'cierre' => '18:00'];
    }

    return ModoDemo::usar(fn () => Corridas::iniciar(Corridas::crear(array_merge([
        'nombre' => 'Personal', 'inicio' => '2026-12-07T08:00', 'escenario' => 'jornada', 'velocidad' => 1, 'operaciones_por_hora' => 1, 'ritmo' => 'tiempo',
        'fuera_de_horario' => false, 'calendario' => array_merge(['semana' => $semana + [6 => ['apertura' => '09:00', 'cierre' => '13:00'], 7 => null], 'feriados' => [], 'especiales' => []], $calendario),
    ], $datos))));
}

function b2Activar(array $config = []): void
{
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true] + ($config ? ['config' => $config] : [])));
}

/** Un paso del motor después de que el reloj avanzó $minutos (sin clientes nuevos salvo que se pida). */
function b2Paso(int $minutos, bool $llegadas = false): array
{
    return ModoDemo::usar(function () use ($minutos, $llegadas) {
        RelojVirtual::tick($minutos * 60_000);
        if (! $llegadas) {
            SimulacionReloj::query()->update(['credito' => 0]);
        }

        return PasoSimulacion::ejecutar(null);
    });
}

function b2Hora(): CarbonImmutable
{
    return ModoDemo::usar(fn () => RelojVirtual::instante()->setTimezone(B2_ZONA));
}

/** Orden real recibida en la demo (como lo haría la recepción) para un tipo de trabajo. */
function b2Orden(string $plantilla, string $hora = '2026-12-07 08:00'): OrdenReparacion
{
    return ModoDemo::usar(fn () => RelojNegocio::congelar(CarbonImmutable::parse($hora, B2_ZONA), fn () => RegistroActividad::comoSimulacion(function () use ($plantilla, $hora) {
        $tipo = GeneradorDemo::tipoTrabajo($plantilla);
        expect($tipo)->not->toBeNull();

        return RegistroOrden::crear([
            'cliente_id' => GeneradorDemo::crearCliente(Cliente::withTrashed()->count() + 1)->id, 'dispositivo_id' => Dispositivo::query()->orderBy('id')->first()->id,
            'tipo_dispositivo' => 'celular', 'color' => 'Negro', 'como_se_dano' => 'Caída', 'estado_encendido' => 'enciende', 'desbloqueo' => 'no_informado',
            'fecha_ingreso' => CarbonImmutable::parse($hora, B2_ZONA)->format('Y-m-d H:i:s'), 'falla_declarada' => 'Falla de prueba',
            'fecha_estimada' => '2026-12-11', 'medio_comunicacion' => 'whatsapp', 'checklist' => [['item' => 'enciende', 'resultado' => 'funciona']],
            'accesorios' => [], 'observaciones_recepcion' => 'Prueba', 'tipos_trabajo' => [$tipo->id],
        ], User::query()->findOrFail(1_000_005));
    })));
}

function b2Cliente(string $tipo, string $hora = '2026-12-07 09:00'): SimulacionClienteEspera
{
    return ModoDemo::usar(fn () => SimulacionClienteEspera::query()->create(['corrida_id' => SimulacionCorrida::activa()->id, 'tipo' => $tipo,
        'llegada' => CarbonImmutable::parse($hora, B2_ZONA)->utc(), 'estado' => 'esperando']));
}

/** La base real nunca cambia por la simulación. */
function b2HuellaReal(): array
{
    $real = DB::connection(ModoDemo::conexionReal());
    $h = [];
    foreach (['users', 'usuario_roles', 'clientes', 'ordenes_reparacion', 'ventas', 'cliente_movimientos', 'inventario_movimientos', 'caja_movimientos', 'asientos',
        'actividades', 'simulacion_empleados', 'simulacion_personal', 'simulacion_empleado_tareas', 'simulacion_jornadas', 'simulacion_comisiones',
        'simulacion_liquidaciones', 'simulacion_clientes_espera', 'simulacion_asignaciones'] as $t) {
        $h[$t] = $real->table($t)->count();
    }
    $h['stock'] = $real->table('articulos_inventario')->orderBy('id')->pluck('stock', 'id')->all();

    return $h;
}

// ================================================================== R3 — empleados virtuales

// S6 reemplaza la regla de R3 «un empleado virtual no es un usuario»: ahora cada empleado tiene su
// usuario en la base DEMO (nunca en la real) con su rol de MobilPro; los usuarios y roles reales no cambian.
test('R3/S6: crear, editar, activar y desactivar empleados; validación; cada uno con su usuario en la demo y ningún rol real tocado', function () {
    $real = b2HuellaReal();
    $usuariosDemo = ModoDemo::usar(fn () => User::query()->count());

    $e = b2Empleado(['nombre' => 'Lucía', 'apellido' => 'Romero', 'rol' => 'vendedor', 'capacidades' => ['venta', 'entrega'], 'modalidad' => 'jornal', 'sueldo' => 30000]);
    expect($e->actor_id)->toBe(UsuariosVirtuales::idPara($e))->and($e->etiqueta())->toBe('Lucía Romero (Vendedor)')->and($e->especialidades)->toBe([])
        ->and(ModoDemo::usar(fn () => UsuariosVirtuales::rolDe($e)))->toBe('vendedor')
        ->and(ModoDemo::usar(fn () => User::query()->find($e->actor_id)?->name))->toBe('Lucía Romero');

    ModoDemo::usar(function () use ($e) {
        // Editar: cambia el rol (y con él la identidad con la que opera) y la productividad.
        $e2 = Empleados::actualizar($e, b2Datos(['nombre' => 'Lucía', 'apellido' => 'Romero', 'rol' => 'recepcion', 'capacidades' => ['recepcion', 'entrega', 'atencion'],
            'productividad' => 120, 'modalidad' => 'jornal', 'sueldo' => 32000]));
        expect($e2->rol)->toBe('recepcion')->and($e2->actor_id)->toBe(UsuariosVirtuales::idPara($e))->and($e2->productividad)->toBe(120)->and((string) $e2->sueldo)->toBe('32000.00')
            ->and(UsuariosVirtuales::rolDe($e2))->toBe('vendedor');

        // Validación: sin sueldo, capacidad que el rol no admite, salida antes de la entrada, sin días.
        $errores = function (array $datos) {
            try {
                Empleados::crear(b2Datos($datos));
            } catch (ValidationException $ex) {
                return array_keys($ex->errors());
            }

            return [];
        };
        expect($errores(['sueldo' => null]))->toContain('sueldo')
            ->and($errores(['rol' => 'vendedor', 'capacidades' => ['venta', 'reparacion']]))->toContain('capacidades.1')
            ->and($errores(['horario' => b2Horario('18:00', '09:00')]))->toContain('horario.dias.1.salida')
            ->and($errores(['horario' => b2Horario(dias: [])]))->toContain('horario.dias')
            ->and($errores(['permite_extra' => true, 'max_extra_min' => 0]))->toContain('max_extra_min');

        // Activar y desactivar.
        expect(Empleados::cambiarEstado($e2, 'inactivo'))->toContain('Desactivado')
            ->and($e2->fresh()->estado_laboral)->toBe('inactivo')
            ->and(User::query()->find($e2->actor_id)->activo)->toBeFalse()
            ->and(fn () => Empleados::cambiarEstado($e2->fresh(), 'inactivo'))->toThrow(ValidationException::class);
        Empleados::cambiarEstado($e2->fresh(), 'activo');
        expect($e2->fresh()->estado_laboral)->toBe('activo')->and(User::query()->find($e2->actor_id)->activo)->toBeTrue()
            ->and(SimulacionEvento::query()->where('codigo', 'personal.estado')->count())->toBe(2);
    });

    // Un solo usuario nuevo, en la demo (los intentos inválidos no crean nada); en la real, ni usuarios ni roles.
    expect(ModoDemo::usar(fn () => User::query()->count()))->toBe($usuariosDemo + 1)->and(b2HuellaReal())->toBe($real);
});

test('R3: el panel del centro crea, edita y desactiva empleados con permiso; sin permiso o sin simulación no opera', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($admin);

    $r = $this->postJson('/panel/simulacion/empleados', b2Datos(['nombre' => 'Diego']))->assertOk();
    $id = collect($r->json('empleados'))->firstWhere('nombre', 'Diego')['id'];
    expect($r->json('catalogo.roles'))->toHaveCount(4)->and($r->json('personal.activo'))->toBeFalse();
    $this->putJson("/panel/simulacion/empleados/{$id}", b2Datos(['nombre' => 'Diego', 'autonomia' => 2]))->assertOk()
        ->assertJsonPath('empleados.0.autonomia', 2);
    $this->postJson("/panel/simulacion/empleados/{$id}/estado", ['estado' => 'inactivo'])->assertOk()->assertJsonPath('empleados.0.estado_laboral', 'inactivo');
    $this->postJson('/panel/simulacion/empleados', b2Datos(['sueldo' => 0]))->assertStatus(422)->assertJsonValidationErrors('sueldo');
    $this->putJson('/panel/simulacion/personal', ['activo' => true])->assertOk()->assertJsonPath('personal.activo', true);
    $this->getJson('/panel/simulacion/nomina')->assertOk();

    // Sin el permiso del simulador.
    $vendedor = e17Usuario('vendedor');
    $vendedor->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($vendedor)->postJson('/panel/simulacion/empleados', b2Datos())->assertForbidden();
    // Sin el modo simulación activo.
    $admin->forceFill(['preferencias' => ['simulacion' => false]])->save();
    $this->actingAs($admin->fresh())->getJson('/panel/simulacion/personal')->assertStatus(409);
});

test('R3/R5: horario individual, días laborales y descanso: solo está disponible cuando le toca trabajar', function () {
    b2Corrida();
    b2Activar();
    $e = b2Empleado(['horario' => b2Horario('09:00', '13:00', [1, 2, 3, 4, 5], ['inicio' => '11:00', 'minutos' => 30, 'pago' => false])]);

    b2Paso(30); // 08:30: todavía no entró
    ModoDemo::usar(function () use ($e) {
        $c = SimulacionCorrida::activa();
        $j = SimulacionJornada::query()->where('empleado_id', $e->id)->firstOrFail();
        expect($j->asistencia)->toBe('presente')->and($j->minutos_programados)->toBe(210) // 4 h menos 30 min de descanso
            ->and(ComportamientoEmpleados::libres(CarbonImmutable::parse('2026-12-07 08:30', B2_ZONA), $c->id))->toBe([])
            ->and(ComportamientoEmpleados::libres(CarbonImmutable::parse('2026-12-07 10:00', B2_ZONA), $c->id))->toHaveCount(1)
            ->and(ComportamientoEmpleados::libres(CarbonImmutable::parse('2026-12-07 11:10', B2_ZONA), $c->id))->toBe([]) // en el descanso
            ->and(ComportamientoEmpleados::libres(CarbonImmutable::parse('2026-12-07 13:00', B2_ZONA), $c->id))->toBe([]); // ya salió

        // Una semana: trabaja de lunes a viernes; el sábado (abierto) no le toca.
        RelojVirtual::avanzar('dias', 6);
        $fechas = SimulacionJornada::query()->where('empleado_id', $e->id)->orderBy('fecha')->get()->map(fn ($j) => $j->fecha->format('Y-m-d'))->all();
        expect($fechas)->toBe(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'])
            ->and(SimulacionJornada::query()->where('estado', 'cerrada')->count())->toBe(5);
    });
});

// ================================================================== R4 — comportamiento

test('R4: especialidades y dificultad: cada técnico recibe tareas compatibles y nadie toma lo que lo supera', function () {
    b2Corrida(['inicio' => '2026-12-07T09:00']);
    b2Activar();
    $energia = b2Empleado(['nombre' => 'Eva', 'especialidades' => ['energia']]);
    $pantallas = b2Empleado(['nombre' => 'Pablo', 'especialidades' => ['pantallas']]);
    $limitado = b2Empleado(['nombre' => 'Iván', 'especialidades' => [], 'dificultad_maxima' => 3]);
    $bateria = b2Orden('Cambio de batería');
    $modulo = b2Orden('Cambio de módulo / pantalla');
    $humedad = b2Orden('Daño por humedad'); // dificultad 5: solo un generalista sin límite podría

    b2Paso(1);
    ModoDemo::usar(function () use ($energia, $pantallas, $limitado, $bateria, $modulo, $humedad) {
        $resp = SimulacionAsignacion::query()->pluck('empleado_id', 'orden_id');
        expect($resp[$bateria->id] ?? null)->toBe($energia->id)
            ->and($resp[$modulo->id] ?? null)->toBe($pantallas->id)
            ->and($resp->has($humedad->id))->toBeFalse()
            ->and(SimulacionEmpleadoTarea::query()->where('empleado_id', $limitado->id)->exists())->toBeFalse()
            // La toma es la real del taller: la orden quedó asignada y en diagnóstico.
            ->and($bateria->fresh()->estado)->toBe('en_diagnostico')->and($bateria->fresh()->tecnico_id)->not->toBeNull()
            ->and(SimulacionEvento::query()->where('codigo', 'orden.tomada')->where('actor', 'Eva Prueba (Técnico)')->exists())->toBeTrue();
    });
});

test('R4: disponibilidad y duplicados: ocupado no toma otra tarea; una orden no la toman dos', function () {
    b2Corrida(['inicio' => '2026-12-07T09:00']);
    b2Activar();
    $a = b2Empleado(['nombre' => 'Ana']);
    $o1 = b2Orden('Cambio de batería');
    $o2 = b2Orden('Cambio de batería');

    b2Paso(1);
    ModoDemo::usar(function () use ($a) {
        $tareas = SimulacionEmpleadoTarea::query()->where('empleado_id', $a->id)->get();
        expect($tareas)->toHaveCount(1)->and($tareas[0]->estado)->toBe('en_curso')
            ->and(SimulacionAsignacion::query()->count())->toBe(1)
            ->and(ComportamientoEmpleados::elegir(CarbonImmutable::parse('2026-12-07 09:02', B2_ZONA), SimulacionCorrida::activa()->id))->toBeNull();
        // La base impide duplicar: misma tarea activa o segundo trabajo del mismo empleado.
        $dup = fn (array $c) => SimulacionEmpleadoTarea::query()->create(array_merge(['empleado_id' => $a->id + 50, 'tipo' => 'diagnostico', 'clave' => 'x', 'estado' => 'en_curso',
            'inicio' => now()], $c));
        expect(fn () => $dup(['clave' => $tareas[0]->clave, 'clave_activa' => $tareas[0]->clave]))->toThrow(UniqueConstraintViolationException::class)
            ->and(fn () => $dup(['clave' => 'otra', 'clave_activa' => 'otra', 'empleado_activo' => $a->id]))->toThrow(UniqueConstraintViolationException::class);
    });

    // Un segundo técnico toma la otra orden, nunca la misma.
    b2Empleado(['nombre' => 'Beto']);
    b2Paso(1);
    ModoDemo::usar(function () use ($o1, $o2) {
        expect(SimulacionAsignacion::query()->pluck('orden_id')->sort()->values()->all())->toBe([$o1->id, $o2->id])
            ->and(SimulacionEmpleadoTarea::query()->whereNotNull('clave_activa')->pluck('clave_activa')->duplicates()->all())->toBe([]);
    });
});

test('R4: una tarea que el sistema rechaza varias veces deja de intentarse (sin bucles de reintentos)', function () {
    b2Corrida(['inicio' => '2026-12-07T09:00']);
    b2Activar();
    $a = b2Empleado(['nombre' => 'Ana']);
    $o = b2Orden('Cambio de batería');
    $t = CarbonImmutable::parse('2026-12-07 09:00', B2_ZONA);
    // Tres rechazos (de otros empleados) en el último día virtual: nadie la vuelve a intentar.
    ModoDemo::usar(function () use ($a, $o, $t) {
        foreach ([1, 2, 3] as $i) {
            SimulacionEmpleadoTarea::query()->create(['corrida_id' => SimulacionCorrida::activa()->id, 'empleado_id' => $a->id + 100 + $i, 'tipo' => 'diagnostico',
                'clave' => 'orden:'.$o->id, 'estado' => 'fallida', 'inicio' => $t->subHours(20)->utc(), 'fin' => $t->subHours(20 - $i)->utc(), 'resultado' => 'Rechazada: prueba']);
        }
    });
    b2Paso(1);
    ModoDemo::usar(function () use ($a, $o, $t) {
        $corrida = SimulacionCorrida::activa()->id;
        expect(SimulacionEmpleadoTarea::query()->where('empleado_id', $a->id)->count())->toBe(0)
            ->and(ComportamientoEmpleados::elegir($t->addMinutes(1), $corrida))->toBeNull();
        // Con menos rechazos que el límite, la tarea vuelve a estar disponible.
        SimulacionEmpleadoTarea::query()->where('estado', 'fallida')->orderBy('id')->first()->delete();
        expect(ComportamientoEmpleados::elegir($t->addMinutes(1), $corrida)['tarea']['clave'] ?? null)->toBe('orden:'.$o->id);
    });
});

test('R4: experiencia, productividad y carga cambian la duración y los errores; las decisiones son reproducibles', function () {
    $senior = b2Empleado(['nombre' => 'Senior', 'experiencia_meses' => 96, 'productividad' => 130, 'habilidades' => ['tecnica' => 5]]);
    $junior = b2Empleado(['nombre' => 'Junior', 'experiencia_meses' => 2, 'productividad' => 80, 'habilidades' => ['tecnica' => 1]]);
    $especialista = b2Empleado(['nombre' => 'Espe', 'especialidades' => ['placa']]);
    $c = ['tipo' => 'reparacion', 'clave' => 'orden:1', 'dificultad' => 5, 'plantilla' => 'Daño por humedad'];
    $min = fn ($e, int $carga = 0) => ComportamientoEmpleados::minutos($e, $c, $carga, new GeneradorDemo(42));

    expect($min($senior))->toBeLessThan($min($junior))
        ->and($min($especialista))->toBeLessThan($min(b2Empleado(['nombre' => 'Gene'])))
        ->and($min($junior, 14))->toBeGreaterThan($min($junior, 0)) // cansancio por carga del día
        ->and(ComportamientoEmpleados::probabilidadError($junior, $c, 0))->toBeGreaterThan(ComportamientoEmpleados::probabilidadError($senior, $c, 0))
        ->and(ComportamientoEmpleados::probabilidadError($junior, $facil = ['tipo' => 'reparacion', 'dificultad' => 2, 'plantilla' => 'Cambio de módulo / pantalla'], 12))
        ->toBeGreaterThan(ComportamientoEmpleados::probabilidadError($junior, $facil, 0))
        ->and(ComportamientoEmpleados::probabilidadError($senior, ['tipo' => 'reparacion', 'dificultad' => 1, 'plantilla' => 'Cambio de batería'], 0))->toBeLessThan(
            ComportamientoEmpleados::probabilidadError($senior, $c, 0))
        ->and($min($junior))->toBe($min($junior)); // misma semilla, misma decisión
});

test('R4: autonomía baja pide intervención; la resuelve un supervisor y, si no hay, la resuelve solo más tarde', function () {
    b2Corrida(['inicio' => '2026-12-07T09:00']);
    b2Activar(['espera_intervencion_min' => 30]);
    $junior = b2Empleado(['nombre' => 'Nico', 'autonomia' => 1]);
    $orden = b2Orden('Reparación de pin de carga'); // dificultad 3: dos niveles sobre su autonomía

    b2Paso(1);
    ModoDemo::usar(function () use ($junior, $orden) {
        $t = SimulacionEmpleadoTarea::query()->where('empleado_id', $junior->id)->firstOrFail();
        expect($t->estado)->toBe('intervencion')->and($t->requiere_intervencion)->toBeTrue()->and($t->fin_previsto)->toBeNull()
            ->and(SimulacionEvento::query()->where('codigo', 'empleado.intervencion')->where('actor', 'Nico Prueba (Técnico)')->exists())->toBeTrue()
            ->and($orden->fresh()->estado)->toBe('en_diagnostico'); // la toma real sí ocurrió
    });

    // Llega una supervisora: toma la intervención y la resuelve; el técnico sigue.
    $jefa = b2Empleado(['nombre' => 'Paula', 'rol' => 'administrador', 'capacidades' => ['supervision']]);
    b2Paso(1);
    b2Paso(30);
    ModoDemo::usar(function () use ($junior, $jefa) {
        $t = SimulacionEmpleadoTarea::query()->where('empleado_id', $junior->id)->firstOrFail();
        expect($t->estado)->toBe('en_curso')->and($t->intervencion_por)->toBe($jefa->id)->and($t->fin_previsto)->not->toBeNull()
            ->and(SimulacionEmpleadoTarea::query()->where('empleado_id', $jefa->id)->where('tipo', 'supervision')->where('estado', 'completada')->exists())->toBeTrue();
    });

    // Sin supervisor disponible: pasado el tiempo de espera, lo resuelve solo (más despacio).
    ModoDemo::usar(fn () => Empleados::cambiarEstado($jefa->fresh(), 'inactivo'));
    $otra = b2Orden('Reparación de pin de carga', '2026-12-07 09:00');
    $solo = b2Empleado(['nombre' => 'Solo', 'autonomia' => 1]);
    b2Paso(1);
    $t = ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->where('empleado_id', $solo->id)->firstOrFail());
    expect($t->estado)->toBe('intervencion');
    b2Paso(31);
    ModoDemo::usar(function () use ($t) {
        $t = $t->fresh();
        expect($t->estado)->toBe('en_curso')->and($t->datos['sin_ayuda'] ?? false)->toBeTrue()
            ->and(SimulacionEvento::query()->where('accion', 'Nadie pudo ayudarlo: siguió solo, más despacio')->exists())->toBeTrue();
    });
});

test('R4: error controlado: el defecto de una reparación lo detecta el control de calidad y la orden vuelve a reparación', function () {
    b2Corrida(['inicio' => '2026-12-07T09:00']);
    b2Activar();
    $tec = b2Empleado(['nombre' => 'Tomás', 'capacidades' => ['diagnostico', 'cotizacion', 'reparacion']]);
    $qc = b2Empleado(['nombre' => 'Clara', 'capacidades' => ['control_calidad'], 'habilidades' => ['calidad' => 5]]);
    $orden = b2Orden('Cambio de batería');
    // Autorizada de antemano: diagnóstico → reparación → control, sin esperar al cliente.
    ModoDemo::usar(fn () => $orden->forceFill(['autorizacion_previa_importe' => 50000])->save());

    $hasta = function (string $estado) use ($orden) {
        foreach (range(1, 60) as $_) {
            if ($orden->fresh()->estado === $estado) {
                return;
            }
            b2Paso(10);
        }
        expect($orden->fresh()->estado)->toBe($estado);
    };
    ModoDemo::usar(fn () => null);
    $hasta('en_control_calidad');
    // El error de la reparación (decidido por su probabilidad) se fija acá para que la prueba sea exacta.
    ModoDemo::usar(function () use ($orden) {
        $rep = SimulacionEmpleadoTarea::query()->where('sujeto_id', $orden->id)->where('tipo', 'reparacion')->where('estado', 'completada')->latest('id')->firstOrFail();
        $rep->forceFill(['con_error' => true, 'datos' => array_merge($rep->datos, ['defecto' => true])])->save();
    });
    $hasta('en_reparacion');
    ModoDemo::usar(function () use ($orden, $qc) {
        $rep = SimulacionEmpleadoTarea::query()->where('sujeto_id', $orden->id)->where('tipo', 'reparacion')->where('estado', 'completada')->latest('id')->first();
        expect($rep->error_detectado)->toBeTrue()
            ->and(OrdenControlCalidad::query()->where('orden_id', $orden->id)->where('resultado', 'rechazado')->exists())->toBeTrue()
            ->and(SimulacionEvento::query()->where('codigo', 'orden.control_rechazado')->where('actor', 'Clara Prueba (Técnico)')->exists())->toBeTrue()
            ->and(SimulacionEmpleadoTarea::query()->where('empleado_id', $qc->id)->where('tipo', 'control_calidad')->where('estado', 'completada')->exists())->toBeTrue();
    });
    // El técnico rehace el trabajo y esta vez el control aprueba.
    $hasta('listo_para_retirar');
    expect(ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->where('sujeto_id', $orden->id)->where('tipo', 'reparacion')->where('estado', 'completada')->count()))->toBe(2);
});

test('R4: flujo completo con los servicios reales: recepción, toma, diagnóstico, cotización, aprobación, reparación, control, entrega y venta', function () {
    $real = b2HuellaReal();
    b2Corrida(['inicio' => '2026-12-07T08:55']);
    b2Activar();
    // S7: en MobilPro el rol Técnico no crea cotizaciones (cotizaciones.crear): la prepara recepción.
    $recep = b2Empleado(['nombre' => 'Camila', 'apellido' => 'Ríos', 'rol' => 'recepcion', 'capacidades' => ['recepcion', 'entrega', 'atencion', 'venta', 'cotizacion'],
        'habilidades' => ['atencion' => 5, 'ventas' => 5], 'comisiones' => ['ventas_pct' => 5]]);
    $tec = b2Empleado(['nombre' => 'Martín', 'apellido' => 'Herrera', 'experiencia_meses' => 90, 'habilidades' => ['tecnica' => 5, 'calidad' => 5],
        'comisiones' => ['reparaciones_pct' => 10, 'por_orden' => 1000]]);
    b2Cliente('recepcion');
    b2Cliente('venta', '2026-12-07 09:05');
    b2Cliente('venta', '2026-12-07 09:10');

    $orden = null;
    foreach (range(1, 600) as $_) {
        b2Paso(15);
        $orden ??= ModoDemo::usar(fn () => OrdenReparacion::query()->where('observaciones_recepcion', 'like', '%empleado virtual%')->first());
        if ($orden !== null && ModoDemo::usar(fn () => $orden->fresh()->estado) === 'entregado') {
            break;
        }
    }

    ModoDemo::usar(function () use ($orden, $recep, $tec) {
        expect($orden)->not->toBeNull()->and($orden->fresh()->estado)->toBe('entregado');
        $codigos = SimulacionEvento::query()->where('sujeto_type', 'orden')->where('sujeto_id', $orden->id)->orderBy('id')->pluck('codigo')->all();
        foreach (['orden.recibida', 'orden.tomada', 'orden.diagnosticada', 'cotizacion.enviada', 'orden.reparada', 'orden.control_calidad', 'orden.entregada'] as $c) {
            expect($codigos)->toContain($c);
        }
        expect($codigos)->toContain(in_array('cotizacion.aprobada', $codigos, true) ? 'cotizacion.aprobada' : 'cotizacion.rechazada')
            ->and(SimulacionEvento::query()->where('codigo', 'orden.recibida')->value('actor'))->toBe('Camila Ríos (Recepción)')
            ->and(SimulacionEvento::query()->where('codigo', 'orden.diagnosticada')->value('actor'))->toBe('Martín Herrera (Técnico)')
            ->and(SimulacionEvento::query()->where('codigo', 'cotizacion.enviada')->value('actor'))->toBe('Camila Ríos (Recepción)')
            ->and(SimulacionAsignacion::query()->where('orden_id', $orden->id)->value('empleado_id'))->toBe($tec->id);
        // Ventas reales y comisión calculada sobre la venta hecha.
        $ventas = SimulacionEmpleadoTarea::query()->where('empleado_id', $recep->id)->where('tipo', 'venta')->where('estado', 'completada')->get();
        expect($ventas)->toHaveCount(2);
        foreach ($ventas->filter(fn ($t) => $t->datos['concretada']) as $t) {
            $venta = Venta::query()->findOrFail($t->datos['venta_id']);
            $com = SimulacionComision::query()->where('sujeto_type', 'venta')->where('sujeto_id', $venta->id)->firstOrFail();
            expect($com->empleado_id)->toBe($recep->id)->and((float) $com->importe)->toBe(round((float) $venta->total * 0.05, 2));
        }
        // Comisión técnica al entregar una reparación (si el cliente la aprobó).
        $aprobada = SimulacionEvento::query()->where('sujeto_id', $orden->id)->where('codigo', 'cotizacion.aprobada')->exists();
        expect(SimulacionComision::query()->where('concepto', 'reparacion')->where('empleado_id', $tec->id)->exists())->toBe($aprobada)
            ->and(SimulacionClienteEspera::query()->where('estado', 'atendido')->count())->toBe(3);
    });
    expect(b2HuellaReal())->toBe($real);
});

test('R4: pausar y reanudar el comportamiento conserva las tareas en curso y su avance', function () {
    b2Corrida(['inicio' => '2026-12-07T09:00']);
    b2Activar();
    $e = b2Empleado();
    b2Orden('Cambio de módulo / pantalla');
    b2Paso(1);
    $t = ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->where('empleado_id', $e->id)->firstOrFail());
    $fin = CarbonImmutable::instance($t->fin_previsto);

    ModoDemo::usar(fn () => Personal::pausar());
    b2Orden('Cambio de batería', '2026-12-07 09:01');
    foreach (range(1, 6) as $_) {
        b2Paso(10); // una hora con los empleados en pausa
    }
    ModoDemo::usar(function () use ($t, $fin) {
        expect($t->fresh()->estado)->toBe('en_curso')->and(SimulacionEmpleadoTarea::query()->count())->toBe(1)
            ->and(fn () => Personal::pausar())->toThrow(ValidationException::class);
        Personal::reanudar();
        expect(CarbonImmutable::instance($t->fresh()->fin_previsto)->getTimestamp())->toBe($fin->addMinutes(60)->getTimestamp());
    });
    foreach (range(1, 20) as $_) {
        b2Paso(10);
    }
    expect(ModoDemo::usar(fn () => $t->fresh()->estado))->toBe('completada');
});

// ================================================================== R5 — nómina

test('R5: salario mensual, jornal y por hora; horas extra; ausencias; llegadas tarde; feriados y cargas', function () {
    b2Corrida(['inicio' => '2026-12-07T08:00'], ['feriados' => [['fecha' => '2026-12-08', 'motivo' => 'Inmaculada Concepción']]]);
    b2Activar(['cargas_sociales_pct' => 10]);
    // Lunes a viernes 09–18 con 1 h de descanso no pago = 8 h/día, 40 h/semana, 173,33 h/mes.
    $mensual = b2Empleado(['nombre' => 'Mensual', 'sueldo' => 1040000, 'permite_extra' => true, 'max_extra_min' => 60]); // valor hora 6.000
    $jornal = b2Empleado(['nombre' => 'Jornal', 'modalidad' => 'jornal', 'sueldo' => 30000]);
    $hora = b2Empleado(['nombre' => 'Hora', 'modalidad' => 'por_hora', 'sueldo' => 5000]);
    $faltador = b2Empleado(['nombre' => 'Faltador', 'asistencia_pct' => 50, 'puntualidad_pct' => 50]);

    ModoDemo::usar(function () use ($mensual, $jornal, $hora) {
        // Horas extra: terminó una tarea a las 18:40 del lunes (40 min después de su salida).
        SimulacionEmpleadoTarea::query()->create(['corrida_id' => SimulacionCorrida::activa()->id, 'empleado_id' => $mensual->id, 'tipo' => 'reparacion', 'clave' => 'orden:999',
            'estado' => 'completada', 'inicio' => CarbonImmutable::parse('2026-12-07 17:30', B2_ZONA)->utc(), 'fin' => CarbonImmutable::parse('2026-12-07 18:40', B2_ZONA)->utc()]);
        RelojVirtual::avanzar('semanas', 4);
        $j = fn ($e, string $f) => SimulacionJornada::query()->where('empleado_id', $e->id)->whereDate('fecha', $f)->firstOrFail();

        expect(Nomina::valorHora($mensual, 480))->toBe('6000.0000');
        $lunes = $j($mensual, '2026-12-07');
        expect($lunes->minutos_extra)->toBe(40)->and((string) $lunes->costo_base)->toBe('48000.00')->and((string) $lunes->costo_extra)->toBe('6000.00') // 40/60 × 6.000 × 1,5
            ->and((string) $lunes->cargas)->toBe('5400.00')->and((string) $lunes->total)->toBe('59400.00')
            ->and($lunes->minutos_trabajados)->toBe(480 + 40);
        $mie = $j($mensual, '2026-12-09');
        expect((string) $mie->total)->toBe('52800.00')->and($mie->minutos_extra)->toBe(0);
        // Feriado pago (mensual): se paga la jornada programada sin trabajar.
        $feriado = $j($mensual, '2026-12-08');
        expect($feriado->asistencia)->toBe('feriado')->and($feriado->minutos_trabajados)->toBe(0)->and((string) $feriado->costo_base)->toBe('48000.00');
        // Jornal y por hora.
        expect((string) $j($jornal, '2026-12-09')->costo_base)->toBe('30000.00')
            ->and((string) $j($hora, '2026-12-09')->costo_base)->toBe('40000.00');

        // Ausencias (regla «descontar») y llegadas tarde (se descuentan los minutos).
        $f = SimulacionJornada::query()->where('empleado_id', SimulacionEmpleado::query()->where('nombre', 'Faltador')->value('id'))->get();
        $ausente = $f->firstWhere('asistencia', 'ausente');
        $tarde = $f->firstWhere('asistencia', 'tarde');
        expect($ausente)->not->toBeNull()->and($tarde)->not->toBeNull()
            ->and((string) $ausente->descuento)->toBe((string) $ausente->costo_base)->and((string) $ausente->total)->toBe('0.00')
            ->and((float) $tarde->descuento)->toBe(round($tarde->minutos_tarde / 60 * 6000, 2))
            ->and($tarde->minutos_tarde)->toBeGreaterThan(10);

        // Con la regla «pagar», la ausencia se paga.
        Personal::configurar(['config' => ['regla_ausencia' => 'pagar']]);
        $copia = $ausente->replicate()->fill(['estado' => 'abierta', 'fecha' => '2027-02-01']);
        $copia->save();
        Nomina::cerrar($copia, SimulacionEmpleado::query()->findOrFail($copia->empleado_id), 0, SimulacionPersonal::actual());
        expect((string) $copia->fresh()->descuento)->toBe('0.00')->and((float) $copia->fresh()->total)->toBe(round(48000 * 1.1, 2));
    });
});

test('R5: comisiones y bonificaciones por operaciones realizadas; la liquidación del mes se cierra con el reloj virtual', function () {
    b2Corrida(['inicio' => '2026-12-28T08:55']);
    b2Activar();
    $v = b2Empleado(['nombre' => 'Julián', 'rol' => 'vendedor', 'capacidades' => ['venta'], 'habilidades' => ['ventas' => 5], 'modalidad' => 'jornal', 'sueldo' => 35000,
        'comisiones' => ['ventas_pct' => 3], 'objetivos' => [['tipo' => 'ventas_cantidad', 'meta' => 1, 'bono' => 30000], ['tipo' => 'ventas_importe', 'meta' => 99999999, 'bono' => 1]],
        'bono_presentismo' => 20000]);
    foreach (['09:00', '09:01', '09:02'] as $h) {
        b2Cliente('venta', '2026-12-28 '.$h);
    }
    foreach (range(1, 8) as $_) {
        b2Paso(15);
    }
    ModoDemo::usar(function () use ($v) {
        $ventas = SimulacionEmpleadoTarea::query()->where('empleado_id', $v->id)->where('tipo', 'venta')->where('estado', 'completada')->get()->filter(fn ($t) => $t->datos['concretada']);
        expect($ventas->count())->toBeGreaterThanOrEqual(1);
        $comisiones = SimulacionComision::query()->where('empleado_id', $v->id)->get();
        expect($comisiones)->toHaveCount($ventas->count())
            ->and($comisiones->sum(fn ($c) => (float) $c->importe))->toBe(round($ventas->sum(fn ($t) => round((float) $t->importe * 0.03, 2)), 2));

        // Pasa fin de mes: se cierra la liquidación de diciembre con su bono por objetivo y presentismo.
        RelojVirtual::avanzar('dias', 5);
        $l = SimulacionLiquidacion::query()->where('empleado_id', $v->id)->where('periodo', '2026-12')->firstOrFail();
        $jornadas = SimulacionJornada::query()->where('empleado_id', $v->id)->whereBetween('fecha', ['2026-12-01', '2026-12-31'])->get();
        expect($jornadas)->toHaveCount(4) // 28, 29, 30 y 31 de diciembre
            ->and((string) $l->bonificaciones)->toBe('50000.00') // objetivo cumplido (30.000) + presentismo (20.000); el otro objetivo no
            ->and((float) $l->comisiones)->toBe(round($comisiones->sum(fn ($c) => (float) $c->importe), 2))
            ->and((float) $l->base)->toBe(4 * 35000.0)
            ->and((float) $l->total)->toBe(round(4 * 35000 + (float) $l->comisiones + 50000, 2))
            ->and(collect($l->detalle['objetivos'])->where('cumplido', true)->count())->toBe(1)
            ->and(SimulacionEvento::query()->where('codigo', 'nomina.liquidacion')->count())->toBe(1);
        // Repetir el procesamiento no duplica nada.
        Nomina::procesarHasta(RelojVirtual::instante(), SimulacionCorrida::activa());
        expect(SimulacionLiquidacion::query()->count())->toBe(1);
    });
});

test('R5: avanzar varias semanas genera la nómina del período sin operaciones; costo por empleado, total, hora y jornada; nunca usa la hora real', function () {
    b2Corrida(['inicio' => '2026-12-07T08:00']);
    b2Activar();
    $a = b2Empleado(['nombre' => 'A', 'sueldo' => 1040000]);
    $b = b2Empleado(['nombre' => 'B', 'modalidad' => 'jornal', 'sueldo' => 30000]);
    b2Orden('Cambio de batería');

    $this->travelTo(now()->addYears(3)); // «cambia la hora de Windows»: la nómina no se entera
    ModoDemo::usar(function () use ($a, $b) {
        RelojVirtual::avanzar('semanas', 2);
        expect(SimulacionEmpleadoTarea::query()->count())->toBe(0) // el avance manual no inventa operaciones
            ->and(SimulacionJornada::query()->where('empleado_id', $a->id)->where('estado', 'cerrada')->count())->toBe(10)
            ->and(SimulacionJornada::query()->min('fecha'))->toStartWith('2026-12-07')
            ->and(SimulacionJornada::query()->where('estado', 'cerrada')->max('fecha'))->toStartWith('2026-12-18')
            // El lunes siguiente (el reloj quedó a las 08:00) está abierto: todavía no se paga.
            ->and(SimulacionJornada::query()->where('estado', 'abierta')->count())->toBe(2);
        $c = Nomina::costos(SimulacionCorrida::activa()->id);
        $fa = collect($c['empleados'])->firstWhere('empleado_id', $a->id);
        $fb = collect($c['empleados'])->firstWhere('empleado_id', $b->id);
        expect($fa['total'])->toBe('480000.00')->and($fb['total'])->toBe('300000.00')
            ->and($c['total'])->toBe('780000.00')->and($c['horas'])->toBe(160.0)->and($c['jornadas'])->toBe(20)
            ->and($c['costo_hora'])->toBe('4875.00')->and($c['costo_jornada'])->toBe('39000.00')
            ->and($fa['costo_hora'])->toBe('6000.00')->and($fb['costo_jornada'])->toBe('30000.00');
        // Por período: solo la primera semana.
        expect(Nomina::costos(SimulacionCorrida::activa()->id, '2026-12-07', '2026-12-11')['total'])->toBe('390000.00');
    });
    $this->travelBack();
});

test('R5: el panel consulta la nómina por período y por empleado, el detalle de un empleado y guarda las reglas', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    b2Corrida(['inicio' => '2026-12-07T08:00']);
    b2Activar();
    $a = b2Empleado(['nombre' => 'A', 'sueldo' => 1040000]);
    $b = b2Empleado(['nombre' => 'B', 'modalidad' => 'jornal', 'sueldo' => 30000]);
    ModoDemo::usar(fn () => RelojVirtual::avanzar('semanas', 2));
    $this->actingAs($admin);

    $r = $this->getJson('/panel/simulacion/nomina?periodo=2026-12')->assertOk();
    expect($r->json('periodos'))->toBe(['2026-12'])->and($r->json('costos.total'))->toBe('780000.00')
        ->and($r->json('liquidaciones'))->toHaveCount(2)->and($r->json('liquidaciones.0.cerrada'))->toBeFalse();
    $this->getJson("/panel/simulacion/nomina?periodo=2026-12&empleado={$b->id}")->assertOk()
        ->assertJsonPath('costos.total', '300000.00')->assertJsonCount(1, 'costos.empleados');
    $this->getJson('/panel/simulacion/nomina?desde=2026-12-07&hasta=2026-12-11')->assertOk()->assertJsonPath('costos.total', '390000.00');
    $this->getJson('/panel/simulacion/nomina?periodo=diciembre')->assertStatus(422);

    $d = $this->getJson("/panel/simulacion/empleados/{$a->id}")->assertOk();
    expect($d->json('jornadas'))->toHaveCount(11)->and($d->json('liquidacion.base'))->toBe('480000.00')
        ->and($d->json('empleado.nombre_completo'))->toBe($a->nombreCompleto());

    $this->putJson('/panel/simulacion/personal', ['config' => ['cargas_sociales_pct' => 20, 'clave_inventada' => 1]])->assertOk()
        ->assertJsonPath('personal.config.cargas_sociales_pct', 20)->assertJsonMissingPath('personal.config.clave_inventada');
    $this->putJson('/panel/simulacion/personal', ['config' => ['regla_ausencia' => 'regalar']])->assertStatus(422);
    $this->postJson('/panel/simulacion/personal/accion', ['accion' => 'pausar'])->assertOk()->assertJsonPath('personal.pausado', true);
    $this->postJson('/panel/simulacion/personal/accion', ['accion' => 'reanudar'])->assertOk()->assertJsonPath('personal.pausado', false);
    $this->postJson('/panel/simulacion/personal/accion', ['accion' => 'borrar_todo'])->assertStatus(422);
});

test('R5: el costo laboral entra en los resultados y la comparación de corridas, no en la contabilidad', function () {
    $c = b2Corrida(['inicio' => '2026-12-07T08:00']);
    b2Activar();
    b2Empleado(['nombre' => 'A', 'sueldo' => 1040000]);
    $asientosDemo = ModoDemo::usar(fn () => DB::table('asientos')->count());
    $cajaDemo = ModoDemo::usar(fn () => DB::table('caja_movimientos')->count());
    ModoDemo::usar(function () use ($c, $asientosDemo, $cajaDemo) {
        RelojVirtual::avanzar('semanas', 1);
        $r = ResultadosCorrida::calcular($c->fresh());
        expect($r['grupos']['economia']['costo_laboral']['valor'])->toBe('240000.00')
            ->and($r['grupos']['economia']['resultado']['valor'])->toBe('-240000.00')
            ->and($r['grupos']['personal']['horas']['valor'])->toBe(40.0)
            ->and(collect($r['pendientes'])->pluck('clave')->all())->not->toContain('productividad')
            ->and(DB::table('asientos')->count())->toBe($asientosDemo)->and(DB::table('caja_movimientos')->count())->toBe($cajaDemo);
        Corridas::cerrar($c->fresh(), 'finalizada');
        $otra = Corridas::crear(['nombre' => 'Sin personal', 'inicio' => '2026-12-21T08:00', 'escenario' => 'jornada', 'velocidad' => 1, 'operaciones_por_hora' => 1, 'ritmo' => 'tiempo']);
        $cmp = ResultadosCorrida::comparar([$c->fresh(), $otra]);
        $fila = collect($cmp['filas'])->firstWhere('texto', 'Costo laboral');
        expect($fila['grupo'])->toBe('Economía de la simulación')->and($fila['valores'])->toBe(['240000.00', null]);
    });
});

// ================================================================== Integración y seguridad

test('integración: el motor como proceso de servidor (sin navegador) hace trabajar a los empleados', function () {
    b2Corrida(['inicio' => '2026-12-07T10:00', 'ritmo' => 'ciclo', 'escenario' => 'taller']);
    b2Activar();
    b2Empleado(['nombre' => 'Rocío', 'rol' => 'recepcion', 'capacidades' => ['recepcion']]);
    b2Cliente('recepcion', '2026-12-07 10:00');
    ModoDemo::usar(fn () => Nomina::procesarHasta(CarbonImmutable::parse('2026-12-07 10:00', B2_ZONA), SimulacionCorrida::activa()));

    $this->artisan('simulacion:motor', ['--ciclos' => 1, '--intervalo' => 200])->expectsOutputToContain('Completó los 1 ciclos pedidos')->assertExitCode(0);
    ModoDemo::usar(function () {
        $t = SimulacionEmpleadoTarea::query()->firstOrFail();
        expect($t->tipo)->toBe('recepcion')->and($t->estado)->toBe('en_curso')
            ->and(DB::table('simulacion_ciclos')->where('operacion', 'empleado.recepcion.inicio')->exists())->toBeTrue()
            ->and(SimulacionClienteEspera::query()->value('estado'))->toBe('atendiendo');
    });
});

test('integración R2: el punto de control guarda y recupera el estado de los empleados; la corrida recuperada sigue la nómina desde el punto', function () {
    $a = b2Corrida(['inicio' => '2026-12-07T09:00']);
    b2Activar();
    $e = b2Empleado();
    b2Orden('Cambio de módulo / pantalla');
    b2Paso(1);
    ModoDemo::usar(function () use ($a) {
        $p = PuntosControl::crear($a->fresh(), 'Con tarea en curso');
        $tareas = SimulacionEmpleadoTarea::query()->count();
        $jornadas = SimulacionJornada::query()->count();
        expect($p->resumen['tablas']['simulacion_empleado_tareas'])->toBe($tareas)->and($p->resumen['tablas']['simulacion_empleados'])->toBe(1);

        RelojVirtual::avanzar('dias', 3);
        expect(SimulacionJornada::query()->count())->toBeGreaterThan($jornadas);

        $r = PuntosControl::recuperar($p, $a->id, PuntosControl::CONFIRMACION);
        $nueva = $r['corrida'];
        expect(SimulacionEmpleadoTarea::query()->count())->toBe($tareas)->and(SimulacionJornada::query()->count())->toBe($jornadas)
            ->and(SimulacionEmpleadoTarea::query()->first()->estado)->toBe('en_curso')->and(SimulacionEmpleado::query()->count())->toBe(1);

        // Se continúa: la nómina de la corrida nueva empieza en el instante del punto (sin duplicar días).
        Corridas::reanudar($nueva);
        RelojVirtual::avanzar('dias', 1);
        $nuevas = SimulacionJornada::query()->where('corrida_id', $nueva->id)->get();
        expect($nuevas)->toHaveCount(2) // resto del lunes (desde el punto) y el martes
            ->and(CarbonImmutable::instance($nuevas->firstWhere(fn ($j) => $j->fecha->format('Y-m-d') === '2026-12-07')->entrada_prevista)->setTimezone(B2_ZONA)->format('H:i'))->toBe('09:01')
            ->and(SimulacionPersonal::actual()->corrida_id)->toBe($nueva->id);
    });
});

test('reinicio de la demo: conserva el plantel y la configuración; vacía tareas, jornadas y nómina', function () {
    b2Corrida(['inicio' => '2026-12-07T08:00']);
    b2Activar(['recargo_extra_pct' => 75]);
    $e = b2Empleado(['nombre' => 'Persistente']);
    ModoDemo::usar(fn () => RelojVirtual::avanzar('dias', 2));
    expect(ModoDemo::usar(fn () => SimulacionJornada::query()->count()))->toBeGreaterThan(0);

    ReinicioDemo::restaurar();
    Personal::olvidar();
    ModoDemo::usar(function () use ($e) {
        $p = SimulacionPersonal::actual();
        expect(SimulacionEmpleado::query()->pluck('nombre', 'id')->all())->toBe([$e->id => 'Persistente'])
            ->and($p->activo)->toBeTrue()->and($p->parametro('recargo_extra_pct'))->toBe(75)->and($p->procesado_hasta)->toBeNull()
            ->and(SimulacionJornada::query()->count())->toBe(0)->and(SimulacionEmpleadoTarea::query()->count())->toBe(0);
        // Se puede seguir creando empleados (la secuencia de ids quedó bien).
        expect(Empleados::crear(b2Datos(['nombre' => 'Nuevo']))->id)->toBeGreaterThan($e->id);
    });
});

test('seguridad: empleados, tareas y nómina viven solo en la demo; el catálogo no expone permisos reales', function () {
    $real = b2HuellaReal();
    b2Corrida(['inicio' => '2026-12-07T08:55']);
    b2Activar();
    b2Empleado(['nombre' => 'Rec', 'rol' => 'recepcion', 'capacidades' => ['recepcion', 'venta']]);
    b2Empleado();
    b2Cliente('recepcion');
    b2Cliente('venta');
    foreach (range(1, 12) as $_) {
        b2Paso(10);
    }
    ModoDemo::usar(fn () => RelojVirtual::avanzar('dias', 2));
    expect(ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->count()))->toBeGreaterThan(0)
        ->and(b2HuellaReal())->toBe($real)
        ->and(array_keys(CatalogoPersonal::CAPACIDADES))->not->toContain('simulacion.usar')
        ->and((new SimulacionEmpleado)->getConnectionName())->toBe('demo')
        ->and((new SimulacionJornada)->getConnectionName())->toBe('demo');
});
