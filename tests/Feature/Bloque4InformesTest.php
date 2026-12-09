<?php

/**
 * Simulador integral — bloque 4: R9 (informes, indicadores, comparación avanzada) y R10
 * (espectador), integrados con R0–R8.
 *
 * SQLite en memoria (real y demo). Todo lo que se prueba aquí es de solo lectura sobre la
 * simulación: los informes se calculan con operaciones confirmadas de la demo y el espectador
 * nunca escribe.
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\SimulacionClienteEspera;
use App\Models\SimulacionClienteVirtual;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEmpleadoTarea;
use App\Models\SimulacionEscenario;
use App\Models\SimulacionEvento;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionPuntoControl;
use App\Models\SimulacionReloj;
use App\Models\Venta;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Espectador\Espectador;
use App\Support\Simulacion\Informes\ComparacionCorridas;
use App\Support\Simulacion\Informes\InformeCorrida;
use App\Support\Simulacion\Informes\PeriodoInforme;
use App\Support\Simulacion\Intervenciones\Intervenciones;
use App\Support\Simulacion\Motor\LanzadorMotor;
use App\Support\Simulacion\Motor\PasoSimulacion;
use App\Support\Simulacion\Personal\Empleados;
use App\Support\Simulacion\Personal\Personal;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

const B4_ZONA = 'America/Argentina/Buenos_Aires';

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
    Escenarios::olvidar();
    ClientesVirtuales::olvidar();
    Intervenciones::olvidar();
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
    Escenarios::olvidar();
});

function b4Horario(): array
{
    $h = [];
    foreach (range(1, 7) as $d) {
        $h[(string) $d] = $d <= 5 ? ['entrada' => '09:00', 'salida' => '18:00'] : null;
    }

    return ['dias' => $h, 'descanso' => ['inicio' => null, 'minutos' => 0, 'pago' => false]];
}

function b4Empleado(array $cambios = []): SimulacionEmpleado
{
    return ModoDemo::usar(fn () => Empleados::crear(array_merge([
        'nombre' => 'Ana', 'apellido' => 'Prueba', 'rol' => 'tecnico', 'capacidades' => ['diagnostico', 'cotizacion', 'reparacion', 'control_calidad'],
        'especialidades' => [], 'habilidades' => ['tecnica' => 4, 'atencion' => 4, 'ventas' => 4, 'administracion' => 3, 'calidad' => 4],
        'experiencia_meses' => 48, 'autonomia' => 5, 'productividad' => 100, 'dificultad_maxima' => 5, 'max_ordenes' => 6, 'horario' => b4Horario(),
        'asistencia_pct' => 100, 'puntualidad_pct' => 100, 'permite_extra' => false, 'max_extra_min' => 0, 'objetivos' => [], 'modalidad' => 'mensual',
        'sueldo' => 1040000, 'comisiones' => [], 'bono_presentismo' => 0,
    ], $cambios)));
}

/** Lunes a viernes 09:00–18:00, sábado 09:00–13:00. 2026-12-07 es lunes. */
function b4Corrida(array $datos = []): SimulacionCorrida
{
    $semana = [];
    foreach (range(1, 5) as $d) {
        $semana[$d] = ['apertura' => '09:00', 'cierre' => '18:00'];
    }

    return ModoDemo::usar(fn () => Corridas::iniciar(Corridas::crear(array_merge([
        'nombre' => 'Informe', 'inicio' => '2026-12-07T09:00', 'escenario' => 'jornada', 'velocidad' => 1, 'operaciones_por_hora' => 1, 'ritmo' => 'tiempo',
        'fuera_de_horario' => false, 'calendario' => ['semana' => $semana + [6 => ['apertura' => '09:00', 'cierre' => '13:00'], 7 => null], 'feriados' => [], 'especiales' => []],
    ], $datos))));
}

function b4Paso(int $minutos): array
{
    return ModoDemo::usar(function () use ($minutos) {
        RelojVirtual::tick($minutos * 60_000);
        SimulacionReloj::query()->update(['credito' => 0]);

        return PasoSimulacion::ejecutar(null);
    });
}

function b4Cliente(array $cambios = []): SimulacionClienteVirtual
{
    return ModoDemo::usar(fn () => ClientesVirtuales::crear(array_merge([
        'nombre' => 'Carla', 'apellido' => 'Virtual', 'edad' => 34, 'presupuesto' => 500000, 'exigencia' => 2, 'paciencia_min' => 120, 'sensibilidad_precio' => 1,
        'sensibilidad_espera' => 2, 'urgencia' => 3, 'frecuencia_dias' => 30, 'fidelidad' => 80, 'prob_regreso' => 50, 'prob_abandono' => 0,
        'preferencias' => ['interes' => 'ambos', 'medio' => 'cualquiera', 'producto' => 'cualquiera'],
    ], $cambios)));
}

function b4Encolar(SimulacionClienteVirtual $c, string $tipo, string $hora): SimulacionClienteEspera
{
    return ModoDemo::usar(fn () => ClientesVirtuales::encolar($c->fresh(), $tipo, CarbonImmutable::parse($hora, B4_ZONA)->utc(), SimulacionCorrida::activa()));
}

