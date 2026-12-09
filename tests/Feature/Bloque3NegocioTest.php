<?php

/**
 * Simulador integral — bloque 3: R6 (clientes virtuales), R7 (escenarios combinables) y
 * R8 (intervención manual), integrados con R0–R5.
 *
 * SQLite en memoria (real y demo). El reloj virtual se mueve con tick() (avance normal) y
 * avanzar() (avance manual); el motor como proceso se prueba con el comando real.
 */

use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\SimulacionClienteEspera;
use App\Models\SimulacionClienteHistorial;
use App\Models\SimulacionClienteVirtual;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEmpleadoTarea;
use App\Models\SimulacionEscenario;
use App\Models\SimulacionEvento;
use App\Models\SimulacionIntervencion;
use App\Models\SimulacionJornada;
use App\Models\SimulacionMovimiento;
use App\Models\SimulacionPerfilCliente;
use App\Models\SimulacionPersonal;
use App\Models\SimulacionProgramado;
use App\Models\SimulacionPuntoControl;
use App\Models\SimulacionReclamo;
use App\Models\SimulacionReloj;
use App\Models\User;
use App\Models\Venta;
use App\Support\Actividad\RegistroActividad;
use App\Support\Demo\GeneradorDemo;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Demo\ReinicioDemo;
use App\Support\Ordenes\RegistroOrden;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Clientes\DecisionesCliente;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Corridas\PuntosControl;
use App\Support\Simulacion\Corridas\ResultadosCorrida;
use App\Support\Simulacion\Escenarios\CatalogoEscenarios;
use App\Support\Simulacion\Escenarios\EconomiaSimulada;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Intervenciones\Intervenciones;
use App\Support\Simulacion\Motor\LanzadorMotor;
use App\Support\Simulacion\Motor\PasoSimulacion;
use App\Support\Simulacion\Personal\ComportamientoEmpleados;
use App\Support\Simulacion\Personal\Empleados;
use App\Support\Simulacion\Personal\Personal;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

const B3_ZONA = 'America/Argentina/Buenos_Aires';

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

function b3Horario(string $entrada = '09:00', string $salida = '18:00', array $dias = [1, 2, 3, 4, 5]): array
{
    $h = [];
    foreach (range(1, 7) as $d) {
        $h[(string) $d] = in_array($d, $dias, true) ? ['entrada' => $entrada, 'salida' => $salida] : null;
    }

    return ['dias' => $h, 'descanso' => ['inicio' => null, 'minutos' => 0, 'pago' => false]];
}

function b3Empleado(array $cambios = []): SimulacionEmpleado
{
    return ModoDemo::usar(fn () => Empleados::crear(array_merge([
        'nombre' => 'Ana', 'apellido' => 'Prueba', 'rol' => 'tecnico', 'capacidades' => ['diagnostico', 'cotizacion', 'reparacion', 'control_calidad'],
        'especialidades' => [], 'habilidades' => ['tecnica' => 3, 'atencion' => 3, 'ventas' => 3, 'administracion' => 3, 'calidad' => 3],
        'experiencia_meses' => 36, 'autonomia' => 5, 'productividad' => 100, 'dificultad_maxima' => 5, 'max_ordenes' => 6, 'horario' => b3Horario(),
        'asistencia_pct' => 100, 'puntualidad_pct' => 100, 'permite_extra' => false, 'max_extra_min' => 0, 'objetivos' => [], 'modalidad' => 'mensual',
        'sueldo' => 1040000, 'comisiones' => [], 'bono_presentismo' => 0,
    ], $cambios)));
}

/** Calendario fijo: lunes a viernes 09:00–18:00, sábado 09:00–13:00. 2026-12-07 es lunes. */
function b3Corrida(array $datos = []): SimulacionCorrida
{
    $semana = [];
    foreach (range(1, 5) as $d) {
        $semana[$d] = ['apertura' => '09:00', 'cierre' => '18:00'];
    }

    return ModoDemo::usar(fn () => Corridas::iniciar(Corridas::crear(array_merge([
        'nombre' => 'Negocio', 'inicio' => '2026-12-07T08:00', 'escenario' => 'jornada', 'velocidad' => 1, 'operaciones_por_hora' => 1, 'ritmo' => 'tiempo',
        'fuera_de_horario' => false, 'calendario' => ['semana' => $semana + [6 => ['apertura' => '09:00', 'cierre' => '13:00'], 7 => null], 'feriados' => [], 'especiales' => []],
    ], $datos))));
}

function b3Activar(array $config = []): void
{
    ModoDemo::usar(fn () => Personal::configurar(['activo' => true] + ($config ? ['config' => $config] : [])));
}

/** Un paso del motor después de que el reloj avanzó $minutos (sin clientes nuevos salvo que se pida). */
function b3Paso(int $minutos, bool $llegadas = false): array
{
    return ModoDemo::usar(function () use ($minutos, $llegadas) {
        RelojVirtual::tick($minutos * 60_000);
        if (! $llegadas) {
            SimulacionReloj::query()->update(['credito' => 0]);
        }

        return PasoSimulacion::ejecutar(null);
    });
}

/** Pasos de $minutos hasta que se cumpla la condición (o se agoten los pasos). */
function b3HastaQue(callable $condicion, int $pasos = 80, int $minutos = 30, ?callable $cadaPaso = null): bool
{
    for ($i = 0; $i < $pasos; $i++) {
        b3Paso($minutos);
        if ($cadaPaso) {
            ModoDemo::usar($cadaPaso);
        }
        if (ModoDemo::usar($condicion)) {
            return true;
        }
    }

    return false;
}

function b3Ahora(): CarbonImmutable
{
    return ModoDemo::usar(fn () => RelojVirtual::instante());
}

function b3DatosCliente(array $cambios = []): array
{
    return array_merge([
        'nombre' => 'Carla', 'apellido' => 'Virtual', 'edad' => 34, 'presupuesto' => 100000, 'exigencia' => 3, 'paciencia_min' => 30, 'sensibilidad_precio' => 3,
        'sensibilidad_espera' => 3, 'urgencia' => 3, 'frecuencia_dias' => 30, 'fidelidad' => 50, 'prob_regreso' => 50, 'prob_abandono' => 0,
        'preferencias' => ['interes' => 'ambos', 'medio' => 'cualquiera', 'producto' => 'cualquiera'],
    ], $cambios);
}

function b3Cliente(array $cambios = []): SimulacionClienteVirtual
{
    return ModoDemo::usar(fn () => ClientesVirtuales::crear(b3DatosCliente($cambios)));
}

/** Cliente virtual sin guardar (para las decisiones puras). */
function b3Virtual(array $cambios = []): SimulacionClienteVirtual
{
    $d = b3DatosCliente($cambios);

    return new SimulacionClienteVirtual(array_merge($d, ['satisfaccion' => $cambios['satisfaccion'] ?? 60, 'presupuesto' => number_format((float) $d['presupuesto'], 2, '.', '')]));
}

function b3Encolar(SimulacionClienteVirtual $c, string $tipo, string $hora): SimulacionClienteEspera
{
    return ModoDemo::usar(fn () => ClientesVirtuales::encolar($c->fresh(), $tipo, CarbonImmutable::parse($hora, B3_ZONA)->utc(), SimulacionCorrida::activa()));
}

function b3Intervenir(array $datos, ?User $usuario = null): array
{
    return ModoDemo::usar(fn () => Intervenciones::registrar(array_merge(['cuando' => 'ahora'], $datos), $usuario));
}

/** Orden real recibida en la demo para el cliente de la demo que representa al cliente virtual. */
function b3Orden(SimulacionClienteVirtual $cv, string $plantilla, string $hora = '2026-12-07 09:00', string $estimada = '2026-12-11', ?string $autorizado = null): OrdenReparacion
{
    return ModoDemo::usar(fn () => RelojNegocio::congelar(CarbonImmutable::parse($hora, B3_ZONA), fn () => RegistroActividad::comoSimulacion(function () use ($cv, $plantilla, $hora, $estimada, $autorizado) {
        $cliente = ClientesVirtuales::clienteDemo($cv->fresh());

        return RegistroOrden::crear([
            'cliente_id' => $cliente->id, 'dispositivo_id' => Dispositivo::query()->orderBy('id')->first()->id,
            'tipo_dispositivo' => 'celular', 'color' => 'Negro', 'como_se_dano' => 'Caída', 'estado_encendido' => 'enciende', 'desbloqueo' => 'no_informado',
            'fecha_ingreso' => CarbonImmutable::parse($hora, B3_ZONA)->format('Y-m-d H:i:s'), 'falla_declarada' => 'Falla de prueba',
            'fecha_estimada' => $estimada, 'medio_comunicacion' => 'whatsapp', 'checklist' => [['item' => 'enciende', 'resultado' => 'funciona']],
            'accesorios' => [], 'observaciones_recepcion' => 'Prueba', 'tipos_trabajo' => [GeneradorDemo::tipoTrabajo($plantilla)->id],
        ] + ($autorizado !== null ? ['autorizacion_previa_importe' => $autorizado] : []), User::query()->findOrFail(1_000_005));
    })));
}

/** La base real nunca cambia por la simulación. */
function b3HuellaReal(): array
{
    $real = DB::connection(ModoDemo::conexionReal());
    $h = [];
    foreach (['users', 'usuario_roles', 'clientes', 'cliente_contactos', 'ordenes_reparacion', 'orden_cotizaciones', 'ventas', 'cliente_movimientos', 'inventario_movimientos',
        'caja_movimientos', 'asientos', 'actividades', 'simulacion_clientes_virtuales', 'simulacion_cliente_historial', 'simulacion_reclamos', 'simulacion_escenarios',
        'simulacion_intervenciones', 'simulacion_movimientos', 'simulacion_perfiles_cliente', 'simulacion_clientes_espera'] as $t) {
        $h[$t] = $real->getSchemaBuilder()->hasTable($t) ? $real->table($t)->count() : null;
    }
    $h['stock'] = $real->table('articulos_inventario')->orderBy('id')->pluck('stock', 'id')->all();

    return $h;
}

// ================================================================== R6 — clientes virtuales

