<?php

/**
 * Fase 2 (S6–S7) del simulador: cada empleado virtual opera con su propio usuario de la demo y
 * con su rol de MobilPro; las tareas exigen las mismas capacidades que las rutas del sistema.
 *
 * SQLite en memoria (real y demo). La base real no cambia en ningún caso.
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\OrdenAsignacion;
use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\SimulacionClienteEspera;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEmpleadoTarea;
use App\Models\SimulacionEvento;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Models\Venta;
use App\Support\Actividad\RegistroActividad;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Demo\ReinicioDemo;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Ordenes\Tecnicos;
use App\Support\Permisos\Jerarquia;
use App\Support\Permisos\Permisos;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Motor\PasoSimulacion;
use App\Support\Simulacion\Personal\Empleados;
use App\Support\Simulacion\Personal\Personal;
use App\Support\Simulacion\Personal\UsuariosVirtuales;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

const S67_ZONA = 'America/Argentina/Buenos_Aires';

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
    config(['simulacion.fallo_prueba' => null, 'simulacion.puntos_automaticos' => false, 'simulacion.confirmacion_ms' => 0]);
});

function s67Datos(array $cambios = []): array
{
    $h = [];
    foreach (range(1, 7) as $d) {
        $h[(string) $d] = $d <= 5 ? ['entrada' => '09:00', 'salida' => '18:00'] : null;
    }

    return array_merge([
        'nombre' => 'Ana', 'apellido' => 'Prueba', 'rol' => 'tecnico', 'capacidades' => ['diagnostico', 'reparacion', 'control_calidad'],
        'especialidades' => [], 'habilidades' => ['tecnica' => 5, 'atencion' => 4, 'ventas' => 4, 'administracion' => 4, 'calidad' => 5],
        'experiencia_meses' => 60, 'autonomia' => 5, 'productividad' => 120, 'dificultad_maxima' => 5, 'max_ordenes' => 6,
        'horario' => ['dias' => $h, 'descanso' => ['inicio' => null, 'minutos' => 0, 'pago' => false]],
        'asistencia_pct' => 100, 'puntualidad_pct' => 100, 'permite_extra' => false, 'max_extra_min' => 0, 'objetivos' => [], 'modalidad' => 'mensual',
        'sueldo' => 1040000, 'comisiones' => [], 'bono_presentismo' => 0,
    ], $cambios);
}

function s67Empleado(array $cambios = []): SimulacionEmpleado
{
    return ModoDemo::usar(fn () => Empleados::crear(s67Datos($cambios)));
}

function s67Corrida(): SimulacionCorrida
{
    $semana = [];
    foreach (range(1, 5) as $d) {
        $semana[$d] = ['apertura' => '09:00', 'cierre' => '18:00'];
    }

    return ModoDemo::usar(fn () => Corridas::iniciar(Corridas::crear([
        'nombre' => 'Fase 2', 'inicio' => '2026-12-07T09:00', 'escenario' => 'jornada', 'velocidad' => 1, 'operaciones_por_hora' => 1, 'ritmo' => 'tiempo',
        'fuera_de_horario' => false, 'calendario' => ['semana' => $semana + [6 => null, 7 => null], 'feriados' => [], 'especiales' => []],
    ])));
}

function s67Paso(int $minutos): array
{
    return ModoDemo::usar(function () use ($minutos) {
        RelojVirtual::tick($minutos * 60_000);
        SimulacionReloj::query()->update(['credito' => 0]);

        return PasoSimulacion::ejecutar(null);
    });
}

function s67Orden(string $plantilla = 'Cambio de batería', ?int $autorizado = null): OrdenReparacion
{
    $o = ModoDemo::usar(fn () => RelojNegocio::congelar(CarbonImmutable::parse('2026-12-07 08:00', S67_ZONA), fn () => RegistroActividad::comoSimulacion(fn () => RegistroOrden::crear([
        'cliente_id' => GeneradorDemo::crearCliente(Cliente::withTrashed()->count() + 1)->id, 'dispositivo_id' => Dispositivo::query()->orderBy('id')->first()->id,
        'tipo_dispositivo' => 'celular', 'color' => 'Negro', 'como_se_dano' => 'Caída', 'estado_encendido' => 'enciende', 'desbloqueo' => 'no_informado',
        'fecha_ingreso' => '2026-12-07 08:00:00', 'falla_declarada' => 'Falla de prueba', 'fecha_estimada' => '2026-12-11', 'medio_comunicacion' => 'whatsapp',
        'checklist' => [['item' => 'enciende', 'resultado' => 'funciona']], 'accesorios' => [], 'observaciones_recepcion' => 'Prueba',
        'tipos_trabajo' => [GeneradorDemo::tipoTrabajo($plantilla)->id],
    ], User::query()->findOrFail(1_000_005)))));
    if ($autorizado !== null) {
        ModoDemo::usar(fn () => $o->forceFill(['autorizacion_previa_importe' => $autorizado])->save());
    }

    return $o;
}

function s67Cliente(string $tipo, string $hora = '2026-12-07 09:00'): SimulacionClienteEspera
{
    return ModoDemo::usar(fn () => SimulacionClienteEspera::query()->create(['corrida_id' => SimulacionCorrida::activa()->id, 'tipo' => $tipo,
        'llegada' => CarbonImmutable::parse($hora, S67_ZONA)->utc(), 'estado' => 'esperando']));
}

function s67HuellaReal(): array
{
    $real = DB::connection(ModoDemo::conexionReal());
    $h = [];
    foreach (['users', 'usuario_roles', 'usuario_permisos', 'ordenes_reparacion', 'orden_cotizaciones', 'ventas', 'caja_movimientos', 'proveedor_movimientos', 'simulacion_empleados'] as $t) {
        $h[$t] = $real->table($t)->count();
    }

    return $h;
}

// ================================================================== 1–2. Usuario, asociación, rol y permisos

test('S6: cada empleado tiene su usuario en la demo (no en la real) con el rol de MobilPro elegido o el de su rol; idempotente', function () {
    $real = s67HuellaReal();
    $tec = s67Empleado(['nombre' => 'Martín', 'apellido' => 'Herrera']);
    $ven = s67Empleado(['nombre' => 'Vera', 'apellido' => 'Sosa', 'rol' => 'vendedor', 'capacidades' => ['venta', 'cotizacion']]);
    $rec = s67Empleado(['nombre' => 'Rocío', 'rol' => 'recepcion', 'capacidades' => ['recepcion', 'entrega'], 'rol_sistema' => 'asistente']);
    $adm = s67Empleado(['nombre' => 'Paula', 'rol' => 'administrador', 'capacidades' => ['mercaderia', 'ajuste_stock']]);

    ModoDemo::usar(function () use ($tec, $ven, $rec, $adm) {
        foreach ([[$tec, 'tecnico'], [$ven, 'vendedor'], [$rec, 'asistente'], [$adm, 'admin_programador']] as [$e, $rol]) {
            $u = User::query()->findOrFail($e->actor_id);
            expect($e->actor_id)->toBe(UsuariosVirtuales::ID_BASE + $e->id)->and($u->name)->toBe($e->nombreCompleto())
                ->and($u->email)->toBe("empleado{$e->id}@simulacion.invalid")->and(Permisos::rol($u))->toBe($rol)
                ->and(DB::connection(ModoDemo::conexionReal())->table('users')->where('id', $e->actor_id)->exists())->toBeFalse();
        }
        // Idempotente: asegurar otra vez no duplica usuario ni rol.
        $n = [User::query()->count(), DB::table('usuario_roles')->count()];
        UsuariosVirtuales::asegurarTodos();
        expect([User::query()->count(), DB::table('usuario_roles')->count()])->toBe($n);

        // Elegir otro rol de MobilPro y validación.
        Empleados::actualizar($ven->fresh(), s67Datos(['nombre' => 'Vera', 'apellido' => 'Sosa', 'rol' => 'vendedor', 'capacidades' => ['venta'], 'rol_sistema' => 'socio']));
        expect(UsuariosVirtuales::rolDe($ven))->toBe('socio')
            ->and(fn () => Empleados::crear(s67Datos(['rol_sistema' => 'dueño'])))->toThrow(ValidationException::class);
        // Los actores compartidos también tienen su rol en la demo.
        expect(Permisos::rol(User::query()->findOrFail(1_000_002)))->toBe('tecnico')->and(Permisos::rol(User::query()->findOrFail(1_000_001)))->toBe('admin_programador');
    });
    expect(s67HuellaReal())->toBe($real);
});

test('S6/S7: permisos efectivos según el rol; fuera de la demo el usuario virtual no tiene ninguno; desactivado tampoco; jerarquía y técnicos', function () {
    $tec = s67Empleado(['nombre' => 'Martín']);
    $ven = s67Empleado(['nombre' => 'Vera', 'rol' => 'vendedor', 'capacidades' => ['venta']]);
    [$uTec, $uVen] = ModoDemo::usar(fn () => [User::query()->findOrFail($tec->actor_id), User::query()->findOrFail($ven->actor_id)]);

    ModoDemo::usar(function () use ($uTec, $uVen, $tec) {
        expect(Gate::forUser($uTec)->allows('ordenes.trabajar'))->toBeTrue()->and(Gate::forUser($uTec)->allows('cotizaciones.crear'))->toBeFalse()
            ->and(Gate::forUser($uTec)->allows('ventas.crear'))->toBeFalse()
            ->and(Gate::forUser($uVen)->allows('ventas.crear'))->toBeTrue()->and(Gate::forUser($uVen)->allows('ordenes.trabajar'))->toBeFalse()
            ->and(UsuariosVirtuales::faltantes($uTec, 'cotizacion'))->toBe(['cotizaciones.crear'])
            ->and(fn () => UsuariosVirtuales::exigir($uTec, 'venta'))->toThrow(ValidationException::class)
            ->and(Tecnicos::esTecnico($uTec))->toBeTrue()->and(Tecnicos::esTecnico($uVen))->toBeFalse()
            ->and(Tecnicos::asignables()->pluck('id')->all())->toContain($uTec->id)
            ->and(Jerarquia::nivel($uTec))->toBe(30)->and(Jerarquia::nivel($uVen))->toBe(50);
        // Empleado desactivado: su usuario queda inactivo y sin permisos.
        Empleados::cambiarEstado($tec->fresh(), 'inactivo');
        $u = User::query()->findOrFail($tec->actor_id);
        expect($u->activo)->toBeFalse()->and(Permisos::capacidades($u))->toBe([])->and(Tecnicos::esTecnico($u))->toBeFalse();
        Empleados::cambiarEstado($tec->fresh(), 'activo');
    });
    // Fuera de la demo (conexión real) el usuario virtual no tiene rol ni permisos.
    $fuera = new User(['name' => 'x']);
    $fuera->forceFill(['id' => $uVen->id, 'activo' => true])->exists = true;
    expect(Permisos::rol($fuera))->toBeNull()->and(Permisos::capacidades($fuera))->toBe([])->and(Gate::forUser($fuera)->allows('ventas.crear'))->toBeFalse();
});

// ================================================================== 3–6. Restricciones, acciones por empleado, autoría

test('S7: el técnico no cotiza aunque tenga la capacidad: el sistema no lo autoriza; la cotización la hace recepción con su usuario', function () {
    s67Corrida();
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true]));
    $tec = s67Empleado(['nombre' => 'Martín', 'capacidades' => ['diagnostico', 'cotizacion', 'reparacion']]);
    $orden = s67Orden();
    foreach (range(1, 12) as $_) {
        s67Paso(15);
    }
    ModoDemo::usar(function () use ($orden, $tec) {
        // Sin nadie con permiso para cotizar, la orden queda diagnosticada esperando la cotización.
        expect($orden->fresh()->tecnico_id)->toBe($tec->actor_id)->and(OrdenCotizacion::query()->where('orden_id', $orden->id)->count())->toBe(0)
            ->and(SimulacionEmpleadoTarea::query()->where('empleado_id', $tec->id)->where('tipo', 'cotizacion')->count())->toBe(0)
            ->and(Empleados::usuario($tec->fresh())['sin_permiso'])->toBe(['Cotización']);
    });
    $rec = s67Empleado(['nombre' => 'Camila', 'apellido' => 'Ríos', 'rol' => 'recepcion', 'capacidades' => ['atencion', 'cotizacion']]);
    foreach (range(1, 6) as $_) {
        s67Paso(15);
    }
    ModoDemo::usar(function () use ($orden, $rec, $tec) {
        $c = OrdenCotizacion::query()->where('orden_id', $orden->id)->firstOrFail();
        expect($c->user_id)->toBe($rec->actor_id)
            ->and(SimulacionEvento::query()->where('codigo', 'cotizacion.enviada')->value('actor'))->toBe('Camila Ríos (Recepción)')
            // Quien cotiza no se queda con la orden: sigue a cargo del técnico.
            ->and($orden->fresh()->tecnico_id)->toBe($tec->actor_id);
    });
});

test('S7: si el rol cambia entre que elige la tarea y la registra, el sistema la rechaza («sin permiso») y no la vuelve a intentar', function () {
    s67Corrida();
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true]));
    $tec = s67Empleado(['nombre' => 'Martín']);
    s67Orden('Cambio de batería', 50000);
    s67Paso(1);
    $t = ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->where('empleado_id', $tec->id)->where('estado', 'en_curso')->firstOrFail());
    // Le cambian el rol de MobilPro a vendedor con la tarea en curso (por ejemplo, desde Usuarios).
    ModoDemo::usar(fn () => DB::table('usuario_roles')->where('user_id', $tec->actor_id)->update(['rol' => 'vendedor']));
    foreach (range(1, 4) as $_) {
        s67Paso(30);
    }
    ModoDemo::usar(function () use ($t, $tec) {
        expect($t->fresh()->estado)->toBe('fallida')->and($t->fresh()->resultado)->toContain('Sin permiso')
            ->and(SimulacionEvento::query()->where('codigo', 'operacion.sin_permiso')->exists())->toBeTrue()
            // Con el rol de vendedor ya no elige tareas del taller.
            ->and(SimulacionEmpleadoTarea::query()->where('empleado_id', $tec->id)->where('estado', 'en_curso')->count())->toBe(0);
    });
});

test('S6/S7: cada empleado opera con su usuario: autoría de órdenes, ventas, cobros y compras; capacidades distintas', function () {
    s67Corrida();
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true]));
    $a = s67Empleado(['nombre' => 'Martín', 'apellido' => 'Uno']);
    $b = s67Empleado(['nombre' => 'Sofía', 'apellido' => 'Dos']);
    $ven = s67Empleado(['nombre' => 'Vera', 'rol' => 'vendedor', 'capacidades' => ['venta']]);
    $adm = s67Empleado(['nombre' => 'Paula', 'rol' => 'administrador', 'capacidades' => ['mercaderia']]);
    $o1 = s67Orden('Cambio de batería', 50000);
    $o2 = s67Orden('Cambio de batería', 50000);
    s67Cliente('venta');
    ModoDemo::usar(fn () => ArticuloInventario::query()->orderBy('id')->first()->forceFill(['stock' => 0])->save());
    foreach (range(1, 8) as $_) {
        s67Paso(15);
    }
    ModoDemo::usar(function () use ($a, $b, $ven, $adm, $o1, $o2) {
        // Dos técnicos, cada uno con su orden y su usuario (no el actor compartido).
        expect(collect([$o1->fresh()->tecnico_id, $o2->fresh()->tecnico_id])->sort()->values()->all())->toBe(collect([$a->actor_id, $b->actor_id])->sort()->values()->all())
            ->and(DB::table('orden_estados_historial')->where('orden_id', $o1->id)->pluck('user_id')->unique()->all())->toContain($o1->fresh()->tecnico_id);
        $venta = Venta::query()->latest('id')->firstOrFail();
        expect($venta->user_id)->toBe($ven->actor_id)->and(DB::table('caja_movimientos')->where('tipo', 'cobro_venta')->value('user_id'))->toBe($ven->actor_id);
        // La reposición la registra la administración con su usuario (compra al proveedor).
        $compra = ProveedorMovimiento::query()->where('tipo', 'compra')->first();
        expect($compra)->not->toBeNull()->and($compra->user_id)->toBe($adm->actor_id);
        // Ninguna operación quedó a nombre de un actor compartido.
        expect(Venta::query()->where('user_id', '<', UsuariosVirtuales::ID_BASE)->where('user_id', '>', PreparadorDemo::ID_ACTORES)->count())->toBe(0);
    });
});

// ================================================================== 7. Ausencias y disponibilidad

test('S6/S7: si el técnico a cargo deja de estar disponible, otro continúa la orden y queda reasignada con el servicio real', function () {
    s67Corrida();
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true]));
    $a = s67Empleado(['nombre' => 'Martín']);
    $orden = s67Orden('Cambio de batería', 50000);
    s67Paso(1);
    expect(ModoDemo::usar(fn () => $orden->fresh()->tecnico_id))->toBe($a->actor_id);
    ModoDemo::usar(fn () => Empleados::cambiarEstado($a->fresh(), 'licencia'));
    $b = s67Empleado(['nombre' => 'Sofía']);
    foreach (range(1, 8) as $_) {
        s67Paso(15);
    }
    ModoDemo::usar(function () use ($orden, $b, $a) {
        expect($orden->fresh()->tecnico_id)->toBe($b->actor_id)
            ->and(OrdenAsignacion::query()->where('orden_id', $orden->id)->where('tecnico_id', $b->actor_id)->exists())->toBeTrue()
            ->and(User::query()->find($a->actor_id)->activo)->toBeFalse();
    });
});

// ================================================================== 9. Sin duplicados; reinicio; compatibilidad

test('S6: empleados de antes de S6 pasan a su usuario al primer paso; el reinicio de la demo rehace usuarios y roles sin duplicar', function () {
    s67Corrida();
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true]));
    $e = s67Empleado(['nombre' => 'Ana', 'rol' => 'vendedor', 'capacidades' => ['venta'], 'rol_sistema' => 'socio']);
    // Como estaba antes de S6: operaba con el actor compartido.
    ModoDemo::usar(fn () => SimulacionEmpleado::query()->whereKey($e->id)->update(['actor_id' => 1_000_004]));
    s67Paso(1);
    expect(ModoDemo::usar(fn () => $e->fresh()->actor_id))->toBe(UsuariosVirtuales::idPara($e))
        ->and(ModoDemo::usar(fn () => UsuariosVirtuales::rolDe($e)))->toBe('socio');

    ReinicioDemo::restaurar();
    ModoDemo::usar(function () use ($e) {
        $u = User::query()->find(UsuariosVirtuales::idPara($e));
        expect($u)->not->toBeNull()->and($u->name)->toBe('Ana Prueba')->and(UsuariosVirtuales::rolDe($e))->toBe('socio')
            ->and(User::query()->where('id', '>=', UsuariosVirtuales::ID_BASE)->count())->toBe(SimulacionEmpleado::query()->count())
            ->and(DB::table('usuario_roles')->where('user_id', $u->id)->count())->toBe(1);
    });
});

test('S6 HTTP: el panel crea el empleado con su rol de MobilPro, lo muestra con su usuario y avisa lo que su rol no permite', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($admin);
    $r = $this->postJson('/panel/simulacion/empleados', s67Datos(['nombre' => 'Diego', 'capacidades' => ['diagnostico', 'reparacion'], 'rol_sistema' => 'tecnico']))->assertOk();
    $d = collect($r->json('empleados'))->firstWhere('nombre', 'Diego');
    expect($d['usuario']['rol'])->toBe('tecnico')->and($d['usuario']['email'])->toEndWith('@simulacion.invalid')->and($d['usuario']['sin_permiso'])->toBe([])
        ->and(collect($r->json('catalogo.roles_sistema.roles'))->pluck('valor')->all())->toContain('tecnico', 'vendedor', 'admin_programador');
    $r = $this->putJson("/panel/simulacion/empleados/{$d['id']}", s67Datos(['nombre' => 'Diego', 'capacidades' => ['diagnostico', 'reparacion'], 'rol_sistema' => 'vendedor']))->assertOk();
    $d = collect($r->json('empleados'))->firstWhere('nombre', 'Diego');
    expect($d['usuario']['rol'])->toBe('vendedor')->and($d['usuario']['sin_permiso'])->toContain('Diagnóstico', 'Reparación');
    $this->postJson('/panel/simulacion/empleados', s67Datos(['nombre' => 'X', 'rol_sistema' => 'dueño']))->assertStatus(422);
});