/** Corrida con personal activo, ventas y una reparación en curso o entregada. */
function b4Negocio(int $pasos = 40): array
{
    $c = b4Corrida();
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true]));
    // S7: en MobilPro el rol Técnico no crea cotizaciones: la prepara recepción.
    $recep = b4Empleado(['nombre' => 'Camila', 'apellido' => 'Ríos', 'rol' => 'recepcion', 'capacidades' => ['recepcion', 'entrega', 'atencion', 'venta', 'cotizacion'],
        'comisiones' => ['ventas_pct' => 5]]);
    $vend = b4Empleado(['nombre' => 'Vera', 'apellido' => 'Sosa', 'rol' => 'vendedor', 'capacidades' => ['venta', 'atencion'], 'habilidades' => ['ventas' => 5, 'atencion' => 5]]);
    $tec = b4Empleado(['nombre' => 'Martín', 'apellido' => 'Herrera', 'experiencia_meses' => 90, 'habilidades' => ['tecnica' => 5, 'calidad' => 5],
        'comisiones' => ['reparaciones_pct' => 10]]);
    $clientes = [];
    foreach (['Julia', 'Rico', 'Paz', 'Lola'] as $i => $n) {
        $clientes[$n] = b4Cliente(['nombre' => $n]);
    }
    b4Encolar($clientes['Julia'], 'recepcion', '2026-12-07 09:00');
    b4Encolar($clientes['Rico'], 'venta', '2026-12-07 09:05');
    b4Encolar($clientes['Paz'], 'venta', '2026-12-07 09:20');
    b4Encolar($clientes['Lola'], 'venta', '2026-12-07 10:00');
    for ($i = 0; $i < $pasos; $i++) {
        b4Paso(15);
    }

    return ['corrida' => $c->fresh(), 'recep' => $recep, 'vend' => $vend, 'tec' => $tec, 'clientes' => $clientes];
}

/** Momento local «Y-m-d\TH:i» del reloj virtual. */
function b4Ahora(): string
{
    return ModoDemo::usar(fn () => RelojVirtual::instante()->setTimezone(B4_ZONA)->format('Y-m-d\TH:i'));
}

function b4Informe(?SimulacionCorrida $c = null, ?string $desde = null, ?string $hasta = null, array $filtros = []): array
{
    return ModoDemo::usar(function () use ($c, $desde, $hasta, $filtros) {
        $c = ($c ?? SimulacionCorrida::query()->latest('id')->first())->fresh();

        return InformeCorrida::generar($c, PeriodoInforme::de($c, $desde, $hasta), $filtros);
    });
}

/** Ventas confirmadas de la corrida (las que el informe debe contar). */
function b4Ventas(SimulacionCorrida $c)
{
    return ModoDemo::usar(function () use ($c) {
        $ids = SimulacionEvento::query()->where('corrida_id', $c->id)->where('codigo', 'venta.confirmada')->pluck('sujeto_id');

        return Venta::query()->whereIn('id', $ids)->whereNull('anulada_at')->with('detalles')->get();
    });
}

/** Huella de TODO lo que vive en la demo: el espectador y los informes no escriben nada. */
function b4HuellaDemo(): array
{
    return ModoDemo::usar(function () {
        $db = DB::connection(ModoDemo::CONEXION);
        $h = [];
        foreach ($db->getSchemaBuilder()->getTableListing() as $t) {
            $t = str_contains($t, '.') ? substr($t, strrpos($t, '.') + 1) : $t;
            if (in_array($t, ['sessions', 'cache', 'cache_locks', 'jobs', 'migrations'], true)) {
                continue;
            }
            $h[$t] = [$db->table($t)->count(), $db->getSchemaBuilder()->hasColumn($t, 'updated_at') ? (string) $db->table($t)->max('updated_at') : null];
        }

        return $h;
    });
}

function b4HuellaReal(): array
{
    $real = DB::connection(ModoDemo::conexionReal());
    $h = [];
    foreach (['users', 'usuario_roles', 'clientes', 'cliente_contactos', 'ordenes_reparacion', 'orden_cotizaciones', 'ventas', 'venta_pagos', 'cliente_movimientos',
        'inventario_movimientos', 'caja_movimientos', 'asientos', 'actividades', 'simulacion_corridas', 'simulacion_eventos', 'simulacion_empleado_tareas'] as $t) {
        $h[$t] = $real->getSchemaBuilder()->hasTable($t) ? $real->table($t)->count() : null;
    }
    $h['stock'] = $real->table('articulos_inventario')->orderBy('id')->pluck('stock', 'id')->all();

    return $h;
}

// ================================================================== R9 — informes

test('R9: resumen y economía salen de las operaciones confirmadas: ingresos, costos, margen, nómina, resultado, rentabilidad y caja por separado', function () {
    $real = b4HuellaReal();
    $n = b4Negocio(40);
    $c = $n['corrida'];
    $ventas = b4Ventas($c);
    expect($ventas->count())->toBeGreaterThan(0);
    // Se carga el costo de una línea (en la demo) para verificar el costo de lo vendido y el margen.
    $det = $ventas->first()->detalles->first();
    ModoDemo::usar(fn () => DB::connection(ModoDemo::CONEXION)->table('venta_detalles')->where('id', $det->id)->update(['costo_unitario' => 8000]));
    $i = b4Informe($c);
    $e = $i['economia'];

    $ingresoVentas = round($ventas->sum(fn ($v) => (float) $v->getRawOriginal('total')), 2);
    expect((float) $e['ingresos_ventas'])->toBe($ingresoVentas)
        ->and($i['resumen']['ventas'])->toBe($ventas->count())
        ->and($i['ventas']['cantidad'])->toBe($ventas->count())
        ->and($i['ventas']['ticket_promedio'])->toEqual(round($ingresoVentas / $ventas->count(), 2))
        ->and((float) $e['costo_mercaderia'])->toBe(round(8000 * (float) $det->cantidad, 2))
        ->and((float) $e['margen_bruto'])->toBe(round((float) $e['ingresos'] - (float) $e['costo_vendido'], 2))
        // Nómina: el costo laboral parte de la nómina de R5 (no se recalcula aparte).
        ->and((float) $e['costo_laboral'])->toBeGreaterThan(0)
        ->and(bccomp($e['costo_laboral'], InformeCorrida::nominaVerificada($c, PeriodoInforme::de($c)), 2))->toBeGreaterThanOrEqual(0)
        ->and((float) $e['gastos'])->toBe(round((float) $e['costo_laboral'] + (float) $e['gastos_operativos'], 2))
        ->and((float) $e['resultado_neto'])->toBe(round((float) $e['margen_bruto'] - (float) $e['gastos'], 2))
        ->and($e['rentabilidad_pct'])->toEqual(round(100 * (float) $e['resultado_neto'] / (float) $e['ingresos'], 1))
        ->and($i['resumen']['resultado'])->toBe($e['resultado_neto'])
        ->and($i['resumen']['costo_laboral'])->toBe($e['costo_laboral'])
        // Caja aparte: lo cobrado no es el resultado.
        ->and((float) $e['caja']['cobrado'])->toBe(round(ModoDemo::usar(fn () => (float) DB::connection(ModoDemo::CONEXION)->table('venta_pagos')->whereIn('venta_id', $ventas->pluck('id'))->sum('importe')), 2))
        ->and($e['caja']['nota'])->toContain('cobrar no es ganar')
        ->and($e['caja']['cobrado'])->not->toBe($e['resultado_neto']);
    // Producto sin costo cargado: no se inventa margen y se avisa.
    $sinCosto = collect($e['productos'])->first(fn ($p) => $p['sin_costo'] > 0);
    if ($sinCosto) {
        expect($sinCosto['margen'])->toBeNull()->and($sinCosto['margen_pct'])->toBeNull()
            ->and(collect($i['avisos'])->contains(fn ($a) => str_contains($a, 'sin costo cargado')))->toBeTrue();
    }
    $conCosto = collect($e['productos'])->first(fn ($p) => $p['sin_costo'] === 0);
    if ($conCosto) {
        expect((float) $conCosto['margen'])->toBe(round((float) $conCosto['ingresos'] - (float) $conCosto['costo'], 2));
    }
    // Series por día: la suma de ingresos coincide con el total.
    expect(round(collect($i['series']['ingresos'])->sum('valor'), 2))->toBe(round((float) $e['ingresos'], 2));
    expect(b4HuellaReal())->toBe($real);
});