test('R6: crear y editar clientes; perfiles configurables con validación; generación desde un perfil reproducible por semilla', function () {
    b3Corrida();
    $real = b3HuellaReal();
    ModoDemo::usar(function () {
        $perfiles = ClientesVirtuales::perfiles();
        expect($perfiles)->toHaveCount(5)->and(collect($perfiles)->pluck('clave')->all())->toBe(['precio', 'urgente', 'fiel', 'exigente', 'ajustado']);

        $c = ClientesVirtuales::crear(b3DatosCliente(['nombre' => 'Marta', 'presupuesto' => 45000, 'paciencia_min' => 12,
            'preferencias' => ['interes' => 'compra', 'medio' => 'efectivo', 'producto' => 'accesorios']]));
        expect($c->codigo)->toMatch('/^V-\d{5}$/')->and($c->origen)->toBe('manual')->and((string) $c->presupuesto)->toBe('45000.00')
            ->and($c->preferencia('medio'))->toBe('efectivo')->and($c->satisfaccion)->toBe(60);
        $c2 = ClientesVirtuales::actualizar($c, b3DatosCliente(['nombre' => 'Marta', 'presupuesto' => 90000, 'paciencia_min' => 50]));
        expect((string) $c2->presupuesto)->toBe('90000.00')->and($c2->paciencia_min)->toBe(50)->and($c2->codigo)->toBe($c->codigo)
            ->and(fn () => ClientesVirtuales::crear(b3DatosCliente(['presupuesto' => 10])))->toThrow(ValidationException::class)
            ->and(fn () => ClientesVirtuales::crear(b3DatosCliente(['exigencia' => 9])))->toThrow(ValidationException::class)
            ->and(fn () => ClientesVirtuales::crear(b3DatosCliente(['preferencias' => ['medio' => 'cheque']])))->toThrow(ValidationException::class);

        // Perfiles: se editan los rangos; mínimo mayor que máximo se rechaza; hace falta algún peso.
        $lista = collect($perfiles)->map(fn ($p) => ['id' => $p->id, 'nombre' => $p->nombre, 'descripcion' => $p->descripcion, 'peso' => $p->peso, 'activo' => $p->activo,
            'rasgos' => $p->rasgos])->all();
        $lista[0]['rasgos']['presupuesto'] = [200000, 300000];
        expect(ClientesVirtuales::guardarPerfiles($lista))->toBe(5);
        $malo = $lista;
        $malo[1]['rasgos']['paciencia_min'] = [50, 10];
        $sinPeso = array_map(fn ($p) => array_merge($p, ['peso' => 0]), $lista);
        expect(fn () => ClientesVirtuales::guardarPerfiles($malo))->toThrow(ValidationException::class, 'mínimo')
            ->and(fn () => ClientesVirtuales::guardarPerfiles($sinPeso))->toThrow(ValidationException::class, 'peso');

        // Generación: dentro de los rangos del perfil y reproducible con la misma semilla (identidad propia).
        $p = SimulacionPerfilCliente::query()->findOrFail($lista[0]['id']);
        $g1 = ClientesVirtuales::generar($p, new GeneradorDemo(7), null);
        $g2 = ClientesVirtuales::generar($p, new GeneradorDemo(7), null);
        expect((float) $g1->presupuesto)->toBeGreaterThanOrEqual(200000)->toBeLessThanOrEqual(300000)
            ->and([$g1->nombre, $g1->apellido, (string) $g1->presupuesto, $g1->paciencia_min, $g1->urgencia])
            ->toBe([$g2->nombre, $g2->apellido, (string) $g2->presupuesto, $g2->paciencia_min, $g2->urgencia])
            ->and($g1->codigo)->not->toBe($g2->codigo)->and($g1->origen)->toBe('generado');
    });
    expect(b3HuellaReal())->toBe($real);
});

test('R6: decisiones del cliente: presupuesto, paciencia, preferencias, cotización, compra, pago, satisfacción, quejas, regreso y abandono', function () {
    $f = CatalogoEscenarios::NEUTROS;
    $rico = b3Virtual(['presupuesto' => 200000, 'sensibilidad_precio' => 2]);
    $ajustado = b3Virtual(['presupuesto' => 10000, 'sensibilidad_precio' => 5, 'urgencia' => 1]);
    expect(DecisionesCliente::probabilidadCotizacion($rico, 30000, $f, 3))->toBeGreaterThan(85)
        ->and(DecisionesCliente::probabilidadCotizacion($ajustado, 30000, $f, 3))->toBeLessThan(10);

    // El poder adquisitivo achica el presupuesto y la aceptación.
    $caida = CatalogoEscenarios::combinar([CatalogoEscenarios::efecto('poder_adquisitivo', 5)]);
    expect(DecisionesCliente::presupuesto($rico, $caida))->toBeLessThan(DecisionesCliente::presupuesto($rico, $f))
        ->and(DecisionesCliente::probabilidadCotizacion($rico, 150000, $caida, 3))->toBeLessThan(DecisionesCliente::probabilidadCotizacion($rico, 150000, $f, 3));

    // Rechaza lo que le resulta caro; si es sensible al precio recibe una alternativa (una sola vez).
    $sensible = b3Virtual(['presupuesto' => 25000, 'sensibilidad_precio' => 5, 'urgencia' => 1, 'fidelidad' => 0, 'satisfaccion' => 30]);
    $rechazos = collect(range(1, 20))->map(fn ($s) => DecisionesCliente::decidirCotizacion($sensible, 30000, $f, 1, false, new GeneradorDemo($s)))->reject(fn ($d) => $d['acepta']);
    expect($rechazos)->not->toBeEmpty()->and($rechazos->every(fn ($d) => $d['alternativa'] && $d['ratio'] === 1.2))->toBeTrue()
        ->and(collect(range(1, 20))->contains(fn ($s) => DecisionesCliente::decidirCotizacion($sensible, 30000, $f, 1, true, new GeneradorDemo($s))['alternativa']))->toBeFalse();

    // Paciencia: menos si es sensible a la espera; más si es fiel.
    expect(DecisionesCliente::paciencia(b3Virtual(['sensibilidad_espera' => 5])))->toBeLessThan(DecisionesCliente::paciencia(b3Virtual(['sensibilidad_espera' => 1])))
        ->and(DecisionesCliente::paciencia(b3Virtual(['fidelidad' => 100])))->toBeGreaterThan(DecisionesCliente::paciencia(b3Virtual(['fidelidad' => 0])));

    // Preferencias y presupuesto: elige lo que busca y le alcanza; nada si no le alcanza.
    $opciones = [['tipo' => 'articulo', 'id' => 1, 'precio' => 5000.0, 'nombre' => 'Funda'], ['tipo' => 'articulo', 'id' => 2, 'precio' => 80000.0, 'nombre' => 'Módulo'],
        ['tipo' => 'equipo', 'id' => 3, 'precio' => 9000.0, 'nombre' => 'Equipo']];
    expect(array_column(DecisionesCliente::elegirProductos(b3Virtual(['presupuesto' => 10000, 'preferencias' => ['producto' => 'accesorios']]), $opciones, $f, new GeneradorDemo(3)), 'id'))
        ->toBe([1])
        ->and(array_column(DecisionesCliente::elegirProductos(b3Virtual(['presupuesto' => 10000, 'preferencias' => ['producto' => 'equipos']]), $opciones, $f, new GeneradorDemo(3)), 'id'))
        ->toBe([3])
        ->and(DecisionesCliente::elegirProductos(b3Virtual(['presupuesto' => 1000]), $opciones, $f, new GeneradorDemo(3)))->toBe([]);

    // Pago: con falla de Internet solo efectivo; con presupuesto justo deja saldo más seguido.
    $internet = CatalogoEscenarios::combinar([CatalogoEscenarios::efecto('falla_internet', 3)]);
    $tarjeta = b3Virtual(['preferencias' => ['medio' => 'tarjeta']]);
    expect(DecisionesCliente::medioPago($tarjeta, $internet, new GeneradorDemo(1)))->toBe(['efectivo', true])
        ->and(DecisionesCliente::medioPago($tarjeta, $f, new GeneradorDemo(1)))->toBe(['tarjeta', false]);
    $caja = CatalogoEscenarios::combinar([CatalogoEscenarios::efecto('problemas_caja', 5)]);
    $deja = fn (array $ff, float $importe) => collect(range(1, 40))->reject(fn ($s) => DecisionesCliente::pagaTodo(b3Virtual(['fidelidad' => 50, 'presupuesto' => 50000]), $importe, $ff, new GeneradorDemo($s)))->count();
    expect($deja($caja, 80000))->toBeGreaterThan($deja($f, 10000));

    // Satisfacción: espera corta suma, larga resta; demora, errores y precio restan.
    $c = b3Virtual(['paciencia_min' => 30, 'exigencia' => 5]);
    expect(DecisionesCliente::porEspera($c, 2))->toBeGreaterThan(0)->and(DecisionesCliente::porEspera($c, 60))->toBeLessThan(0)
        ->and(DecisionesCliente::porEntrega($c, ['demora_dias' => 0, 'errores' => 0, 'defecto' => false, 'ratio_precio' => 0.5, 'atencion' => 4, 'reparada' => true]))->toBeGreaterThan(0)
        ->and(DecisionesCliente::porEntrega($c, ['demora_dias' => 3, 'errores' => 2, 'defecto' => false, 'ratio_precio' => 1.5, 'atencion' => 2, 'reparada' => true]))->toBeLessThan(-20);

    // Quejas: solo con satisfacción baja, más con «aumento de reclamos».
    $molesto = b3Virtual(['satisfaccion' => 20, 'exigencia' => 4]);
    $reclamos = CatalogoEscenarios::combinar([CatalogoEscenarios::efecto('aumento_reclamos', 3)]);
    expect(DecisionesCliente::probabilidadQueja(b3Virtual(['satisfaccion' => 80]), $f))->toBe(0)
        ->and(DecisionesCliente::probabilidadQueja($molesto, $reclamos))->toBeGreaterThan(DecisionesCliente::probabilidadQueja($molesto, $f));

    // Abandono del negocio y regreso según satisfacción y fidelidad.
    $perdidos = fn (array $c) => collect(range(1, 30))->filter(fn ($s) => DecisionesCliente::abandonaNegocio(b3Virtual($c), new GeneradorDemo($s)))->count();
    $vuelven = fn (array $c) => collect(range(1, 40))->filter(fn ($s) => DecisionesCliente::regreso(b3Virtual($c), $f, new GeneradorDemo($s)) !== null)->count();
    expect($perdidos(['satisfaccion' => 10, 'fidelidad' => 0]))->toBeGreaterThan(15)->and($perdidos(['satisfaccion' => 80]))->toBe(0)
        ->and($vuelven(['satisfaccion' => 95, 'fidelidad' => 90, 'prob_regreso' => 90]))->toBeGreaterThan($vuelven(['satisfaccion' => 20, 'fidelidad' => 10, 'prob_regreso' => 30]));

    // Dejar el equipo: con urgencia y el taller saturado, a veces se va; sin urgencia lo deja.
    $noDeja = fn (array $c) => collect(range(1, 30))->reject(fn ($s) => DecisionesCliente::dejaEquipo(b3Virtual($c), 8, new GeneradorDemo($s))['deja'])->count();
    expect($noDeja(['urgencia' => 5]))->toBeGreaterThan(5)->and($noDeja(['urgencia' => 2]))->toBe(0);
});