test('R9: ventas por empleado y por tipo de cliente, conversión y ventas perdidas; empleados comparados por rol con nómina y resultado atribuible', function () {
    $n = b4Negocio(40);
    // Un cliente que no encuentra a nadie libre a tiempo se va: venta perdida.
    $apurado = b4Cliente(['nombre' => 'Apurado', 'paciencia_min' => 5]);
    ModoDemo::usar(fn () => SimulacionEmpleado::query()->whereKey([$n['recep']->id, $n['vend']->id])->update(['estado_laboral' => 'inactivo']));
    b4Encolar($apurado, 'venta', b4Ahora());
    foreach (range(1, 4) as $_) {
        b4Paso(15);
    }
    $i = b4Informe($n['corrida']);
    $v = $i['ventas'];
    expect(collect($v['por_empleado'])->sum('cantidad'))->toBe($v['cantidad'])
        ->and(round(collect($v['por_empleado'])->sum('importe'), 2))->toBe(round((float) $v['importe'], 2))
        ->and(collect($v['por_tipo_cliente'])->sum('cantidad'))->toBe($v['cantidad'])
        ->and($v['perdidas'])->toBeGreaterThanOrEqual(1)
        ->and($v['conversion_pct'])->toEqual(round(100 * $v['cantidad'] / $v['consultas'], 1));
    $filas = collect($i['empleados']['filas'])->keyBy('id');
    $tareas = ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->where('estado', 'completada')->get()->groupBy('empleado_id'));
    foreach ([$n['recep'], $n['vend'], $n['tec']] as $emp) {
        expect($filas[$emp->id]['tareas'])->toBe(($tareas[$emp->id] ?? collect())->count());
    }
    // Cada grupo es de un solo rol: la productividad del técnico no se compara con la del vendedor.
    foreach ($i['empleados']['grupos'] as $g) {
        expect(collect($g['empleados'])->map(fn ($id) => $filas[$id]['rol'])->unique()->values()->all())->toBe([$g['rol']]);
    }
    $vend = $filas[$n['vend']->id];
    expect($vend['resultado_atribuible'])->toEqual(round($vend['ingreso_atribuible'] - $vend['costo_laboral'], 2))
        ->and($filas[$n['tec']->id]['costo_laboral'])->toBeGreaterThan(0)
        ->and(round($filas->sum('costo_laboral'), 2))->toBe(round((float) $i['economia']['costo_laboral'], 2));
    $deRecep = collect($v['por_empleado'])->firstWhere('clave', (string) $n['recep']->id);
    if ($deRecep) {
        expect($filas[$n['recep']->id]['comisiones'])->toEqual(round($deRecep['importe'] * 0.05, 2));
    }
});

test('R9: taller y clientes: recibidas, finalizadas, entregas, tiempos, cotizaciones, reclamos y garantías; con especialidades distintas se advierte', function () {
    $n = b4Negocio(10);
    $orden = null;
    foreach (range(1, 400) as $_) {
        b4Paso(15);
        $orden ??= ModoDemo::usar(fn () => OrdenReparacion::query()->first());
        if ($orden && ModoDemo::usar(fn () => $orden->fresh()->estado) === 'entregado') {
            break;
        }
    }
    expect(ModoDemo::usar(fn () => $orden->fresh()->estado))->toBe('entregado');
    $julia = $n['clientes']['Julia']->fresh();
    ModoDemo::usar(fn () => Intervenciones::registrar(['tipo' => 'queja', 'parametros' => ['cliente_id' => $julia->id, 'motivo' => 'Demora'], 'cuando' => 'ahora']));
    ModoDemo::usar(fn () => Intervenciones::registrar(['tipo' => 'reclamo', 'parametros' => ['cliente_id' => $julia->id, 'motivo' => 'Falla otra vez', 'orden_id' => $orden->id, 'garantia' => true], 'cuando' => 'ahora']));
    // Un segundo técnico con otra especialidad: el grupo se marca como no comparable directamente.
    b4Empleado(['nombre' => 'Otro', 'apellido' => 'Técnico', 'especialidades' => ['placa']]);
    b4Paso(15);

    $i = b4Informe($n['corrida']);
    $t = $i['taller'];
    $aprobada = ModoDemo::usar(fn () => SimulacionEvento::query()->where('codigo', 'cotizacion.aprobada')->exists());
    expect($t['recibidas'])->toBe(1)->and($t['entregadas'])->toBe(1)->and($t['finalizadas'])->toBe(1)
        ->and($t['cotizaciones_aceptadas'] + $t['cotizaciones_rechazadas'])->toBe(1)
        ->and($t['cotizaciones_aceptadas'])->toBe($aprobada ? 1 : 0)
        ->and($t['tiempo_reparacion_horas'])->toBeGreaterThan(0)
        ->and($t['tiempo_efectivo_horas'])->toBeGreaterThan(0)
        ->and(collect($t['por_tecnico'])->firstWhere('clave', (string) $n['tec']->id)['ordenes'])->toBe(1)
        ->and($i['resumen']['ordenes_recibidas'])->toBe(1);
    if ($aprobada) {
        $entrega = ModoDemo::usar(fn () => DB::connection(ModoDemo::CONEXION)->table('orden_entregas')->where('orden_id', $orden->id)->first());
        expect((float) $i['economia']['ingresos_servicios'])->toBe((float) $entrega->importe_final)
            ->and($i['resumen']['reparaciones'])->toBe(1);
    }
    $cl = $i['clientes'];
    // La queja es un reclamo; el pedido de garantía se cuenta como garantía (no dos veces).
    expect($cl['reclamos'])->toBe(1)->and($cl['garantias'])->toBe(1)
        ->and($i['resumen']['reclamos'])->toBe(1)->and($i['resumen']['garantias'])->toBe(1)
        ->and($cl['participantes'])->toBeGreaterThanOrEqual(4)
        ->and($cl['presupuestos_aceptados'] + $cl['presupuestos_rechazados'])->toBe(1);
    $grupo = collect($i['empleados']['grupos'])->firstWhere('rol', 'tecnico');
    expect($grupo['comparable'])->toBeFalse()->and($grupo['advertencia'])->toContain('especialidad');
});

test('R9: períodos y filtros: día, rango, empleado, producto, servicio, cliente y escenario', function () {
    $n = b4Negocio(40); // lunes 07: ventas
    foreach (range(1, 40) as $_) {
        b4Paso(30); // pasa al martes 08 sin clientes nuevos
    }
    ModoDemo::usar(fn () => Escenarios::crear(['nombre' => 'Martes flojo', 'condiciones' => [['tipo' => 'temporada_baja', 'intensidad' => 3]], 'prioridad' => 10, 'activo' => true]));
    foreach (range(1, 4) as $_) {
        b4Paso(30);
    }
    $c = $n['corrida'];
    $todo = b4Informe($c);
    $lunes = b4Informe($c, '2026-12-07', '2026-12-07');
    $martes = b4Informe($c, '2026-12-08', '2026-12-08');
    expect($lunes['periodo']['dias'])->toBe(1)->and($lunes['ventas']['cantidad'])->toBe($todo['ventas']['cantidad'])
        ->and($martes['ventas']['cantidad'])->toBe(0)->and((float) $martes['economia']['ingresos_ventas'])->toBe(0.0)
        // Fuera de la corrida se recorta a sus extremos.
        ->and(b4Informe($c, '2020-01-01', '2030-01-01')['periodo']['desde'])->toBe('2026-12-07');

    $vend = b4Informe($c, null, null, ['empleado_id' => $n['vend']->id]);
    expect($vend['ventas']['cantidad'])->toBe(collect($todo['ventas']['por_empleado'])->firstWhere('clave', (string) $n['vend']->id)['cantidad'] ?? 0)
        ->and(collect($vend['empleados']['filas'])->pluck('id')->all())->toBe([$n['vend']->id])
        ->and(collect($vend['avisos'])->contains(fn ($a) => str_contains($a, 'Con un filtro')))->toBeTrue();
    $prod = $todo['economia']['productos'][0];
    $soloProd = b4Informe($c, null, null, ['producto' => $prod['clave']]);
    expect(collect($soloProd['economia']['productos'])->pluck('clave')->all())->toBe([$prod['clave']])
        ->and((float) $soloProd['economia']['productos'][0]['ingresos'])->toBe((float) $prod['ingresos']);
    $rico = $n['clientes']['Rico']->fresh();
    $soloRico = b4Informe($c, null, null, ['cliente_virtual_id' => $rico->id]);
    expect($soloRico['ventas']['cantidad'])->toBe($rico->compras);
    $soloServicio = b4Informe($c, null, null, ['servicio' => 'Servicio inexistente']);
    expect($soloServicio['taller']['recibidas'])->toBe(0)->and($soloServicio['ventas']['cantidad'])->toBe(0);
    // Escenario: el filtro limita al tramo en que rigió (el martes, sin ventas).
    $esc = ModoDemo::usar(fn () => SimulacionEscenario::query()->where('nombre', 'Martes flojo')->value('id'));
    $conEsc = b4Informe($c, null, null, ['escenario_id' => $esc]);
    expect($conEsc['ventas']['cantidad'])->toBe(0)
        ->and(collect($todo['escenarios']['lista'])->pluck('nombre')->all())->toContain('Martes flojo');
    // Opciones de filtros armadas con los datos de la corrida.
    $o = ModoDemo::usar(fn () => InformeCorrida::opciones($c->fresh()));
    expect(collect($o['empleados'])->pluck('valor')->all())->toContain((string) $n['vend']->id)
        ->and(collect($o['productos'])->pluck('valor')->all())->toContain($prod['clave'])
        ->and(collect($o['escenarios'])->pluck('texto')->all())->toContain('Martes flojo');
});