test('R6: llegan clientes virtuales con su paciencia; el que no es atendido a tiempo se va y su satisfacción baja', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00', 'operaciones_por_hora' => 60, 'escenario' => 'mostrador']);
    b3Activar();
    ModoDemo::usar(fn () => Escenarios::crear(['nombre' => 'Feria', 'condiciones' => [['tipo' => 'local_lleno', 'intensidad' => 4]], 'prioridad' => 10, 'activo' => true]));
    b3Paso(30, true);
    ModoDemo::usar(function () {
        $esperas = SimulacionClienteEspera::query()->get();
        expect($esperas->count())->toBeGreaterThanOrEqual(4) // 4 instantes × (0,7 × 2) clientes
            ->and($esperas->every(fn ($e) => $e->cliente_virtual_id !== null && $e->paciencia_min >= 3))->toBeTrue()
            ->and(SimulacionClienteVirtual::query()->where('origen', 'generado')->count())->toBe($esperas->count())
            ->and(SimulacionClienteHistorial::query()->where('tipo', 'visita')->count())->toBe($esperas->count());
    });

    // Sin nadie que atienda: el impaciente se va a los pocos minutos; el paciente sigue esperando.
    $impaciente = b3Cliente(['nombre' => 'Apurado', 'paciencia_min' => 3, 'sensibilidad_espera' => 5]);
    $paciente = b3Cliente(['nombre' => 'Tranquilo', 'paciencia_min' => 200, 'sensibilidad_espera' => 1]);
    b3Encolar($impaciente, 'venta', '2026-12-07 09:30');
    b3Encolar($paciente, 'venta', '2026-12-07 09:30');
    b3Paso(10);
    ModoDemo::usar(function () use ($impaciente, $paciente) {
        $i = $impaciente->fresh();
        expect(SimulacionClienteEspera::query()->where('cliente_virtual_id', $i->id)->value('estado'))->toBe('abandono')
            ->and($i->abandonos)->toBe(1)->and($i->satisfaccion)->toBeLessThan(60)->and($i->estado)->not->toBe('en_local')
            ->and(SimulacionClienteHistorial::query()->where('cliente_virtual_id', $i->id)->where('tipo', 'abandono')->exists())->toBeTrue()
            ->and(SimulacionClienteEspera::query()->where('cliente_virtual_id', $paciente->id)->value('estado'))->toBe('esperando')
            ->and(SimulacionEvento::query()->where('codigo', 'cliente.abandono')->exists())->toBeTrue();
    });
});

test('R6/integración: un empleado atiende al cliente virtual que deja su equipo: orden real en la demo, historial y contadores', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    b3Empleado(['nombre' => 'Rocío', 'rol' => 'recepcion', 'capacidades' => ['recepcion']]);
    $c = b3Cliente(['nombre' => 'Julia', 'apellido' => 'Paz', 'urgencia' => 2]);
    $real = b3HuellaReal();
    b3Encolar($c, 'recepcion', '2026-12-07 09:00');
    b3Paso(1);
    b3Paso(40);
    ModoDemo::usar(function () use ($c) {
        $c = $c->fresh();
        $orden = OrdenReparacion::query()->latest('id')->firstOrFail();
        expect($c->cliente_id)->not->toBeNull()->and($orden->cliente_id)->toBe($c->cliente_id)
            ->and(Cliente::query()->find($c->cliente_id)->nombre)->toBe('Julia')
            ->and($c->reparaciones)->toBe(1)->and($c->visitas)->toBe(1)->and($c->estado)->toBe('activo')
            ->and(SimulacionClienteHistorial::query()->where('cliente_virtual_id', $c->id)->pluck('tipo')->all())->toContain('visita', 'reparacion')
            ->and(ClientesVirtuales::deOrden($orden)->id)->toBe($c->id)
            ->and(SimulacionEmpleadoTarea::query()->where('tipo', 'recepcion')->value('datos')['cliente_virtual'])->toBe($c->codigo);
    });
    expect(b3HuellaReal())->toBe($real);
});

test('R6/R7: venta a un cliente virtual dentro de su presupuesto, con la promoción vigente y su medio de pago; sin presupuesto no compra', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    b3Empleado(['nombre' => 'Vera', 'rol' => 'vendedor', 'capacidades' => ['venta'], 'habilidades' => ['ventas' => 5, 'atencion' => 4]]);
    ModoDemo::usar(fn () => Escenarios::crear(['nombre' => 'Promo', 'condiciones' => [['tipo' => 'promociones', 'intensidad' => 2, 'valor' => 10]], 'prioridad' => 10, 'activo' => true]));
    $rico = b3Cliente(['nombre' => 'Rico', 'presupuesto' => 500000, 'fidelidad' => 100, 'preferencias' => ['interes' => 'compra', 'medio' => 'transferencia', 'producto' => 'accesorios']]);
    $pobre = b3Cliente(['nombre' => 'Justo', 'presupuesto' => 1000]);
    ModoDemo::usar(fn () => SimulacionClienteVirtual::query()->whereKey($rico->id)->update(['satisfaccion' => 100]));
    b3Encolar($rico, 'venta', '2026-12-07 09:00');
    b3Encolar($pobre, 'venta', '2026-12-07 09:01');
    foreach ([2, 20, 1, 20] as $m) {
        b3Paso($m);
    }
    ModoDemo::usar(function () use ($rico, $pobre) {
        $rico = $rico->fresh();
        $venta = Venta::query()->where('cliente_id', $rico->cliente_id)->firstOrFail();
        $subtotal = (float) $venta->getRawOriginal('subtotal');
        expect($rico->compras)->toBe(1)->and((float) $rico->gasto_total)->toBe((float) $venta->getRawOriginal('total'))
            ->and((float) $venta->getRawOriginal('descuento'))->toBe(round($subtotal * 0.10, 2))
            ->and($venta->descuento_motivo)->toContain('Promoción')
            ->and(SimulacionEvento::query()->where('codigo', 'venta.pago')->value('accion'))->toContain('ransferencia')
            ->and(SimulacionClienteHistorial::query()->where('cliente_virtual_id', $rico->id)->pluck('tipo')->all())->toContain('compra', 'pago')
            // Sin presupuesto: no hay venta a su nombre y queda como consulta sin compra.
            ->and($pobre->fresh()->compras)->toBe(0)->and($pobre->fresh()->cliente_id)->toBeNull()
            ->and(SimulacionClienteHistorial::query()->where('cliente_virtual_id', $pobre->id)->where('tipo', 'sin_compra')->exists())->toBeTrue()
            ->and(Venta::query()->count())->toBe(1);
    });
});

test('R6/R7 integración: la respuesta a la cotización depende del cliente: acepta, rechaza o recibe una alternativa más económica; los precios siguen los escenarios', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    b3Empleado(['nombre' => 'Tito', 'capacidades' => ['diagnostico', 'cotizacion', 'reparacion']]);
    // S7: en MobilPro el rol Técnico no crea cotizaciones: la prepara recepción.
    b3Empleado(['nombre' => 'Rosa', 'rol' => 'recepcion', 'capacidades' => ['atencion', 'cotizacion']]);
    ModoDemo::usar(fn () => Escenarios::crear(['nombre' => 'Proveedores', 'condiciones' => [['tipo' => 'precios_proveedores', 'intensidad' => 2]], 'prioridad' => 10, 'activo' => true]));
    $acepta = b3Cliente(['nombre' => 'Acepta', 'presupuesto' => 5000000, 'urgencia' => 5]);
    $rechaza = b3Cliente(['nombre' => 'Rechaza', 'presupuesto' => 1000, 'sensibilidad_precio' => 5, 'urgencia' => 1, 'fidelidad' => 0]);
    $alterna = b3Cliente(['nombre' => 'Alterna', 'presupuesto' => 5000000, 'sensibilidad_precio' => 5, 'urgencia' => 1, 'fidelidad' => 0]);
    $oa = b3Orden($acepta, 'Cambio de módulo / pantalla');
    $or = b3Orden($rechaza, 'Cambio de módulo / pantalla');
    $ox = b3Orden($alterna, 'Cambio de módulo / pantalla');
    $ajustado = false;
    $listo = b3HastaQue(
        fn () => SimulacionClienteHistorial::query()->where('cliente_virtual_id', $alterna->id)->where('tipo', 'alternativa')->exists()
            && $acepta->fresh()->cotizaciones_aceptadas === 1 && $rechaza->fresh()->cotizaciones_rechazadas === 1,
        90, 30,
        function () use ($ox, $alterna, &$ajustado) {
            // Cuando sale su cotización, su presupuesto queda un 20 % por debajo del total (le resulta caro).
            $c = OrdenCotizacion::query()->where('orden_id', $ox->id)->first();
            if (! $ajustado && $c !== null) {
                SimulacionClienteVirtual::query()->whereKey($alterna->id)->update(['presupuesto' => round((float) $c->getRawOriginal('total') / 1.25, 2)]);
                $ajustado = true;
            }
        });
    expect($listo)->toBeTrue();
    ModoDemo::usar(function () use ($oa, $or, $ox, $acepta, $rechaza, $alterna) {
        expect($oa->fresh()->estado)->not->toBe('sin_reparacion')
            ->and(SimulacionClienteHistorial::query()->where('cliente_virtual_id', $acepta->id)->where('tipo', 'cotizacion_aceptada')->exists())->toBeTrue()
            ->and($or->fresh()->estado)->toBe('sin_reparacion')
            ->and(SimulacionClienteHistorial::query()->where('cliente_virtual_id', $rechaza->id)->where('tipo', 'cotizacion_rechazada')->exists())->toBeTrue()
            ->and($alterna->fresh()->cotizaciones_rechazadas)->toBe(1);
        $cot = OrdenCotizacion::query()->where('orden_id', $ox->id)->orderBy('id')->get();
        expect($cot)->toHaveCount(2)->and($cot[0]->estado)->toBe('rechazada')
            ->and((float) $cot[1]->getRawOriginal('descuento'))->toBeGreaterThan(0)
            ->and((float) $cot[1]->getRawOriginal('total'))->toBeLessThan((float) $cot[0]->getRawOriginal('total'))
            ->and($ox->fresh()->estado)->toBe('esperando_aprobacion');
        // Precio del repuesto cotizado: el del módulo × 1,10 (proveedores +5 % por nivel).
        $linea = DB::connection(ModoDemo::CONEXION)->table('orden_cotizacion_detalles')->where('cotizacion_id', $cot[0]->id)->where('tipo', 'repuesto')->first();
        expect((float) $linea->precio_unitario)->toBe(22000.0);
    });
});

test('R6 integración: retiro con demora y error, pago; el defecto que pasó el control vuelve como garantía y se reingresa sin cargo', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    b3Empleado(['nombre' => 'Tito', 'capacidades' => ['diagnostico', 'cotizacion', 'reparacion']]);
    b3Empleado(['nombre' => 'Clara', 'capacidades' => ['control_calidad']]);
    b3Empleado(['nombre' => 'Rosa', 'rol' => 'recepcion', 'capacidades' => ['entrega', 'atencion', 'recepcion']]);
    $cv = b3Cliente(['nombre' => 'Exigente', 'exigencia' => 5, 'urgencia' => 4]);
    $orden = b3Orden($cv, 'Cambio de batería', '2026-12-07 09:00', '2026-12-07', '50000');

    expect(b3HastaQue(fn () => $orden->fresh()->estado === 'listo_para_retirar', 60))->toBeTrue();
    // El control aprobó pero el defecto pasó (lo fijamos para la prueba: el cálculo del control es aleatorio).
    ModoDemo::usar(function () use ($orden) {
        $t = SimulacionEmpleadoTarea::query()->where('sujeto_type', 'orden')->where('sujeto_id', $orden->id)->where('tipo', 'control_calidad')->latest('id')->firstOrFail();
        $t->fill(['datos' => array_merge($t->datos, ['defecto_no_detectado' => true])])->save();
    });
    expect(b3HastaQue(fn () => $orden->fresh()->estado === 'entregado', 80))->toBeTrue();
    ModoDemo::usar(function () use ($cv, $orden) {
        $retiro = SimulacionClienteHistorial::query()->where('cliente_virtual_id', $cv->id)->where('tipo', 'retiro')->firstOrFail();
        $programado = SimulacionProgramado::query()->where('tipo', 'cliente_reclamo')->firstOrFail();
        expect($retiro->satisfaccion_delta)->toBeLessThan(0) // llegó tarde contra la fecha prometida y es exigente
            ->and($retiro->datos['demora_dias'])->toBeGreaterThan(0)
            ->and($programado->datos['tipo'])->toBe('garantia')->and($programado->datos['orden_id'])->toBe($orden->id)
            ->and(SimulacionProgramado::query()->where('tipo', 'garantia_vence')->where('estado', 'pendiente')->exists())->toBeTrue();
        // Para no simular días enteros: el cliente vuelve dentro de media hora (en horario).
        $programado->fill(['fecha' => RelojVirtual::instante()->addMinutes(30)])->save();
    });
    expect(b3HastaQue(fn () => SimulacionReclamo::query()->where('estado', 'resuelto')->exists(), 40))->toBeTrue();
    ModoDemo::usar(function () use ($cv, $orden) {
        $r = SimulacionReclamo::query()->firstOrFail();
        $nueva = OrdenReparacion::query()->findOrFail($r->orden_garantia_id);
        expect($r->tipo)->toBe('garantia')->and($r->orden_id)->toBe($orden->id)
            ->and($nueva->cliente_id)->toBe($orden->cliente_id)->and((float) $nueva->getRawOriginal('autorizacion_previa_importe'))->toBe(0.0)
            ->and($nueva->falla_declarada)->toContain('Garantía de '.$orden->numero)
            ->and($cv->fresh()->garantias)->toBe(1)
            ->and(SimulacionClienteHistorial::query()->where('cliente_virtual_id', $cv->id)->pluck('tipo')->all())->toContain('garantia', 'reclamo_resuelto')
            ->and(SimulacionEvento::query()->where('codigo', 'garantia.reingreso')->exists())->toBeTrue();
    });
});

test('R6: la experiencia cambia satisfacción y fidelidad; el cliente vuelve cuando le toca y conserva su identidad', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    $c = b3Cliente(['nombre' => 'Fiel', 'fidelidad' => 50, 'paciencia_min' => 60]);
    ModoDemo::usar(function () use ($c) {
        $t = RelojVirtual::instante();
        ClientesVirtuales::experiencia($c->fresh(), 12, 'compra', 'Buena atención', $t);
        expect($c->fresh()->satisfaccion)->toBe(72)->and($c->fresh()->fidelidad)->toBe(54);
        ClientesVirtuales::experiencia($c->fresh(), -30, 'reclamo', 'Mala atención', $t);
        expect($c->fresh()->satisfaccion)->toBe(42)->and($c->fresh()->fidelidad)->toBe(44);
        $c->fresh()->fill(['estado' => 'activo', 'proxima_visita' => CarbonImmutable::parse('2026-12-07 10:00', B3_ZONA)->utc()])->save();
    });
    b3Paso(70);
    ModoDemo::usar(function () use ($c) {
        $v = $c->fresh();
        expect($v->codigo)->toBe($c->codigo)->and($v->regresos)->toBe(1)->and($v->visitas)->toBe(1)->and($v->estado)->toBe('en_local')
            ->and(SimulacionClienteEspera::query()->where('cliente_virtual_id', $v->id)->where('estado', 'esperando')->exists())->toBeTrue()
            ->and(SimulacionClienteHistorial::query()->where('cliente_virtual_id', $v->id)->where('tipo', 'regreso')->exists())->toBeTrue();
    });
});

// ================================================================== R7 — escenarios

test('R7: crear, editar, activar, desactivar y programar escenarios; validación; inicio y fin con el reloj virtual', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    ModoDemo::usar(function () {
        $t = RelojVirtual::instante();
        $e = Escenarios::crear(['nombre' => 'Lluvia', 'condiciones' => [['tipo' => 'local_tranquilo', 'intensidad' => 3]], 'prioridad' => 20]);
        expect($e->activo)->toBeFalse()->and(Escenarios::factores($t)['llegadas'])->toBe(1.0);
        Escenarios::cambiarEstado($e, true);
        expect(Escenarios::factores($t)['llegadas'])->toEqualWithDelta(0.7, 0.0001);
        $e = Escenarios::actualizar($e->fresh(), ['nombre' => 'Lluvia fuerte', 'condiciones' => [['tipo' => 'local_tranquilo', 'intensidad' => 5]], 'prioridad' => 20,
            'duracion_min' => 120]);
        $m = Escenarios::paraMostrar($e);
        expect($m['estado'])->toBe('vigente')->and($m['fin'])->toBe('2026-12-07T11:00')->and(Escenarios::factores($t)['llegadas'])->toEqualWithDelta(0.5, 0.0001);
        Escenarios::cambiarEstado($e->fresh(), false);
        expect(Escenarios::factores($t)['llegadas'])->toBe(1.0);

        $errores = function (array $datos) {
            try {
                Escenarios::crear(array_merge(['nombre' => 'X', 'condiciones' => [['tipo' => 'local_lleno', 'intensidad' => 2]], 'prioridad' => 1], $datos));
            } catch (ValidationException $ex) {
                return array_keys($ex->errors());
            }

            return [];
        };
        expect($errores(['inicio' => '2026-12-07T12:00', 'fin' => '2026-12-07T11:00']))->toContain('fin')
            ->and($errores(['fin' => '2026-12-07T12:00', 'duracion_min' => 30]))->toContain('duracion_min')
            ->and($errores(['condiciones' => [['tipo' => 'cambio_preferencias', 'intensidad' => 2]]]))->toContain('condiciones.0.opcion')
            ->and($errores(['condiciones' => []]))->toContain('condiciones')
            ->and($errores(['condiciones' => [['tipo' => 'local_lleno', 'intensidad' => 9]]]))->toContain('condiciones.0.intensidad');

        $p = Escenarios::crear(['nombre' => 'Temporada', 'condiciones' => [['tipo' => 'temporada_alta', 'intensidad' => 2]], 'prioridad' => 30,
            'inicio' => '2026-12-07T10:00', 'fin' => '2026-12-07T12:00', 'activo' => true]);
        expect(Escenarios::paraMostrar($p)['estado'])->toBe('programado')->and(Escenarios::factores($t)['llegadas'])->toBe(1.0);
    });
    $inicio = fn () => SimulacionEvento::query()->where('codigo', 'escenario.inicio')->where('accion', 'like', '%Temporada%')->count();
    $fin = fn () => SimulacionEvento::query()->where('codigo', 'escenario.fin')->where('accion', 'like', '%Temporada%')->count();
    b3Paso(70); // 10:10
    ModoDemo::usar(fn () => expect($inicio())->toBe(1)->and($fin())->toBe(0)->and(Escenarios::factores(RelojVirtual::instante())['llegadas'])->toEqualWithDelta(1.2, 0.0001));
    b3Paso(120); // 12:10
    b3Paso(30);
    ModoDemo::usar(fn () => expect($inicio())->toBe(1)->and($fin())->toBe(1)->and(Escenarios::factores(RelojVirtual::instante())['llegadas'])->toBe(1.0));
});