test('R9: escenarios con datos insuficientes; conclusiones respaldadas por indicadores; sin datos no se concluye', function () {
    // Corrida sin operaciones: nada que concluir.
    $vacia = b4Corrida();
    b4Paso(30);
    // Informar es solo lectura: aunque falte la configuración del personal, no se crea.
    ModoDemo::usar(fn () => SimulacionPersonal::query()->delete());
    $i = b4Informe($vacia);
    ModoDemo::usar(fn () => (new Espectador)->general());
    expect(ModoDemo::usar(fn () => SimulacionPersonal::query()->count()))->toBe(0);
    expect($i['conclusiones']['lista'])->toBe([])
        ->and($i['conclusiones']['sin_datos'])->not->toBeEmpty()
        ->and(collect($i['avisos'])->contains(fn ($a) => str_contains($a, 'No hay operaciones confirmadas')))->toBeTrue();
    ModoDemo::usar(fn () => Corridas::cerrar($vacia->fresh(), 'cancelada'));

    $n = b4Negocio(20);
    ModoDemo::usar(fn () => Escenarios::crear(['nombre' => 'Corto', 'condiciones' => [['tipo' => 'local_lleno', 'intensidad' => 2]], 'prioridad' => 5, 'activo' => true]));
    b4Paso(15);
    $i = b4Informe($n['corrida']);
    $e = collect($i['escenarios']['lista'])->firstWhere('nombre', 'Corto');
    expect($e)->not->toBeNull()->and($e['suficiente'])->toBeFalse()->and($e['clasificacion'])->toBe('insuficiente')
        ->and($e['veredicto'])->toContain('insuficientes')
        ->and(collect($i['conclusiones']['lista'])->pluck('clave')->all())->not->toContain('escenario');
    // Cada conclusión trae su respaldo y coincide con los indicadores del informe.
    foreach ($i['conclusiones']['lista'] as $x) {
        expect($x['evidencia'])->not->toBeEmpty();
    }
    $res = collect($i['conclusiones']['lista'])->firstWhere('clave', 'resultado');
    expect($res)->not->toBeNull()
        ->and(collect($res['evidencia'])->firstWhere('texto', 'Resultado neto')['valor'])->toBe($i['economia']['resultado_neto'])
        ->and($res['nivel'])->toBe((float) $i['economia']['resultado_neto'] < 0 ? 'mal' : 'bien');
    // Con pocos clientes no se evalúan esperas ni capacidad (no se inventan causas).
    expect(collect($i['conclusiones']['lista'])->pluck('clave')->all())->not->toContain('capacidad')
        ->and(collect($i['conclusiones']['sin_datos'])->contains(fn ($s) => str_contains($s, 'llegadas')))->toBeTrue();
});

test('R9: comparación avanzada: diferencias absolutas y porcentuales, mejoras y empeoramientos, períodos equivalentes, advertencias y datos incompletos', function () {
    $a = b4Negocio(40)['corrida'];
    ModoDemo::usar(fn () => Corridas::cerrar($a->fresh(), 'finalizada'));
    // La foto del informe queda guardada al cerrar.
    $foto = ModoDemo::usar(fn () => $a->fresh()->resultados['informe']['indicadores']);
    expect($foto)->toHaveKeys(['ingresos', 'resultado', 'costo_laboral']);

    $b = b4Corrida(['nombre' => 'Otra', 'inicio' => '2026-12-14T09:00', 'operaciones_por_hora' => 2]);
    b4Encolar(b4Cliente(['nombre' => 'Única']), 'venta', '2026-12-14 09:00');
    foreach (range(1, 60) as $_) {
        b4Paso(30);
    }
    ModoDemo::usar(fn () => Corridas::cerrar($b->fresh(), 'finalizada'));

    $cmp = ModoDemo::usar(fn () => ComparacionCorridas::comparar([$a->fresh(), $b->fresh()]));
    expect($cmp['equivalente'])->toBeTrue()->and($cmp['columnas'])->toHaveCount(2);
    $min = min($cmp['columnas'][0]['dias_totales'], $cmp['columnas'][1]['dias_totales']);
    expect($cmp['dias_comparados'])->toBe($min)
        ->and($cmp['columnas'][0]['periodo']['dias'])->toBe($min)->and($cmp['columnas'][1]['periodo']['dias'])->toBe($min)
        ->and($cmp['columnas'][0]['valida'])->toBeTrue()->and($cmp['columnas'][1]['valida'])->toBeTrue();
    foreach ($cmp['filas'] as $f) {
        [$x, $y] = $f['valores'];
        $d = $f['diferencias'][1];
        if ($x === null || $y === null) {
            expect($d['tendencia'])->toBe('sin_datos');

            continue;
        }
        expect($d['absoluta'])->toEqual(round((float) $y - (float) $x, 2));
        if (abs((float) $x) > 0.0001) {
            expect($d['porcentual'])->toEqual(round(100 * $d['absoluta'] / abs((float) $x), 1));
        }
        if ($f['sentido'] !== null && abs($d['absoluta']) >= 0.005) {
            expect($d['tendencia'])->toBe((($d['absoluta'] > 0) === ($f['sentido'] === 'mayor')) ? 'mejoro' : 'empeoro');
        }
    }
    expect(collect($cmp['filas'])->firstWhere('clave', 'ingresos')['valores'][0])->toBeGreaterThan(0)
        ->and(collect($cmp['advertencias'])->contains(fn ($w) => str_contains($w, 'operaciones por hora')))->toBeTrue()
        ->and($cmp['resumen'][0])->toHaveKeys(['mejoraron', 'empeoraron']);

    // Una corrida sin operaciones no se presenta como comparación válida.
    $vacia = b4Corrida(['nombre' => 'Vacía', 'inicio' => '2026-12-21T09:00']);
    b4Paso(60);
    ModoDemo::usar(fn () => Corridas::cerrar($vacia->fresh(), 'finalizada'));
    $con = ModoDemo::usar(fn () => ComparacionCorridas::comparar([$a->fresh(), $vacia->fresh()]));
    expect($con['columnas'][1]['valida'])->toBeFalse()
        ->and($con['columnas'][1]['motivo_invalida'])->toContain('operaciones')
        ->and(collect($con['filas'])->map(fn ($f) => $f['diferencias'][1]['tendencia'])->unique()->values()->all())->toBe(['sin_datos'])
        ->and(collect($con['advertencias'])->contains(fn ($w) => str_contains($w, 'no es una comparación válida')))->toBeTrue();

    // Operaciones que ya no están en la demo: incompleta en vivo; con corridas completas se usa la foto guardada al cerrar.
    ModoDemo::usar(fn () => SimulacionEvento::query()->where('corrida_id', $a->id)->where('codigo', 'venta.confirmada')->update(['sujeto_id' => 999999]));
    $eq = ModoDemo::usar(fn () => ComparacionCorridas::comparar([$a->fresh(), $b->fresh()], true));
    $comp = ModoDemo::usar(fn () => ComparacionCorridas::comparar([$a->fresh(), $b->fresh()], false));
    expect($eq['columnas'][0]['valida'])->toBeFalse()
        ->and($comp['columnas'][0]['origen'])->toBe('foto')->and($comp['columnas'][0]['valida'])->toBeTrue()
        ->and(collect($comp['filas'])->firstWhere('clave', 'ingresos')['valores'][0])->toEqual($foto['ingresos'])
        ->and(collect($comp['advertencias'])->contains(fn ($w) => str_contains($w, 'resultados guardados')))->toBeTrue();
});