test('R7: combinar escenarios: los factores se combinan con topes y, ante condiciones incompatibles, prevalece la de mayor prioridad', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    ModoDemo::usar(function () {
        Escenarios::crear(['nombre' => 'Tranquilo', 'condiciones' => [['tipo' => 'local_tranquilo', 'intensidad' => 2]], 'prioridad' => 10, 'activo' => true]);
        Escenarios::crear(['nombre' => 'Feria', 'condiciones' => [['tipo' => 'local_lleno', 'intensidad' => 4], ['tipo' => 'tipo_cambio', 'intensidad' => 2]], 'prioridad' => 50, 'activo' => true]);
        Escenarios::crear(['nombre' => 'Proveedores', 'condiciones' => [['tipo' => 'precios_proveedores', 'intensidad' => 1]], 'prioridad' => 5, 'activo' => true]);
        $est = Escenarios::estado(RelojVirtual::instante());
        expect($est['factores']['llegadas'])->toEqualWithDelta(2.0, 0.0001)
            ->and($est['factores']['precio_repuesto'])->toEqualWithDelta(1.14 * 1.05, 0.0001)
            ->and($est['factores']['tipo_cambio'])->toEqualWithDelta(1.14, 0.0001)
            ->and($est['conflictos'])->toHaveCount(1)
            ->and($est['conflictos'][0]['eje'])->toBe('afluencia')
            ->and($est['conflictos'][0]['prevalece']['escenario'])->toBe('Feria')
            ->and($est['conflictos'][0]['descartadas'][0]['escenario'])->toBe('Tranquilo')
            ->and(collect($est['condiciones'])->pluck('tipo')->sort()->values()->all())->toBe(['local_lleno', 'precios_proveedores', 'tipo_cambio'])
            ->and($est['resumen'])->not->toBeEmpty();

        // A igual prioridad, el más reciente.
        Escenarios::crear(['nombre' => 'Calma', 'condiciones' => [['tipo' => 'local_tranquilo', 'intensidad' => 1]], 'prioridad' => 50, 'activo' => true]);
        $est = Escenarios::estado(RelojVirtual::instante());
        expect($est['conflictos'][0]['prevalece']['escenario'])->toBe('Calma')->and($est['conflictos'][0]['motivo'])->toContain('más reciente')
            ->and($est['factores']['llegadas'])->toEqualWithDelta(0.9, 0.0001);
    });
    // Topes: ninguna combinación da valores absurdos.
    $f = CatalogoEscenarios::combinar(array_map(fn ($t) => CatalogoEscenarios::efecto($t, 5), ['local_lleno', 'aumento_demanda', 'temporada_alta', 'promociones', 'falta_repuestos',
        'retraso_proveedores', 'liquidez', 'retraso_proveedores']));
    expect($f['llegadas'])->toBe(5.0)->and($f['sin_repuesto_pct'])->toBe(75)->and($f['dias_proveedor'])->toBeLessThanOrEqual(30);
});

test('R7: efectos reales: demanda, caída del sistema, demoras del taller, proveedores, abastecimiento, costos y gastos (sin tocar la contabilidad real)', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00', 'escenario' => 'mostrador']);
    $real = b3HuellaReal();
    // Demanda: con «local lleno» llegan más clientes en los mismos instantes (misma semilla).
    $llegadas = function (bool $lleno) {
        $demo = DB::connection(ModoDemo::CONEXION);

        return ModoDemo::usar(function () use ($demo, $lleno) {
            $demo->beginTransaction();
            try {
                if ($lleno) {
                    Escenarios::crear(['nombre' => 'Lleno', 'condiciones' => [['tipo' => 'local_lleno', 'intensidad' => 5]], 'prioridad' => 10, 'activo' => true]);
                }
                SimulacionReloj::query()->update(['credito' => 4]);
                $c = SimulacionCorrida::activa();
                $t = RelojVirtual::instante();
                ClientesVirtuales::llegadas($t, $t->addHour(), $c, RelojVirtual::calendario($c), new GeneradorDemo(5), SimulacionReloj::actual());

                return SimulacionClienteEspera::query()->count();
            } finally {
                $demo->rollBack();
                Escenarios::olvidar();
            }
        });
    };
    expect($llegadas(true))->toBeGreaterThan($llegadas(false));

    // Caída del sistema: nadie empieza tareas aunque haya clientes; al terminar, se retoma.
    b3Activar();
    b3Empleado(['nombre' => 'Rocío', 'rol' => 'recepcion', 'capacidades' => ['recepcion']]);
    $cv = b3Cliente(['paciencia_min' => 240, 'sensibilidad_espera' => 1]);
    b3Encolar($cv, 'recepcion', '2026-12-07 09:00');
    $caida = ModoDemo::usar(fn () => Escenarios::crear(['nombre' => 'Caída', 'condiciones' => [['tipo' => 'caida_sistema', 'intensidad' => 3]], 'prioridad' => 90, 'activo' => true]));
    b3Paso(2);
    expect(ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->count()))->toBe(0);
    ModoDemo::usar(fn () => Escenarios::cambiarEstado($caida->fresh(), false));
    b3Paso(2);
    expect(ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->where('tipo', 'recepcion')->count()))->toBe(1);

    ModoDemo::usar(function () {
        $t = RelojVirtual::instante();
        // Demoras en reparaciones: la misma reparación tarda más.
        $e = SimulacionEmpleado::query()->firstOrFail();
        $rep = ['tipo' => 'reparacion', 'clave' => 'orden:1', 'dificultad' => 3, 'plantilla' => 'Cambio de batería'];
        $antes = ComportamientoEmpleados::minutos($e, $rep, 0, new GeneradorDemo(42), $t);
        $demora = Escenarios::crear(['nombre' => 'Demoras', 'condiciones' => [['tipo' => 'demoras_reparacion', 'intensidad' => 5]], 'prioridad' => 10, 'activo' => true]);
        expect(ComportamientoEmpleados::minutos($e, $rep, 0, new GeneradorDemo(42), $t))->toBeGreaterThanOrEqual((int) floor($antes * 1.55));
        Escenarios::cambiarEstado($demora->fresh(), false);

        // Costo de reposición: costo de proveedor (USDT) × dólar de la simulación × tipo de cambio del escenario.
        $a = ArticuloInventario::query()->orderBy('id')->firstOrFail();
        DB::connection(ModoDemo::CONEXION)->table('articulo_proveedor')->insert(['articulo_inventario_id' => $a->id, 'proveedor_id' => Proveedor::query()->value('id'),
            'coste_usdt' => 10, 'preferido' => true, 'created_at' => now(), 'updated_at' => now()]);
        expect(EconomiaSimulada::costoUnitario($a, CatalogoEscenarios::NEUTROS))->toBe([12000.0, false])
            ->and(EconomiaSimulada::costoUnitario($a, CatalogoEscenarios::combinar([CatalogoEscenarios::efecto('tipo_cambio', 3)])))->toBe([14520.0, false])
            ->and(EconomiaSimulada::costoUnitario(ArticuloInventario::query()->orderByDesc('id')->first(), CatalogoEscenarios::NEUTROS))->toBe([16500.0, true]);

        // Retraso de proveedores: el pedido llega días después; abastecimiento: llega incompleto.
        Escenarios::crear(['nombre' => 'Retraso', 'condiciones' => [['tipo' => 'retraso_proveedores', 'intensidad' => 2], ['tipo' => 'abastecimiento', 'intensidad' => 2]],
            'prioridad' => 10, 'activo' => true]);
        $stock = (int) $a->fresh()->stock;
        $r = EconomiaSimulada::reponer($a->fresh(), 10, User::query()->findOrFail(1_000_001), $t, SimulacionCorrida::activa());
        expect($r['pedido'])->toBeTrue()->and((int) $a->fresh()->stock)->toBe($stock)->and(EconomiaSimulada::pedidoPendiente($a->id))->toBeTrue()
            ->and(SimulacionMovimiento::query()->count())->toBe(0);
        RelojVirtual::avanzar('dias', 3);
        expect((int) $a->fresh()->stock)->toBe($stock + 7) // 10 × 0,7
            ->and(EconomiaSimulada::pedidoPendiente($a->id))->toBeFalse()
            ->and((float) SimulacionMovimiento::query()->where('tipo', 'compra')->value('importe'))->toBe(7 * 12000.0)
            ->and(SimulacionEvento::query()->where('codigo', 'stock.pedido_recibido')->exists())->toBeTrue();

        // Aumento de gastos: un gasto por día abierto, sin duplicar aunque se vuelva a procesar.
        Escenarios::crear(['nombre' => 'Gastos', 'condiciones' => [['tipo' => 'aumento_gastos', 'intensidad' => 2]], 'prioridad' => 10, 'activo' => true]);
        $c = SimulacionCorrida::activa();
        $desde = RelojVirtual::instante();
        RelojVirtual::avanzar('dias', 2);
        $n = SimulacionMovimiento::query()->where('tipo', 'gasto')->count();
        EconomiaSimulada::gastosHasta($desde, RelojVirtual::instante(), $c, RelojVirtual::calendario($c));
        expect($n)->toBeGreaterThanOrEqual(1)->and(SimulacionMovimiento::query()->where('tipo', 'gasto')->count())->toBe($n)
            ->and((float) SimulacionMovimiento::query()->where('tipo', 'gasto')->value('importe'))->toBe(30000.0)
            ->and(EconomiaSimulada::totales($c->id)['gastos'])->toBe(number_format(30000 * $n, 2, '.', ''));
    });
    expect(b3HuellaReal())->toBe($real);
});

// ================================================================== R8 — intervenciones

test('R8: intervención inmediata durante una corrida en marcha: auditada con usuario, motivo, parámetros, resultado y efecto; el reloj no se detiene', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    $antes = ModoDemo::usar(fn () => SimulacionReloj::actual()->estado);
    $admin = ModoDemo::usar(fn () => User::query()->findOrFail(1_000_001));
    $r = b3Intervenir(['tipo' => 'cliente_agregar', 'parametros' => ['motivo' => 'compra', 'nombre' => 'Rita', 'presupuesto' => 80000], 'motivo' => 'Probar la atención'], $admin);
    ModoDemo::usar(function () use ($r, $antes, $admin) {
        $i = $r['intervencion']->fresh();
        $cliente = SimulacionClienteVirtual::query()->findOrFail($i->efecto['cliente_id']);
        expect($i->estado)->toBe('ejecutada')->and($i->usuario_id)->toBe($admin->id)->and($i->usuario_nombre)->toBe($admin->name)
            ->and($i->motivo)->toBe('Probar la atención')->and($i->parametros['nombre'])->toBe('Rita')
            ->and($i->ejecutada_en->equalTo(RelojVirtual::instante()))->toBeTrue()
            ->and($i->resultado)->toContain('Rita')->and($i->efecto['cliente'])->toBe($cliente->codigo)
            ->and($cliente->origen)->toBe('manual')->and((string) $cliente->presupuesto)->toBe('80000.00')
            ->and(SimulacionClienteEspera::query()->where('cliente_virtual_id', $cliente->id)->where('tipo', 'venta')->exists())->toBeTrue()
            ->and(SimulacionReloj::actual()->estado)->toBe($antes)->and($antes)->toBe('corriendo');
        $ev = SimulacionEvento::query()->where('codigo', 'intervencion.cliente_agregar')->firstOrFail();
        expect($ev->actor)->toBe($admin->name)->and($ev->detalle)->toBe('Probar la atención')->and($ev->tipo)->toBe('intervencion');
        // Sin corrida activa no se interviene.
        Corridas::cerrar(SimulacionCorrida::activa(), 'finalizada');
        expect(fn () => Intervenciones::registrar(['tipo' => 'prioridad', 'parametros' => ['tarea' => 'venta', 'puntos' => 5], 'cuando' => 'ahora']))
            ->toThrow(ValidationException::class, 'corrida activa');
    });
});

test('R8: programar, procesar con el reloj virtual una sola vez (en su hora) y cancelar antes de ejecutar', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    $c = b3Cliente(['presupuesto' => 50000]);
    $prog = b3Intervenir(['tipo' => 'cliente_presupuesto', 'parametros' => ['cliente_id' => $c->id, 'presupuesto' => 120000], 'cuando' => 'programar',
        'ejecutar_en' => '2026-12-07T10:00', 'motivo' => 'Cobró el aguinaldo'])['intervencion'];
    $cancelar = b3Intervenir(['tipo' => 'cliente_paciencia', 'parametros' => ['cliente_id' => $c->id, 'paciencia_min' => 5], 'cuando' => 'programar',
        'ejecutar_en' => '2026-12-07T10:30'])['intervencion'];
    expect($prog->estado)->toBe('programada')
        ->and(fn () => b3Intervenir(['tipo' => 'cliente_paciencia', 'parametros' => ['cliente_id' => $c->id, 'paciencia_min' => 5], 'cuando' => 'programar',
            'ejecutar_en' => '2026-12-07T08:00']))->toThrow(ValidationException::class, 'ya pasó')
        ->and(fn () => b3Intervenir(['tipo' => 'cliente_paciencia', 'parametros' => ['cliente_id' => 999999, 'paciencia_min' => 5]]))->toThrow(ValidationException::class, 'no existe')
        ->and(fn () => b3Intervenir(['tipo' => 'cliente_paciencia', 'parametros' => ['cliente_id' => $c->id, 'paciencia_min' => 1]]))->toThrow(ValidationException::class);

    b3Paso(50); // 09:50
    expect(ModoDemo::usar(fn () => [$prog->fresh()->estado, (string) $c->fresh()->presupuesto]))->toBe(['programada', '50000.00']);
    expect(ModoDemo::usar(fn () => Intervenciones::cancelar($cancelar, null, 'Ya no hace falta')))->toContain('cancelada');
    b3Paso(15); // 10:05
    b3Paso(60); // 11:05
    ModoDemo::usar(function () use ($prog, $cancelar, $c) {
        $p = $prog->fresh();
        expect($p->estado)->toBe('ejecutada')->and($p->ejecutada_en->setTimezone(B3_ZONA)->format('H:i'))->toBe('10:00')
            ->and((string) $c->fresh()->presupuesto)->toBe('120000.00')->and($p->efecto)->toBe(['antes' => '50000.00', 'despues' => '120000.00'])
            ->and($cancelar->fresh()->estado)->toBe('cancelada')->and($cancelar->fresh()->resultado)->toContain('Ya no hace falta')->and($c->fresh()->paciencia_min)->toBe(30)
            ->and(fn () => Intervenciones::cancelar($p))->toThrow(ValidationException::class, 'Solo se cancela')
            // Sin duplicados: volver a procesar no hace nada.
            ->and(Intervenciones::procesar($p->id))->toBeFalse()->and(Intervenciones::procesarHasta(RelojVirtual::instante()))->toBe(0)
            ->and(SimulacionEvento::query()->where('codigo', 'intervencion.cliente_presupuesto')->count())->toBe(1)
            ->and(SimulacionEvento::query()->where('codigo', 'intervencion.cancelada')->count())->toBe(1)
            ->and(SimulacionEvento::query()->where('codigo', 'intervencion.programada')->count())->toBe(2);
    });
});

test('R8: repetición según una regla: cada ejecución en su hora virtual, sin duplicados, también con el avance manual del calendario', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    b3Intervenir(['tipo' => 'demanda_extra', 'parametros' => ['clientes' => 1, 'motivo' => 'compra', 'minutos' => 0], 'cuando' => 'programar',
        'ejecutar_en' => '2026-12-07T09:30', 'repeticion' => ['cada_min' => 60, 'veces' => 3]]);
    ModoDemo::usar(function () {
        RelojVirtual::avanzar('horas', 4); // 13:00
        $serie = SimulacionIntervencion::query()->orderBy('numero')->get();
        expect($serie)->toHaveCount(3)->and($serie->pluck('estado')->unique()->all())->toBe(['ejecutada'])
            ->and($serie->pluck('numero')->all())->toBe([1, 2, 3])
            ->and($serie->map(fn ($i) => $i->ejecutada_en->setTimezone(B3_ZONA)->format('H:i'))->all())->toBe(['09:30', '10:30', '11:30'])
            ->and($serie[1]->origen_id)->toBe($serie[0]->id)->and($serie[2]->clave)->toBe('serie:'.$serie[0]->id.':3')
            ->and(Intervenciones::procesarHasta(RelojVirtual::instante()))->toBe(0)
            ->and(SimulacionClienteVirtual::query()->where('origen', 'generado')->count())->toBe(3);
    });
});

test('R8: recuperación desde un punto de control: las pendientes viajan en el punto y se reprograman en la corrida que continúa, sin duplicar', function () {
    $a = b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    $c = b3Cliente();
    $pendiente = b3Intervenir(['tipo' => 'cliente_presupuesto', 'parametros' => ['cliente_id' => $c->id, 'presupuesto' => 70000], 'cuando' => 'programar',
        'ejecutar_en' => '2026-12-07T11:00', 'motivo' => 'Plan'])['intervencion'];
    $hecha = b3Intervenir(['tipo' => 'falla_operativa', 'parametros' => ['condicion' => 'falla_internet', 'intensidad' => 3, 'duracion_min' => 600]])['intervencion'];
    $nueva = ModoDemo::usar(function () use ($a, $pendiente, $hecha) {
        $p = PuntosControl::crear($a->fresh(), 'Antes de las 11');
        expect($p->pendientes)->toHaveCount(1)->and($p->pendientes[0]['id'])->toBe($pendiente->id)->and($p->corrida['semilla'])->toBe($a->fresh()->semilla);
        $nueva = PuntosControl::recuperar($p, $a->id, PuntosControl::CONFIRMACION)['corrida'];
        $copia = SimulacionIntervencion::query()->where('corrida_id', $nueva->id)->where('estado', 'programada')->get();
        expect($pendiente->fresh()->estado)->toBe('cancelada')->and($copia)->toHaveCount(1)->and($copia[0]->origen_id)->toBe($pendiente->id)
            ->and($copia[0]->motivo)->toBe('Plan')->and($copia[0]->ejecutar_en->equalTo($pendiente->ejecutar_en))->toBeTrue()
            ->and($hecha->fresh()->estado)->toBe('ejecutada') // el historial no lo pisa el punto
            ->and($nueva->semilla)->toBe($a->fresh()->semilla)
            // La falla de Internet vigente en el punto sigue en la corrida que continúa.
            ->and(Escenarios::factores(RelojVirtual::instante(), $nueva->id)['solo_efectivo'])->toBeTrue()
            ->and(Intervenciones::alRecuperar($p, $nueva, $a->fresh()))->toBe(0)
            ->and(SimulacionEscenario::query()->where('corrida_id', $nueva->id)->count())->toBe(1);
        RelojVirtual::controlar('reanudar');

        return $nueva;
    });
    b3Paso(150); // 11:30
    ModoDemo::usar(function () use ($nueva, $c) {
        expect(SimulacionIntervencion::query()->where('corrida_id', $nueva->id)->value('estado'))->toBe('ejecutada')
            ->and((string) $c->fresh()->presupuesto)->toBe('70000.00');
    });
});