test('R9 HTTP: informe con filtros y comparación ampliada (hasta 6 corridas); sin permiso o sin simulación no opera', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($admin);
    $n = b4Negocio(30);
    $c = $n['corrida'];
    $this->getJson('/panel/simulacion/informes')->assertOk()->assertJsonPath('informe.corrida.id', $c->id)
        ->assertJsonStructure(['corridas', 'opciones' => ['empleados', 'productos', 'servicios', 'escenarios', 'clientes'],
            'informe' => ['resumen', 'ventas', 'taller', 'empleados', 'clientes', 'economia', 'escenarios', 'series', 'avisos', 'conclusiones']]);
    $this->getJson("/panel/simulacion/informes?corrida_id={$c->id}&desde=2026-12-07&hasta=2026-12-07&empleado_id={$n['vend']->id}")->assertOk()
        ->assertJsonPath('informe.periodo.dias', 1)->assertJsonPath('informe.filtros.empleado_id', (string) $n['vend']->id);
    $this->getJson('/panel/simulacion/informes?desde=07-12-2026')->assertStatus(422);

    ModoDemo::usar(fn () => Corridas::cerrar($c->fresh(), 'finalizada'));
    $d = b4Corrida(['inicio' => '2026-12-14T09:00']);
    b4Paso(30);
    $r = $this->getJson("/panel/simulacion/corridas/comparar?ids[]={$c->id}&ids[]={$d->id}")->assertOk()
        ->assertJsonStructure(['corridas', 'filas', 'avanzada' => ['equivalente', 'columnas', 'filas', 'resumen', 'advertencias']]);
    expect($r->json('avanzada.equivalente'))->toBeTrue()
        ->and($this->getJson("/panel/simulacion/corridas/comparar?ids[]={$c->id}&ids[]={$d->id}&equivalente=0")->json('avanzada.equivalente'))->toBeFalse();
    $this->getJson('/panel/simulacion/corridas/comparar?'.http_build_query(['ids' => range(1, 7)]))->assertStatus(422);

    $vendedor = e17Usuario('vendedor');
    $vendedor->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($vendedor)->getJson('/panel/simulacion/informes')->assertForbidden();
    $admin->forceFill(['preferencias' => ['simulacion' => false]])->save();
    $this->actingAs($admin->fresh())->getJson('/panel/simulacion/informes')->assertStatus(409);
});

// ================================================================== R10 — espectador

/** Avanza hasta que el empleado tenga una tarea en curso. */
function b4HastaTarea(SimulacionEmpleado $e, int $pasos = 40, int $minutos = 2): ?SimulacionEmpleadoTarea
{
    for ($i = 0; $i < $pasos; $i++) {
        b4Paso($minutos);
        $t = ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->where('empleado_id', $e->id)->whereIn('estado', ['en_curso', 'intervencion'])->first());
        if ($t) {
            return $t;
        }
    }

    return null;
}

test('R10: vista general, selección de un empleado, estado y tarea actual, sectores y cambio rápido de empleado', function () {
    b4Corrida();
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true]));
    $tec = b4Empleado(['nombre' => 'Martín', 'apellido' => 'Herrera']);
    $vend = b4Empleado(['nombre' => 'Vera', 'apellido' => 'Sosa', 'rol' => 'vendedor', 'capacidades' => ['venta', 'atencion']]);
    $aus = b4Empleado(['nombre' => 'Rita', 'apellido' => 'Lejos', 'rol' => 'vendedor', 'capacidades' => ['venta']]);
    ModoDemo::usar(fn () => Intervenciones::registrar(['tipo' => 'empleado_ausente', 'parametros' => ['empleado_id' => $aus->id], 'cuando' => 'ahora']));
    b4Encolar(b4Cliente(), 'venta', '2026-12-07 09:00');
    $t = b4HastaTarea($vend);
    expect($t)->not->toBeNull();

    $g = ModoDemo::usar(fn () => (new Espectador)->general());
    $porId = collect($g['empleados'])->keyBy('id');
    expect($g['reloj']['en_vivo'])->toBeTrue()
        ->and($porId[$vend->id]['estado'])->toBe('trabajando')
        ->and($porId[$vend->id]['tarea']['id'])->toBe($t->id)
        ->and($porId[$vend->id]['actividad'])->toContain('Vendiendo')
        ->and($porId[$vend->id]['sector'])->toBe('mostrador')
        ->and($porId[$tec->id]['estado'])->toBe('libre')
        ->and($porId[$aus->id]['estado'])->toBe('ausente')
        ->and(collect($g['conteo'])->sum('cantidad'))->toBe(3)
        ->and(collect($g['sectores'])->pluck('clave')->all())->toContain('mostrador', 'taller')
        ->and($g['aviso'])->toContain('no es una grabación');
    // Ficha completa del elegido y cambio a otro empleado.
    $uno = ModoDemo::usar(fn () => (new Espectador)->empleado($vend->id));
    $otro = ModoDemo::usar(fn () => (new Espectador)->empleado($tec->id));
    expect($uno['empleado'])->toHaveKeys(['nombre', 'rol_texto', 'especialidades', 'estado', 'minutos_hoy', 'productividad', 'capacidades', 'horario_hoy'])
        ->and($uno['actual']['id'])->toBe($t->id)->and($uno['actual']['progreso'])->not->toBeNull()
        ->and($uno['escena_actual']['pantalla'])->toContain('Ventas')
        ->and($otro['empleado']['nombre'])->toBe('Martín Herrera')->and($otro['actual'])->toBeNull();
    expect(fn () => ModoDemo::usar(fn () => (new Espectador)->empleado(999999)))->toThrow(ValidationException::class);
});