test('R8: cada tipo de intervención tiene su efecto: clientes, reclamos, fallas, emergencias, repuestos, proveedores, economía, promoción y prioridad', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    $real = b3HuellaReal();
    $c = b3Cliente(['nombre' => 'Lola', 'paciencia_min' => 200, 'sensibilidad_espera' => 1]);
    $otro = b3Cliente(['nombre' => 'Pepe']);
    b3Encolar($otro, 'venta', '2026-12-07 09:00');

    ModoDemo::usar(function () use ($c, $otro) {
        // Clientes: retirar, preferencia, paciencia.
        Intervenciones::registrar(['tipo' => 'cliente_retirar', 'parametros' => ['cliente_id' => $otro->id], 'cuando' => 'ahora']);
        expect($otro->fresh()->estado)->toBe('retirado')->and(SimulacionClienteEspera::query()->where('cliente_virtual_id', $otro->id)->value('estado'))->toBe('abandono');
        Intervenciones::registrar(['tipo' => 'cliente_preferencia', 'parametros' => ['cliente_id' => $c->id, 'medio' => 'tarjeta', 'producto' => 'equipos'], 'cuando' => 'ahora']);
        expect($c->fresh()->preferencias)->toMatchArray(['medio' => 'tarjeta', 'producto' => 'equipos', 'interes' => 'ambos']);

        // Demanda extraordinaria: N clientes repartidos en los minutos indicados.
        Intervenciones::registrar(['tipo' => 'demanda_extra', 'parametros' => ['clientes' => 5, 'motivo' => 'reparacion', 'minutos' => 60], 'cuando' => 'ahora']);
        $extra = SimulacionClienteEspera::query()->where('tipo', 'recepcion')->orderBy('llegada')->get();
        expect($extra)->toHaveCount(5)->and($extra->last()->llegada->diffInMinutes($extra->first()->llegada, true))->toBeGreaterThanOrEqual(45);

        // Queja: reclamo abierto, el cliente entra a reclamar con prioridad; baja su satisfacción.
        Intervenciones::registrar(['tipo' => 'queja', 'parametros' => ['cliente_id' => $c->id, 'motivo' => 'Lo atendieron mal'], 'cuando' => 'ahora']);
        $q = SimulacionReclamo::query()->where('tipo', 'queja')->firstOrFail();
        expect($q->estado)->toBe('abierto')->and($q->intervencion_id)->not->toBeNull()->and($c->fresh()->reclamos)->toBe(1)->and($c->fresh()->satisfaccion)->toBe(55)
            ->and(SimulacionClienteEspera::query()->where('cliente_virtual_id', $c->id)->where('tipo', 'reclamo')->value('prioridad'))->toBe(5);

        // Repuestos de un artículo (inventario de la demo, nunca el real).
        $a = ArticuloInventario::query()->orderBy('id')->firstOrFail();
        Intervenciones::registrar(['tipo' => 'repuestos', 'parametros' => ['accion' => 'agotar', 'articulo_id' => $a->id], 'cuando' => 'ahora']);
        expect((int) $a->fresh()->stock)->toBe(0);
        Intervenciones::registrar(['tipo' => 'repuestos', 'parametros' => ['accion' => 'reponer', 'articulo_id' => $a->id, 'cantidad' => 5], 'cuando' => 'ahora']);
        expect((int) $a->fresh()->stock)->toBe(5);
        // Falta general de repuestos (escenario temporal) y su fin.
        Intervenciones::registrar(['tipo' => 'repuestos', 'parametros' => ['accion' => 'agotar', 'duracion_min' => 120], 'cuando' => 'ahora']);
        expect(Escenarios::factores(RelojVirtual::instante())['sin_repuesto_pct'])->toBe(75);
        Intervenciones::registrar(['tipo' => 'repuestos', 'parametros' => ['accion' => 'reponer'], 'cuando' => 'ahora']);
        expect(Escenarios::factores(RelojVirtual::instante())['sin_repuesto_pct'])->toBe(0);

        // Condición económica y promoción con duración.
        Intervenciones::registrar(['tipo' => 'condicion_economica', 'parametros' => ['condicion' => 'tipo_cambio', 'intensidad' => 3], 'cuando' => 'ahora']);
        Intervenciones::registrar(['tipo' => 'promocion', 'parametros' => ['descuento_pct' => 15, 'duracion_min' => 120], 'cuando' => 'ahora']);
        $f = Escenarios::factores(RelojVirtual::instante());
        expect($f['tipo_cambio'])->toEqualWithDelta(1.21, 0.0001)->and($f['descuento_pct'])->toBe(15)
            ->and(Escenarios::factores(RelojVirtual::instante()->addMinutes(121))['descuento_pct'])->toBe(0);

        // Demora de proveedor: los pedidos pendientes se corren los días indicados.
        $actor = User::query()->findOrFail(1_000_001);
        Escenarios::crear(['nombre' => 'Retraso', 'condiciones' => [['tipo' => 'retraso_proveedores', 'intensidad' => 1]], 'prioridad' => 10, 'activo' => true]);
        EconomiaSimulada::reponer(ArticuloInventario::query()->orderByDesc('id')->first(), 4, $actor, RelojVirtual::instante(), SimulacionCorrida::activa());
        $antes = SimulacionProgramado::query()->where('tipo', 'proveedor_entrega')->value('fecha');
        Intervenciones::registrar(['tipo' => 'demora_proveedor', 'parametros' => ['dias' => 3], 'cuando' => 'ahora']);
        expect(SimulacionProgramado::query()->where('tipo', 'proveedor_entrega')->value('fecha')->diffInDays($antes, true))->toEqualWithDelta(3, 0.001);

        // Sin emergencia en curso, «resolver» se registra como fallida (con el motivo).
        $r = Intervenciones::registrar(['tipo' => 'resolver_emergencia', 'cuando' => 'ahora']);
        expect($r['intervencion']->fresh()->estado)->toBe('fallida')->and($r['intervencion']->fresh()->resultado)->toContain('No había ninguna emergencia');
    });
    expect(b3HuellaReal())->toBe($real);
});

test('R8 integración: falla operativa y emergencia resuelta; ausencia y reincorporación de un empleado; prioridad de atención', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    $e = b3Empleado(['nombre' => 'Rocío', 'rol' => 'recepcion', 'capacidades' => ['recepcion', 'venta']]);
    $venta = b3Cliente(['nombre' => 'Compra', 'paciencia_min' => 240, 'sensibilidad_espera' => 1]);
    $rep = b3Cliente(['nombre' => 'Repara', 'paciencia_min' => 240, 'sensibilidad_espera' => 1]);
    b3Encolar($venta, 'venta', '2026-12-07 09:00');
    b3Encolar($rep, 'recepcion', '2026-12-07 09:00');

    // Caída del sistema provocada: nadie toma tareas; resolver la emergencia la termina.
    b3Intervenir(['tipo' => 'falla_operativa', 'parametros' => ['condicion' => 'caida_sistema', 'intensidad' => 3, 'duracion_min' => 480], 'motivo' => 'Corte de luz']);
    b3Paso(2);
    expect(ModoDemo::usar(fn () => SimulacionEmpleadoTarea::query()->count()))->toBe(0);
    $r = b3Intervenir(['tipo' => 'resolver_emergencia', 'motivo' => 'Volvió la luz']);
    expect($r['intervencion']->estado)->toBe('ejecutada')->and($r['intervencion']->efecto['escenarios'])->toHaveCount(1);

    // Prioridad: la recepción pasa delante de la venta (normalmente la venta va primero).
    b3Intervenir(['tipo' => 'prioridad', 'parametros' => ['tarea' => 'recepcion', 'puntos' => 30]]);
    b3Paso(2);
    ModoDemo::usar(function () {
        expect(SimulacionEmpleadoTarea::query()->value('tipo'))->toBe('recepcion')
            ->and(SimulacionPersonal::actual()->parametro('prioridades'))->toBe(['recepcion' => 30]);
    });

    // Ausencia en plena jornada: deja la tarea, se retira (se paga lo trabajado) y no toma nada.
    $r = b3Intervenir(['tipo' => 'empleado_ausente', 'parametros' => ['empleado_id' => $e->id], 'motivo' => 'Se sintió mal']);
    ModoDemo::usar(function () use ($e, $r) {
        $j = SimulacionJornada::query()->where('empleado_id', $e->id)->firstOrFail();
        expect($r['intervencion']->estado)->toBe('ejecutada')
            ->and($j->salida_prevista->equalTo(RelojVirtual::instante()))->toBeTrue()
            ->and(SimulacionEmpleadoTarea::query()->whereNotNull('empleado_activo')->count())->toBe(0)
            ->and(ComportamientoEmpleados::libres(RelojVirtual::instante()->addMinute(), SimulacionCorrida::activa()->id))->toBe([])
            ->and(array_keys(SimulacionPersonal::actual()->parametro('ausentes')))->toBe([$e->id])
            ->and(Intervenciones::registrar(['tipo' => 'empleado_ausente', 'parametros' => ['empleado_id' => $e->id], 'cuando' => 'ahora'])['intervencion']->fresh()->estado)->toBe('fallida');
    });
    // Mientras figure ausente, la jornada del día siguiente es una ausencia.
    ModoDemo::usar(fn () => RelojVirtual::avanzar('dias', 1));
    expect(ModoDemo::usar(fn () => SimulacionJornada::query()->where('empleado_id', $e->id)->orderByDesc('fecha')->value('asistencia')))->toBe('ausente');
    // Reincorporación: vuelve a trabajar desde ahora.
    b3Paso(60); // ya abrió el local
    $r = b3Intervenir(['tipo' => 'empleado_reincorporar', 'parametros' => ['empleado_id' => $e->id]]);
    ModoDemo::usar(function () use ($e, $r) {
        $j = SimulacionJornada::query()->where('empleado_id', $e->id)->orderByDesc('fecha')->firstOrFail();
        expect($r['intervencion']->estado)->toBe('ejecutada')->and($j->asistencia)->toBe('presente')
            ->and(SimulacionPersonal::actual()->parametro('ausentes'))->toBe([])
            ->and(ComportamientoEmpleados::libres(RelojVirtual::instante()->addMinute(), SimulacionCorrida::activa()->id))->toHaveCount(1);
    });
});

test('R8: pausa y reanudación no pierden eventos; con el reloj acelerado se ejecutan en su hora virtual', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00', 'velocidad' => 32]);
    b3Activar();
    $i = b3Intervenir(['tipo' => 'cliente_agregar', 'parametros' => ['motivo' => 'reparacion'], 'cuando' => 'programar', 'ejecutar_en' => '2026-12-07T09:40'])['intervencion'];
    ModoDemo::usar(fn () => RelojVirtual::controlar('pausar'));
    b3Paso(5);
    expect(ModoDemo::usar(fn () => [$i->fresh()->estado, RelojVirtual::instante()->setTimezone(B3_ZONA)->format('H:i')]))->toBe(['programada', '09:00']);
    ModoDemo::usar(fn () => RelojVirtual::controlar('reanudar'));
    ModoDemo::usar(function () {
        RelojVirtual::tick(90_000); // 1,5 min reales × 32 = 48 min virtuales

        return PasoSimulacion::ejecutar(null);
    });
    ModoDemo::usar(function () use ($i) {
        expect(RelojVirtual::instante()->setTimezone(B3_ZONA)->format('H:i'))->toBe('09:48')
            ->and($i->fresh()->estado)->toBe('ejecutada')->and($i->fresh()->ejecutada_en->setTimezone(B3_ZONA)->format('H:i'))->toBe('09:40');
    });
});

test('R6–R8 HTTP: el centro con permiso maneja negocio, clientes, perfiles, escenarios e intervenciones; sin permiso o sin simulación no opera', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($admin);
    b3Corrida(['inicio' => '2026-12-07T09:00']);

    $this->getJson('/panel/simulacion/negocio')->assertOk()->assertJsonPath('negocio.factores.llegadas', 1)->assertJsonCount(5, 'perfiles')
        ->assertJsonCount(count(Intervenciones::TIPOS), 'catalogo.intervenciones.tipos');
    $id = $this->postJson('/panel/simulacion/clientes', b3DatosCliente(['nombre' => 'Hugo']))->assertOk()->json('cliente.id');
    $this->putJson("/panel/simulacion/clientes/{$id}", b3DatosCliente(['nombre' => 'Hugo', 'presupuesto' => 99000]))->assertOk()->assertJsonPath('cliente.presupuesto', '99000.00');
    $this->postJson('/panel/simulacion/clientes', b3DatosCliente(['paciencia_min' => 0]))->assertStatus(422)->assertJsonValidationErrors('paciencia_min');
    $this->getJson('/panel/simulacion/clientes?buscar=Hugo')->assertOk()->assertJsonPath('total', 1);
    $perfiles = $this->getJson('/panel/simulacion/negocio')->json('perfiles');
    $perfiles[0]['peso'] = 60;
    $this->putJson('/panel/simulacion/perfiles', ['perfiles' => $perfiles])->assertOk()->assertJsonPath('perfiles.0.peso', 60);

    $r = $this->postJson('/panel/simulacion/escenarios', ['nombre' => 'Feria', 'condiciones' => [['tipo' => 'local_lleno', 'intensidad' => 3]], 'prioridad' => 40, 'activo' => true])->assertOk();
    $eid = collect($r->json('escenarios'))->firstWhere('nombre', 'Feria')['id'];
    expect($r->json('negocio.factores.llegadas'))->toEqual(1.75);
    $this->putJson("/panel/simulacion/escenarios/{$eid}", ['nombre' => 'Feria', 'condiciones' => [['tipo' => 'local_lleno', 'intensidad' => 1]], 'prioridad' => 40])
        ->assertOk()->assertJsonPath('negocio.factores.llegadas', 1.25);
    $this->postJson("/panel/simulacion/escenarios/{$eid}/estado", ['activo' => false])->assertOk()->assertJsonPath('negocio.factores.llegadas', 1);
    $this->postJson('/panel/simulacion/escenarios', ['nombre' => 'X', 'condiciones' => [], 'prioridad' => 1])->assertStatus(422);

    $this->postJson('/panel/simulacion/intervenciones', ['tipo' => 'queja', 'parametros' => ['cliente_id' => $id, 'motivo' => 'Demora'], 'cuando' => 'ahora', 'motivo' => 'Probar reclamos'])
        ->assertOk()->assertJsonPath('intervencion.estado', 'ejecutada')->assertJsonPath('intervencion.usuario', $admin->name)
        ->assertJsonPath('negocio.reclamos.abiertos', 1);
    $pid = $this->postJson('/panel/simulacion/intervenciones', ['tipo' => 'promocion', 'parametros' => ['descuento_pct' => 10, 'duracion_min' => 60], 'cuando' => 'programar',
        'ejecutar_en' => '2026-12-07T12:00'])->assertOk()->assertJsonCount(1, 'programadas')->json('intervencion.id');
    $this->postJson("/panel/simulacion/intervenciones/{$pid}/cancelar", ['motivo' => 'Ya no'])->assertOk()->assertJsonCount(0, 'programadas');
    $this->postJson('/panel/simulacion/intervenciones', ['tipo' => 'inexistente', 'cuando' => 'ahora'])->assertStatus(422);
    $this->getJson("/panel/simulacion/clientes/{$id}")->assertOk()->assertJsonPath('reclamos.0.tipo', 'queja');
    expect(ModoDemo::usar(fn () => SimulacionIntervencion::query()->where('tipo', 'queja')->value('usuario_id')))->toBe($admin->id);

    // Sin el permiso del simulador.
    $vendedor = e17Usuario('vendedor');
    $vendedor->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($vendedor)->getJson('/panel/simulacion/negocio')->assertForbidden();
    $this->actingAs($vendedor)->postJson('/panel/simulacion/intervenciones', ['tipo' => 'queja', 'cuando' => 'ahora'])->assertForbidden();
    // Sin el modo simulación activo.
    $admin->forceFill(['preferencias' => ['simulacion' => false]])->save();
    $this->actingAs($admin->fresh())->getJson('/panel/simulacion/negocio')->assertStatus(409);
});

// ================================================================== Integración y seguridad

test('integración: la misma semilla reproduce clientes, decisiones y operaciones; otra semilla da otra corrida', function () {
    $firma = function (int $semilla) {
        $demo = DB::connection(ModoDemo::CONEXION);
        $demo->beginTransaction();
        try {
            b3Corrida(['inicio' => '2026-12-07T09:00', 'operaciones_por_hora' => 30, 'semilla' => $semilla, 'escenario' => 'jornada']);
            b3Activar();
            b3Empleado(['nombre' => 'Vera', 'rol' => 'vendedor', 'capacidades' => ['venta']]);
            b3Empleado(['nombre' => 'Rosa', 'rol' => 'recepcion', 'capacidades' => ['recepcion']]);
            for ($i = 0; $i < 10; $i++) {
                b3Paso(30, true);
            }

            return ModoDemo::usar(fn () => [
                'clientes' => SimulacionClienteVirtual::query()->orderBy('id')->get()->map(fn ($c) => [$c->nombre, $c->apellido, (string) $c->presupuesto, $c->perfil_id, $c->estado])->all(),
                'historial' => SimulacionClienteHistorial::query()->orderBy('id')->pluck('tipo')->all(),
                'tareas' => SimulacionEmpleadoTarea::query()->orderBy('id')->get()->map(fn ($t) => [$t->tipo, $t->estado, $t->minutos_estimados])->all(),
                'ventas' => Venta::query()->orderBy('id')->pluck('total')->map(fn ($v) => (string) $v)->all(),
            ]);
        } finally {
            $demo->rollBack();
            Escenarios::olvidar();
        }
    };
    $a = $firma(123);
    $b = $firma(123);
    $c = $firma(456);
    expect($a['clientes'])->not->toBeEmpty()->and($a)->toBe($b)->and($c['clientes'])->not->toBe($a['clientes']);
});

test('integración: el motor como proceso de servidor (sin navegador) ejecuta las intervenciones vencidas', function () {
    // Sin modo empleados: cada paso del motor hace un ciclo del escenario (con empleados y sin
    // nadie trabajando no habría ciclos que contar) y procesa igual las intervenciones vencidas.
    b3Corrida(['inicio' => '2026-12-07T10:00', 'ritmo' => 'ciclo', 'escenario' => 'taller']);
    $i = b3Intervenir(['tipo' => 'cliente_agregar', 'parametros' => ['motivo' => 'reparacion', 'nombre' => 'Motor'], 'cuando' => 'programar', 'ejecutar_en' => '2026-12-07T10:01'])['intervencion'];
    // Vence ya (para no esperar un minuto real): el motor la ejecuta en su próximo paso, sin pedidos HTTP.
    ModoDemo::usar(fn () => $i->fresh()->fill(['ejecutar_en' => RelojVirtual::instante()])->save());
    $this->artisan('simulacion:motor', ['--ciclos' => 1, '--intervalo' => 200])->expectsOutputToContain('Completó los 1 ciclos pedidos')->assertExitCode(0);
    ModoDemo::usar(function () use ($i) {
        expect($i->fresh()->estado)->toBe('ejecutada')
            ->and(SimulacionClienteVirtual::query()->where('nombre', 'Motor')->exists())->toBeTrue();
    });
});

test('integración: resultados de la corrida con clientes y economía simulada; costos y comisiones solo de operaciones reales', function () {
    $c = b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    b3Empleado(['nombre' => 'Vera', 'rol' => 'vendedor', 'capacidades' => ['venta'], 'habilidades' => ['ventas' => 5]]);
    $rico = b3Cliente(['presupuesto' => 500000, 'fidelidad' => 100]);
    b3Encolar($rico, 'venta', '2026-12-07 09:00');
    b3Paso(1);
    b3Paso(30);
    ModoDemo::usar(function () use ($c, $rico) {
        $r = ResultadosCorrida::calcular($c->fresh());
        expect($r['grupos']['clientes']['clientes']['valor'])->toBe(1)
            ->and($r['grupos']['clientes']['visitas']['valor'])->toBe(1)
            ->and($r['grupos'])->toHaveKey('economia')
            ->and($r['grupos']['economia'])->toHaveKeys(['compras', 'gastos', 'resultado'])
            ->and($r['grupos']['economia']['compras']['valor'])->toBe('0.00'); // nadie repuso: no hay costo inventado
        $ventas = Venta::query()->count();
        if ($rico->fresh()->compras === 1) {
            expect($ventas)->toBe(1)->and($r['grupos']['ventas']['importe']['valor'])->toBe(number_format((float) Venta::query()->value('total'), 2, '.', ''));
        } else {
            expect($ventas)->toBe(0);
        }
        expect(collect(ResultadosCorrida::comparar([$c->fresh()])['filas'])->pluck('grupo')->all())->toContain('Clientes virtuales');
    });
});

test('integración: reinicio de la demo: se conservan perfiles, escenarios, intervenciones y clientes creados a mano (sin su historial)', function () {
    b3Corrida(['inicio' => '2026-12-07T09:00']);
    b3Activar();
    $manual = b3Cliente(['nombre' => 'Manual']);
    ModoDemo::usar(function () use ($manual) {
        Escenarios::crear(['nombre' => 'Feria', 'condiciones' => [['tipo' => 'local_lleno', 'intensidad' => 3]], 'prioridad' => 10]);
        ClientesVirtuales::generar(ClientesVirtuales::perfiles()[0], new GeneradorDemo(1), SimulacionCorrida::activa()->id);
        Intervenciones::registrar(['tipo' => 'queja', 'parametros' => ['cliente_id' => $manual->id, 'motivo' => 'Prueba'], 'cuando' => 'ahora']);
        $tablas = collect(ReinicioDemo::resumen()['tablas'])->pluck('tabla')->all();
        expect($tablas)->toContain('simulacion_clientes_virtuales', 'simulacion_cliente_historial', 'simulacion_reclamos')
            ->not->toContain('simulacion_perfiles_cliente')->not->toContain('simulacion_escenarios')->not->toContain('simulacion_intervenciones');
    });
    ModoDemo::usar(fn () => ReinicioDemo::restaurar());
    ModoDemo::usar(function () {
        $c = SimulacionClienteVirtual::query()->get();
        expect($c)->toHaveCount(1)->and($c[0]->nombre)->toBe('Manual')->and($c[0]->reclamos)->toBe(0)->and($c[0]->visitas)->toBe(0)
            ->and($c[0]->cliente_id)->toBeNull()->and(SimulacionClienteHistorial::query()->count())->toBe(0);
    });
});