test('R10: historial filtrable y reconstrucción paso a paso de una actividad, identificada como simulación visual y sin datos de contacto', function () {
    $n = b4Negocio(40);
    $e = ModoDemo::usar(fn () => new Espectador);
    $todo = ModoDemo::usar(fn () => $e->historial([]));
    $tareas = ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->count());
    expect($todo['total'])->toBe($tareas)->and($todo['filas'])->not->toBeEmpty();
    $deVera = ModoDemo::usar(fn () => $e->historial(['empleado_id' => $n['vend']->id]));
    expect(collect($deVera['filas'])->pluck('empleado_id')->unique()->values()->all())->toBe([$n['vend']->id]);
    $ventas = ModoDemo::usar(fn () => $e->historial(['tipo' => 'venta']));
    expect(collect($ventas['filas'])->pluck('tipo')->unique()->values()->all())->toBe(['venta'])
        ->and(ModoDemo::usar(fn () => $e->historial(['desde' => '2026-12-09']))['total'])->toBe(0)
        ->and(ModoDemo::usar(fn () => $e->historial(['corrida_id' => 999999]))['total'])->toBe(0)
        ->and(ModoDemo::usar(fn () => $e->historial(['resultado' => 'completada']))['total'])->toBe(ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->where('estado', 'completada')->count()));

    // Reconstrucción de una venta: escena con la pantalla de ventas, pasos en orden y navegación entre actividades.
    $venta = ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->where('tipo', 'venta')->where('estado', 'completada')->orderBy('inicio')->first());
    $r = ModoDemo::usar(fn () => $e->reconstruccion($venta->id));
    $tipos = collect($r['pasos'])->pluck('tipo')->all();
    expect($r['aviso'])->toContain('Simulación visual')->and($r['aviso'])->toContain('No es una grabación')
        ->and($r['escena']['pantalla'])->toContain('Ventas')
        ->and($tipos[0])->toBe('inicio')->and($tipos)->toContain('consulta', 'decision', 'resultado', 'duracion', 'proxima')
        ->and(collect($r['pasos'])->pluck('numero')->all())->toBe(range(1, count($r['pasos'])))
        ->and(collect($r['pasos'])->pluck('hora')->all())->toBe(collect($r['pasos'])->pluck('hora')->sort()->values()->all());
    $json = json_encode($r, JSON_UNESCAPED_UNICODE);
    $contactos = ModoDemo::usar(fn () => DB::connection(ModoDemo::CONEXION)->table('cliente_contactos')->pluck('valor')->filter()->all());
    foreach ($contactos as $contacto) {
        expect($json)->not->toContain((string) $contacto);
    }
    // Actividad siguiente del mismo empleado y vuelta atrás.
    if ($r['siguiente']) {
        $sig = ModoDemo::usar(fn () => $e->reconstruccion($r['siguiente']['id']));
        expect($sig['empleado']['id'])->toBe($r['empleado']['id'])->and($sig['anterior']['id'])->toBe($venta->id);
    }
    // Un diagnóstico muestra la pantalla de la orden y el evento registrado.
    $diag = ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->where('tipo', 'diagnostico')->where('estado', 'completada')->first());
    if ($diag) {
        $rd = ModoDemo::usar(fn () => $e->reconstruccion($diag->id));
        expect($rd['escena']['suficiente'])->toBeTrue()->and(collect($rd['escena']['campos'])->pluck('clave')->all())->toContain('orden', 'equipo')
            ->and(collect($rd['pasos'])->pluck('codigo')->filter()->values()->all())->toContain('orden.diagnosticada');
    }
    // Los eventos de la tarea quedan vinculados al empleado y a la tarea.
    expect(ModoDemo::usar(fn () => SimulacionEvento::query()->where('tarea_id', $venta->id)->where('empleado_virtual_id', $venta->empleado_id)->exists()))->toBeTrue();
});

test('R10: seguimiento sincronizado con el reloj virtual: estado en un momento anterior, límites y secuencia de la tarea en curso', function () {
    b4Corrida();
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true]));
    $vend = b4Empleado(['nombre' => 'Vera', 'rol' => 'vendedor', 'capacidades' => ['venta', 'atencion']]);
    b4Encolar(b4Cliente(), 'venta', '2026-12-07 09:00');
    $t = b4HastaTarea($vend);
    expect($t)->not->toBeNull();
    $enCurso = ModoDemo::usar(fn () => (new Espectador)->reconstruccion($t->id));
    expect(collect($enCurso['pasos'])->last()['tipo'])->toBe('en_curso');
    $mientras = CarbonImmutable::parse($t->getRawOriginal('inicio'), 'UTC')->setTimezone(B4_ZONA)->addMinute()->format('Y-m-d\TH:i');
    foreach (range(1, 8) as $_) {
        b4Paso(15);
    }
    expect(ModoDemo::usar(fn () => $t->fresh()->estado))->toBe('completada');

    // Ahora: ya no trabaja en eso. En el momento en que vendía: trabajando con esa tarea.
    $ahora = ModoDemo::usar(fn () => (new Espectador)->general());
    $antes = ModoDemo::usar(fn () => (new Espectador($mientras))->general());
    expect(collect($ahora['empleados'])->firstWhere('id', $vend->id)['estado'])->not->toBe('trabajando')
        ->and($antes['reloj']['en_vivo'])->toBeFalse()->and($antes['reloj']['momento'])->toBe($mientras)
        ->and(collect($antes['empleados'])->firstWhere('id', $vend->id)['estado'])->toBe('trabajando')
        ->and(collect($antes['empleados'])->firstWhere('id', $vend->id)['tarea']['id'])->toBe($t->id);
    // La misma tarea vista en ese momento todavía está en curso; vista ahora, terminada.
    expect(collect(ModoDemo::usar(fn () => (new Espectador($mientras))->reconstruccion($t->id))['pasos'])->last()['tipo'])->toBe('en_curso')
        ->and(collect(ModoDemo::usar(fn () => (new Espectador)->reconstruccion($t->id))['pasos'])->pluck('tipo')->all())->toContain('resultado');
    // Límites: antes del inicio se recorta al inicio; después de «ahora», al instante virtual actual.
    expect(ModoDemo::usar(fn () => (new Espectador('2020-01-01T00:00'))->general())['reloj']['momento'])->toBe('2026-12-07T09:00')
        ->and(ModoDemo::usar(fn () => (new Espectador('2030-01-01T00:00'))->general())['reloj']['en_vivo'])->toBeTrue()
        ->and(ModoDemo::usar(fn () => (new Espectador('2030-01-01T00:00'))->general())['reloj']['momento'])->toBe(b4Ahora());
    // Una tarea que todavía no empezó en el momento elegido no se muestra.
    expect(fn () => ModoDemo::usar(fn () => (new Espectador('2026-12-07T09:00'))->reconstruccion($t->id)))->toThrow(ValidationException::class);
});

test('R10 HTTP: el espectador con permiso; nunca escribe en la demo ni en la base real; no acepta modificaciones; sin permiso o sin simulación no opera', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($admin);
    $n = b4Negocio(30);
    $tarea = ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->first());
    $real = b4HuellaReal();
    $demo = b4HuellaDemo();

    $this->getJson('/panel/simulacion/espectador')->assertOk()->assertJsonStructure(['reloj', 'empleados', 'conteo', 'sectores', 'aviso', 'tipos']);
    $this->getJson('/panel/simulacion/espectador?momento=2026-12-07T10:00')->assertOk()->assertJsonPath('reloj.momento', '2026-12-07T10:00')->assertJsonPath('reloj.en_vivo', false);
    $this->getJson("/panel/simulacion/espectador/empleados/{$n['tec']->id}")->assertOk()->assertJsonPath('empleado.id', $n['tec']->id);
    $this->getJson("/panel/simulacion/espectador/empleados/{$n['vend']->id}")->assertOk()->assertJsonPath('empleado.id', $n['vend']->id);
    $this->getJson("/panel/simulacion/espectador/actividades/{$tarea->id}")->assertOk()->assertJsonPath('tarea.id', $tarea->id);
    $this->getJson("/panel/simulacion/espectador/historial?empleado_id={$n['recep']->id}&tipo=venta")->assertOk();
    $this->getJson('/panel/simulacion/espectador/historial?tipo=borrar')->assertStatus(422);
    $this->getJson('/panel/simulacion/espectador?momento=ayer')->assertStatus(422);
    $this->getJson('/panel/simulacion/informes')->assertOk();
    // Ninguna ruta del espectador acepta cambios.
    $this->postJson('/panel/simulacion/espectador', ['estado' => 'ausente'])->assertStatus(405);
    $this->putJson("/panel/simulacion/espectador/empleados/{$n['tec']->id}", ['nombre' => 'X'])->assertStatus(405);
    $this->deleteJson("/panel/simulacion/espectador/actividades/{$tarea->id}")->assertStatus(405);
    expect(b4HuellaDemo())->toBe($demo)->and(b4HuellaReal())->toBe($real);

    $vendedor = e17Usuario('vendedor');
    $vendedor->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($vendedor)->getJson('/panel/simulacion/espectador')->assertForbidden();
    $admin->forceFill(['preferencias' => ['simulacion' => false]])->save();
    $this->actingAs($admin->fresh())->getJson('/panel/simulacion/espectador')->assertStatus(409);
});

test('R10: con el navegador cerrado el motor sigue y, al volver, el espectador muestra lo que pasó (aislado de la base real)', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $real = b4HuellaReal();
    b4Negocio(2);
    $antes = $this->actingAs($admin)->getJson('/panel/simulacion/espectador')->assertOk()->json();
    // Sin ninguna petición HTTP (navegador cerrado): el motor avanza solo con el reloj virtual.
    foreach (range(1, 30) as $_) {
        b4Paso(15);
    }
    $despues = $this->getJson('/panel/simulacion/espectador')->assertOk()->json();
    $hechas = fn ($g) => collect($g['empleados'])->sum('tareas_hechas');
    expect($despues['reloj']['momento'] > $antes['reloj']['momento'])->toBeTrue()
        ->and($hechas($despues))->toBeGreaterThan($hechas($antes))
        ->and($this->getJson('/panel/simulacion/espectador/historial')->json('total'))->toBe(ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->count()));
    expect(b4HuellaReal())->toBe($real);
});
