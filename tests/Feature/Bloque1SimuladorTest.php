<?php

/**
 * Simulador integral — bloque 1: estabilización de R0 (lanzamiento), R1 (reloj virtual,
 * calendario laboral, tiempo de negocio, vencimientos) y R2 (corridas, historial, puntos de
 * control, recuperación y comparación).
 *
 * SQLite en memoria (real y demo). Los procesos reales, pg_dump y la recuperación en
 * PostgreSQL se prueban aparte contra copias controladas (ver el informe).
 */

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\EquipoVenta;
use App\Models\Marca;
use App\Models\OrdenReparacion;
use App\Models\Proveedor;
use App\Models\SimulacionCiclo;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEvento;
use App\Models\SimulacionMotor;
use App\Models\SimulacionProgramado;
use App\Models\SimulacionPuntoControl;
use App\Models\SimulacionReloj;
use App\Models\Venta;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Corridas\PuntosControl;
use App\Support\Simulacion\Corridas\ResultadosCorrida;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\EjecutorCiclo;
use App\Support\Simulacion\Motor\EntornoProcesos;
use App\Support\Simulacion\Motor\LanzadorMotor;
use App\Support\Simulacion\Motor\PasoSimulacion;
use App\Support\Simulacion\Motor\SupervisorMotor;
use App\Support\Simulacion\Tiempo\CalendarioLaboral;
use App\Support\Simulacion\Tiempo\ProgramadorEventos;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

const B1_ZONA = 'America/Argentina/Buenos_Aires';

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
    LanzadorMotor::$respuestaFingida = null;
    config(['simulacion.fallo_prueba' => null, 'simulacion.puntos_automaticos' => false, 'simulacion.confirmacion_ms' => 0]);
});

// Los archivos de los puntos de control creados por la prueba no quedan en storage.
afterEach(function () {
    foreach (SimulacionPuntoControl::query()->pluck('archivo') as $archivo) {
        if ($archivo) {
            @unlink(storage_path('app/'.$archivo));
        }
    }
});

/** Calendario fijo: lunes a viernes 09:00–18:00, sábado 09:00–13:00, domingo cerrado. */
function b1Calendario(array $extra = []): array
{
    $semana = [];
    foreach (range(1, 5) as $d) {
        $semana[$d] = ['apertura' => '09:00', 'cierre' => '18:00'];
    }

    return array_merge(['semana' => $semana + [6 => ['apertura' => '09:00', 'cierre' => '13:00'], 7 => null], 'feriados' => [], 'especiales' => []], $extra);
}

/** Crea (y opcionalmente inicia) una corrida en la demo. 2026-12-07 es lunes. */
function b1Corrida(array $datos = [], bool $iniciar = true): SimulacionCorrida
{
    return ModoDemo::usar(function () use ($datos, $iniciar) {
        $c = Corridas::crear(array_merge([
            'nombre' => 'Local diciembre', 'inicio' => '2026-12-07T10:00', 'escenario' => 'jornada', 'velocidad' => 1,
            'operaciones_por_hora' => 30, 'ritmo' => 'ciclo', 'fuera_de_horario' => false, 'calendario' => b1Calendario(),
        ], $datos));

        return $iniciar ? Corridas::iniciar($c) : $c;
    });
}

function b1Instante(): CarbonImmutable
{
    return ModoDemo::usar(fn () => RelojVirtual::instante()->setTimezone(B1_ZONA));
}

/** Huella de la base real: el simulador nunca debe cambiarla. */
function b1HuellaReal(): array
{
    $real = DB::connection(ModoDemo::conexionReal());
    $h = [];
    foreach (['clientes', 'ordenes_reparacion', 'ventas', 'cliente_movimientos', 'inventario_movimientos', 'caja_movimientos', 'asientos', 'actividades',
        'simulacion_eventos', 'simulacion_ciclos', 'simulacion_motor', 'simulacion_corridas', 'simulacion_reloj', 'simulacion_programados',
        'simulacion_puntos_control', 'numeradores'] as $t) {
        $h[$t] = $real->table($t)->count();
    }
    $h['stock'] = $real->table('articulos_inventario')->orderBy('id')->pluck('stock', 'id')->all();

    return $h;
}

// ================================================================== R0 — lanzamiento

test('R0: la salida de PowerShell en UTF-16 o en página OEM se muestra legible en UTF-8', function () {
    $utf16 = mb_convert_encoding('Error interno de Windows PowerShell. No se pudo cargar', 'UTF-16LE', 'UTF-8');
    expect(EntornoProcesos::textoLegible($utf16))->toBe('Error interno de Windows PowerShell. No se pudo cargar')
        ->and(EntornoProcesos::textoLegible(mb_convert_encoding('Acceso denegado: configuración', 'CP850', 'UTF-8')))->toBe('Acceso denegado: configuración')
        ->and(EntornoProcesos::textoLegible("\xEF\xBB\xBFválido"))->toBe('válido');
});

test('R0: el entorno de los procesos hijos es completo aunque el pedido web no lo traiga', function () {
    $env = EntornoProcesos::completo(['DB_DEMO_DATABASE' => 'x']);
    expect($env['DB_DEMO_DATABASE'])->toBe('x')
        ->and(collect(array_keys($env))->map(fn ($k) => strtoupper($k))->contains('PATH'))->toBeTrue();
    if (PHP_OS_FAMILY === 'Windows') {
        expect(collect(array_keys($env))->map(fn ($k) => strtoupper($k))->intersect(['SYSTEMROOT', 'COMSPEC', 'TEMP'])->count())->toBe(3);
    }
});

test('R0: si el lanzamiento falla, el motor no queda «Iniciando…»: error de lanzamiento con el motivo real', function () {
    LanzadorMotor::$respuestaFingida = ['ok' => false, 'mensaje' => 'Windows no pudo lanzar el proceso del motor: Acceso denegado.', 'pid' => null, 'salida' => null];
    ModoDemo::usar(function () {
        $r = ControlMotor::iniciar();
        $d = SupervisorMotor::diagnostico();
        expect($r['error'])->toBeTrue()
            ->and($d['salud'])->toBe('error_lanzamiento')
            ->and($d['salud_texto'])->toBe('Error de lanzamiento')
            ->and($d['lanzamiento']['error'])->toContain('Acceso denegado')
            ->and($d['aviso'])->not->toBeNull()
            ->and(SimulacionEvento::query()->where('codigo', 'motor.error')->where('accion', 'No se pudo iniciar el motor')->exists())->toBeTrue();
        // Se puede volver a intentar.
        LanzadorMotor::$respuestaFingida = null;
        ControlMotor::iniciar();
        expect(SimulacionMotor::actual()->estado)->toBe('iniciando')->and(SimulacionMotor::actual()->lanzamiento_error)->toBeNull();
    });
});

test('R0: iniciar sin corrida crea una corrida libre con reloj; un arranque que no confirma pasa a error con tiempo máximo', function () {
    ModoDemo::usar(function () {
        expect(SimulacionCorrida::activa())->toBeNull();
        ControlMotor::iniciar();
        $c = SimulacionCorrida::activa();
        expect($c)->not->toBeNull()->and($c->automatica)->toBeTrue()->and(SimulacionReloj::actual()->estado)->toBe('corriendo')
            ->and(SupervisorMotor::diagnostico()['salud'])->toBe('iniciando');
        SimulacionMotor::query()->update(['solicitado_at' => now()->subMinutes(5)->format('Y-m-d H:i:s.v')]);
        $d = SupervisorMotor::diagnostico();
        expect($d['salud'])->toBe('error_lanzamiento')->and($d['lanzamiento']['error'])->toContain('no confirmó su arranque');
        // «Detener» con el motor en error lo deja detenido.
        ControlMotor::detener();
        expect(SupervisorMotor::diagnostico()['salud'])->toBe('detenido');
    });
});

test('R0: solo con permiso se controla el motor, el reloj y las corridas (servidor, no botones)', function () {
    $this->sinRolImplicito();
    $vendedor = e17Usuario('vendedor');
    $vendedor->forceFill(['preferencias' => ['simulacion' => true]])->save();
    ModoDemo::usar(function () use ($vendedor) {
        expect(fn () => ControlMotor::iniciar($vendedor))->toThrow(AuthorizationException::class)
            ->and(fn () => RelojVirtual::velocidad(4, $vendedor))->toThrow(AuthorizationException::class)
            ->and(fn () => Corridas::crear(['nombre' => 'x'], $vendedor))->toThrow(AuthorizationException::class);
    });
    $this->actingAs($vendedor)->postJson('/panel/simulacion/reloj', ['accion' => 'pausar'])->assertForbidden();
    $this->actingAs($vendedor)->getJson('/panel/simulacion/corridas')->assertForbidden();
});

// ================================================================== R1 — reloj virtual

test('R1: avance de minutos, horas, días, semanas, meses y años exacto (sin desbordar el mes)', function () {
    b1Corrida(['inicio' => '2027-01-31T10:00']);
    ModoDemo::usar(function () {
        RelojVirtual::avanzar('minutos', 45);
        expect(b1Instante()->format('Y-m-d H:i'))->toBe('2027-01-31 10:45');
        RelojVirtual::avanzar('horas', 3);
        expect(b1Instante()->format('Y-m-d H:i'))->toBe('2027-01-31 13:45');
        RelojVirtual::avanzar('meses', 1);
        expect(b1Instante()->format('Y-m-d H:i'))->toBe('2027-02-28 13:45');
        RelojVirtual::avanzar('dias', 2);
        expect(b1Instante()->format('Y-m-d H:i'))->toBe('2027-03-02 13:45');
        RelojVirtual::avanzar('semanas', 1);
        expect(b1Instante()->format('Y-m-d H:i'))->toBe('2027-03-09 13:45');
        RelojVirtual::avanzar('anios', 1);
        expect(b1Instante()->format('Y-m-d H:i'))->toBe('2028-03-09 13:45');
        $r = SimulacionReloj::actual();
        expect($r->avance_manual_ms)->toBeGreaterThan(365 * 86400 * 1000)->and($r->real_ms)->toBe(0)
            ->and(SimulacionEvento::query()->where('codigo', 'reloj.avance')->count())->toBe(6);
        expect(fn () => RelojVirtual::avanzar('dias', 400))->toThrow(ValidationException::class);
    });
});

test('R1: avanzar jornadas respeta días laborales, feriados y jornadas extraordinarias', function () {
    b1Corrida(['inicio' => '2026-12-11T17:00', 'calendario' => b1Calendario([ // viernes
        'feriados' => [['fecha' => '2026-12-14', 'motivo' => 'Feriado de prueba']], // lunes
        'especiales' => [['fecha' => '2026-12-13', 'apertura' => '10:00', 'cierre' => '12:00', 'motivo' => 'Domingo especial', 'tipo' => 'extraordinaria']],
    ])]);
    ModoDemo::usar(function () {
        RelojVirtual::avanzar('jornadas', 1); // sábado 09:00
        expect(b1Instante()->format('D Y-m-d H:i'))->toBe('Sat 2026-12-12 09:00');
        RelojVirtual::avanzar('jornadas', 1); // domingo extraordinario 10:00
        expect(b1Instante()->format('D Y-m-d H:i'))->toBe('Sun 2026-12-13 10:00');
        RelojVirtual::avanzar('jornadas', 1); // lunes feriado → martes 09:00
        expect(b1Instante()->format('D Y-m-d H:i'))->toBe('Tue 2026-12-15 09:00');
        $cal = RelojVirtual::calendario();
        expect($cal->abierto(CarbonImmutable::parse('2026-12-14 11:00', B1_ZONA)))->toBeFalse()
            ->and($cal->motivoCierre(CarbonImmutable::parse('2026-12-14 11:00', B1_ZONA)))->toContain('Feriado')
            ->and($cal->abierto(CarbonImmutable::parse('2026-12-12 12:59', B1_ZONA)))->toBeTrue() // sábado: horario propio
            ->and($cal->abierto(CarbonImmutable::parse('2026-12-12 13:00', B1_ZONA)))->toBeFalse()
            ->and($cal->abierto(CarbonImmutable::parse('2026-12-13 11:00', B1_ZONA)))->toBeTrue();
        expect(RelojVirtual::estado()['local']['abierto'])->toBeTrue();
    });
});

test('R1: el calendario se valida y el inicial copia el horario del negocio sin modificarlo', function () {
    ModoDemo::usar(function () {
        $antes = DB::connection(ModoDemo::CONEXION)->table('ajustes')->get()->toArray();
        $inicial = CalendarioLaboral::inicial();
        expect($inicial['semana'][1])->toBe(['apertura' => '10:30', 'cierre' => '19:00'])->and($inicial['semana'][7])->toBeNull()
            ->and(DB::connection(ModoDemo::CONEXION)->table('ajustes')->get()->toArray())->toEqual($antes);
        expect(fn () => CalendarioLaboral::validar(['semana' => [1 => ['apertura' => '18:00', 'cierre' => '09:00']]]))->toThrow(ValidationException::class);
    });
});

test('R1: la velocidad multiplica el tiempo virtual (no el intervalo) y la pausa lo congela', function () {
    b1Corrida(['inicio' => '2026-12-07T10:00', 'velocidad' => 4]);
    ModoDemo::usar(function () {
        RelojVirtual::tick(10_000); // 10 s reales × 4
        expect(b1Instante()->format('H:i:s'))->toBe('10:00:40');
        RelojVirtual::velocidad(32);
        RelojVirtual::tick(60_000); // 1 min real × 32
        expect(b1Instante()->format('H:i:s'))->toBe('10:32:40');
        $r = SimulacionReloj::actual();
        expect($r->real_ms)->toBe(70_000)->and($r->virtual_ms)->toBe(40_000 + 1_920_000);
        RelojVirtual::controlar('pausar');
        expect(RelojVirtual::tick(60_000))->toBeNull()->and(b1Instante()->format('H:i:s'))->toBe('10:32:40')
            ->and(SimulacionCorrida::activa()->estado)->toBe('pausada');
        RelojVirtual::controlar('reanudar');
        RelojVirtual::tick(1_000);
        expect(b1Instante()->format('H:i:s'))->toBe('10:33:12')->and(SimulacionCorrida::activa()->estado)->toBe('en_curso');
        expect(fn () => RelojVirtual::velocidad(3))->toThrow(ValidationException::class);
    });
});

test('R1: el reloj virtual no depende de la hora del sistema', function () {
    b1Corrida(['inicio' => '2026-12-07T10:00']);
    ModoDemo::usar(function () {
        $this->travelTo(now()->addYears(3)); // «cambia la hora de Windows»
        expect(b1Instante()->format('Y-m-d H:i'))->toBe('2026-12-07 10:00');
        RelojVirtual::tick(5_000);
        expect(b1Instante()->format('H:i:s'))->toBe('10:00:05');
        $this->travelBack();
    });
});

test('R1: las operaciones simuladas usan la hora virtual; los registros técnicos y lo real, la hora real', function () {
    b1Corrida(['inicio' => '2026-03-02T11:00', 'escenario' => 'mostrador']);
    ModoDemo::usar(function () {
        $t = CarbonImmutable::parse('2026-03-02 11:15:00', B1_ZONA);
        foreach (range(1, 3) as $_) {
            EjecutorCiclo::ejecutar(null, $t);
        }
        $venta = Venta::query()->latest('id')->first();
        expect($venta)->not->toBeNull()
            ->and($venta->created_at->getTimestamp())->toBe($t->getTimestamp())
            ->and(DB::table('inventario_movimientos')->latest('id')->value('created_at'))->toStartWith('2026-03-02 14:15') // UTC
            ->and(DB::table('actividades')->where('simulada', true)->latest('id')->value('created_at'))->toStartWith('2026-03-02 14:15');
        $ciclo = SimulacionCiclo::query()->latest('id')->first();
        expect($ciclo->instante_virtual->getTimestamp())->toBe($t->getTimestamp())
            ->and(abs($ciclo->inicio->getTimestamp() - time()))->toBeLessThan(120) // hora real
            ->and(abs(SimulacionEvento::query()->latest('id')->first()->created_at->getTimestamp() - time()))->toBeLessThan(120)
            ->and(SimulacionEvento::query()->where('ciclo_id', $ciclo->id)->first()->hora->format('Y-m-d H:i'))->toBe('2026-03-02 11:15');
    });
    // Fuera de la simulación la hora vuelve a ser la real.
    expect(abs(now()->getTimestamp() - time()))->toBeLessThan(5)->and(RelojNegocio::enSimulacion())->toBeFalse();
});

test('R1: una operación simulada nunca corre sin reloj iniciado', function () {
    $c = b1Corrida();
    ModoDemo::usar(function () {
        SimulacionReloj::query()->update(['instante' => null]);
        $r = EjecutorCiclo::ejecutar();
        expect($r['resultado'])->toBe('fallido')->and($r['error'])->toContain('reloj virtual no está iniciado')
            ->and(Venta::query()->count())->toBe(DB::connection(ModoDemo::CONEXION)->table('ventas')->count());
    });
});

test('R1: con el local cerrado el motor no genera operaciones; abierto, según el tiempo virtual', function () {
    b1Corrida(['inicio' => '2026-12-07T08:00', 'ritmo' => 'tiempo', 'operaciones_por_hora' => 60, 'velocidad' => 32]);
    ModoDemo::usar(function () {
        RelojVirtual::tick(1_000 * 60 * 1); // 32 min virtuales, cerrado (08:00 → 08:32)
        $p = PasoSimulacion::ejecutar(null);
        expect($p['ciclos'])->toBe([])->and(SimulacionReloj::actual()->credito)->toBe(0.0);
        RelojVirtual::tick(1_000 * 60); // 08:32 → 09:04: 4 min abiertos → 4 operaciones/h × ... = 4 × (60/60)
        $p = PasoSimulacion::ejecutar(null);
        expect(count($p['ciclos']))->toBe(4)
            ->and(SimulacionEvento::query()->where('codigo', 'calendario.apertura')->count())->toBe(1);
        foreach (SimulacionCiclo::query()->get() as $c) {
            $h = CarbonImmutable::instance($c->instante_virtual)->setTimezone(B1_ZONA);
            expect($h->format('H:i') >= '09:00' && $h->format('H:i') <= '09:04')->toBeTrue();
        }
    });
});

test('R1: los vencimientos programados se procesan en orden, una sola vez, al avanzar el calendario', function () {
    b1Corrida(['inicio' => '2026-12-07T10:00', 'escenario' => 'taller']);
    ModoDemo::usar(function () {
        foreach (range(1, 4) as $_) {
            EjecutorCiclo::ejecutar();
        }
        $orden = OrdenReparacion::query()->first();
        expect($orden)->not->toBeNull()
            ->and(SimulacionProgramado::query()->where('tipo', 'entrega_estimada')->where('sujeto_id', $orden->id)->count())->toBe(1);
        // Programar de nuevo el mismo hecho no lo duplica.
        ProgramadorEventos::programar('entrega_estimada', 'entrega:'.$orden->id, now()->addDay(), $orden);
        expect(SimulacionProgramado::query()->where('clave', 'entrega:'.$orden->id)->count())->toBe(1);

        $pendientes = SimulacionProgramado::query()->where('estado', 'pendiente')->count();
        $r = RelojVirtual::avanzar('semanas', 2);
        expect($r['vencimientos'])->toBe($pendientes)
            ->and(SimulacionProgramado::query()->where('estado', 'pendiente')->count())->toBe(0);
        // Ordenados por fecha: los eventos de vencimiento quedaron en orden de hora virtual.
        $horas = SimulacionEvento::query()->where('tipo', 'vencimiento')->orderBy('id')->pluck('hora')->map(fn ($h) => (string) $h)->all();
        $ordenadas = $horas;
        sort($ordenadas);
        expect($horas)->toBe($ordenadas);
        // Procesar otra vez no repite nada.
        expect(ProgramadorEventos::procesarHasta(now()->addYears(5)))->toBe(0);
        expect(SimulacionEvento::query()->where('codigo', 'reloj.avance')->value('resultado'))->toContain('vencimientos procesados: '.$pendientes);
    });
});

test('R1: la fecha estimada de entrega cuenta días laborales del calendario de la corrida', function () {
    b1Corrida(['inicio' => '2026-12-11T17:30', 'escenario' => 'taller', 'calendario' => b1Calendario(['feriados' => [['fecha' => '2026-12-14', 'motivo' => null]]])]);
    ModoDemo::usar(function () {
        EjecutorCiclo::ejecutar(null, CarbonImmutable::parse('2026-12-11 17:30', B1_ZONA)); // viernes
        $f = OrdenReparacion::query()->first()?->fecha_estimada;
        expect($f)->not->toBeNull();
        $dia = CarbonImmutable::parse($f, B1_ZONA);
        expect($dia->isSunday())->toBeFalse()->and($dia->format('Y-m-d'))->not->toBe('2026-12-14');
    });
});

test('R1: la duración prevista pausa la corrida al cumplirse', function () {
    b1Corrida(['inicio' => '2026-12-07T10:00', 'duracion_cantidad' => 1, 'duracion_unidad' => 'horas', 'velocidad' => 32]);
    ModoDemo::usar(function () {
        RelojVirtual::tick(10 * 60_000); // 5 h 20 min virtuales, tope 11:00
        expect(b1Instante()->format('H:i'))->toBe('11:00')->and(SimulacionReloj::actual()->estado)->toBe('pausado')
            ->and(SimulacionCorrida::activa()->estado)->toBe('pausada')
            ->and(SimulacionEvento::query()->where('codigo', 'corrida.duracion_cumplida')->exists())->toBeTrue()
            ->and(fn () => RelojVirtual::avanzar('horas', 2))->toThrow(ValidationException::class);
    });
});

test('R1: el reloj solo se reinicia si la corrida no tiene operaciones (no vuelve atrás con datos posteriores)', function () {
    b1Corrida(['inicio' => '2026-12-07T10:00']);
    ModoDemo::usar(function () {
        RelojVirtual::avanzar('horas', 2);
        RelojVirtual::controlar('reiniciar');
        expect(b1Instante()->format('H:i'))->toBe('10:00');
        EjecutorCiclo::ejecutar();
        expect(fn () => RelojVirtual::controlar('reiniciar'))->toThrow(ValidationException::class, 'punto de control');
    });
});

// ================================================================== R2 — corridas

test('R2: crear, iniciar, pausar, reanudar y finalizar una corrida; identificadores únicos; una activa a la vez', function () {
    $a = b1Corrida(['nombre' => 'Local diciembre', 'descripcion' => 'Prueba', 'velocidad' => 4]);
    expect($a->codigo)->toBe(sprintf('C-%04d', $a->id))->and($a->uuid)->toHaveLength(36)->and($a->estado)->toBe('en_curso');
    ModoDemo::usar(function () use ($a) {
        expect(fn () => Corridas::iniciar(Corridas::crear(['nombre' => 'Otra', 'inicio' => '2026-12-07T10:00', 'escenario' => 'jornada', 'velocidad' => 1,
            'operaciones_por_hora' => 30, 'ritmo' => 'ciclo'])))->toThrow(ValidationException::class, 'Ya hay una corrida activa');
        // La base también lo impide (columna «activa» única).
        $otra = SimulacionCorrida::query()->where('estado', 'preparada')->first();
        expect(fn () => $otra->forceFill(['activa' => true])->save())->toThrow(QueryException::class);

        Corridas::pausar($a);
        expect($a->fresh()->estado)->toBe('pausada')->and(SimulacionReloj::actual()->estado)->toBe('pausado');
        Corridas::reanudar($a);
        EjecutorCiclo::ejecutar();
        EjecutorCiclo::ejecutar();
        $c = Corridas::cerrar($a->fresh(), 'finalizada', null, 'Fin de la prueba');
        expect($c->estado)->toBe('finalizada')->and($c->activa)->toBeNull()->and($c->resultados['operaciones']['total'])->toBe(2)
            ->and(SimulacionReloj::actual()->estado)->toBe('detenido')->and(SimulacionReloj::actual()->corrida_id)->toBeNull();
        expect(fn () => Corridas::cerrar($c, 'cancelada'))->toThrow(ValidationException::class);
    });
});

test('R2: los eventos y resultados de dos corridas no se mezclan', function () {
    $a = b1Corrida(['nombre' => 'A', 'escenario' => 'mostrador']);
    ModoDemo::usar(function () use ($a) {
        foreach (range(1, 3) as $_) {
            EjecutorCiclo::ejecutar();
        }
        Corridas::cerrar($a, 'finalizada');
    });
    $b = b1Corrida(['nombre' => 'B', 'escenario' => 'taller']);
    ModoDemo::usar(function () use ($a, $b) {
        foreach (range(1, 2) as $_) {
            EjecutorCiclo::ejecutar();
        }
        expect(SimulacionCiclo::query()->where('corrida_id', $a->id)->count())->toBe(3)
            ->and(SimulacionCiclo::query()->where('corrida_id', $b->id)->count())->toBe(2)
            ->and(SimulacionEvento::query()->whereNull('corrida_id')->count())->toBe(0);
        $ra = ResultadosCorrida::vigentes($a->fresh());
        $rb = ResultadosCorrida::vigentes($b->fresh());
        expect($ra['operaciones']['total'])->toBe(3)->and($rb['operaciones']['total'])->toBe(2)
            ->and($ra['grupos']['ventas']['cantidad']['valor'])->toBeGreaterThan(0)
            ->and($rb['grupos']['ventas']['cantidad']['valor'])->toBe(0)
            ->and(collect($rb['pendientes'])->pluck('clave')->all())->toContain('rentabilidad');
        $cmp = ResultadosCorrida::comparar([$a->fresh(), $b->fresh()]);
        expect($cmp['corridas'])->toHaveCount(2)->and(collect($cmp['filas'])->firstWhere('texto', 'Ventas confirmadas')['valores'][1])->toBe(0);
    });
});

test('R2: el historial y el detalle se consultan sin modificar la corrida', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $a = b1Corrida(['nombre' => 'Histórica']);
    ModoDemo::usar(fn () => EjecutorCiclo::ejecutar());
    ModoDemo::usar(fn () => Corridas::cerrar($a, 'finalizada'));
    $antes = ModoDemo::usar(fn () => SimulacionCorrida::query()->find($a->id)->toArray());

    $this->actingAs($admin);
    $this->getJson('/panel/simulacion/corridas')->assertOk()->assertJsonPath('corridas.0.codigo', $a->codigo)->assertJsonPath('corridas.0.operaciones', 1);
    $this->getJson("/panel/simulacion/corridas/{$a->id}")->assertOk()->assertJsonPath('corrida.estado', 'finalizada')
        ->assertJsonPath('corrida.resultados.operaciones.total', 1);
    $this->getJson("/panel/simulacion/eventos?corrida_id={$a->id}&limite=5")->assertOk();
    expect(ModoDemo::usar(fn () => SimulacionCorrida::query()->find($a->id)->toArray()))->toEqual($antes);
});

test('R2: el panel crea e inicia una corrida y controla el reloj sin recargar', function () {
    $this->sinRolImplicito();
    $admin = e17Usuario('admin_programador');
    $admin->forceFill(['preferencias' => ['simulacion' => true]])->save();
    $this->actingAs($admin);
    $f = $this->getJson('/panel/simulacion/corridas/formulario')->assertOk()->json();
    expect($f['valores']['calendario']['semana'][1]['apertura'])->toBe('10:30');
    $r = $this->postJson('/panel/simulacion/corridas', array_merge($f['valores'], ['nombre' => 'Desde el panel', 'inicio' => '2026-12-07T11:00',
        'velocidad' => 4, 'iniciar' => true, 'iniciar_motor' => true]))->assertOk();
    expect($r->json('corrida.estado'))->toBe('en_curso')->and(LanzadorMotor::$lanzamientosFingidos)->toBe(1);
    $this->postJson('/panel/simulacion/reloj', ['accion' => 'velocidad', 'valor' => 16])->assertOk()->assertJsonPath('reloj.velocidad', 16);
    $this->postJson('/panel/simulacion/reloj', ['accion' => 'avanzar', 'unidad' => 'horas', 'cantidad' => 2])->assertOk()
        ->assertJsonPath('reloj.hora', '13:00:00');
    $this->postJson('/panel/simulacion/reloj', ['accion' => 'reiniciar'])->assertStatus(422);
    $this->getJson('/panel/simulacion')->assertOk()->assertJsonPath('corrida.nombre', 'Desde el panel')->assertJsonPath('reloj.local.abierto', true);
    $id = $r->json('corrida.id');
    $this->postJson("/panel/simulacion/corridas/{$id}/accion", ['accion' => 'finalizar'])->assertStatus(422); // sin confirmar
    $this->postJson("/panel/simulacion/corridas/{$id}/accion", ['accion' => 'finalizar', 'confirmacion' => 'CONFIRMAR'])->assertOk()
        ->assertJsonPath('corrida.estado', 'finalizada');
});

// ================================================================== R2 — puntos de control

test('R2: punto de control, recuperación íntegra en una corrida nueva y respaldo de seguridad', function () {
    $a = b1Corrida(['nombre' => 'Con puntos', 'escenario' => 'mostrador']);
    ModoDemo::usar(function () use ($a) {
        EjecutorCiclo::ejecutar();
        $p = PuntosControl::crear($a->fresh(), 'Después de una venta', 'Prueba');
        $ventasEnPunto = Venta::query()->count();
        $relojPunto = b1Instante()->format('Y-m-d H:i:s');
        expect($p->sha256)->toHaveLength(64)->and($p->resumen['tablas']['ventas'])->toBe($ventasEnPunto)->and(PuntosControl::verificar($p))->toBe([]);

        foreach (range(1, 3) as $_) {
            EjecutorCiclo::ejecutar();
        }
        RelojVirtual::avanzar('dias', 3);
        expect(Venta::query()->count())->toBeGreaterThan($ventasEnPunto);
        $eventosA = SimulacionEvento::query()->where('corrida_id', $a->id)->count();

        // Confirmación y corrida correctas son obligatorias.
        expect(fn () => PuntosControl::recuperar($p, $a->id, 'si'))->toThrow(ValidationException::class)
            ->and(fn () => PuntosControl::recuperar($p, $a->id + 99, PuntosControl::CONFIRMACION))->toThrow(ValidationException::class, 'no corresponde');

        $r = PuntosControl::recuperar($p, $a->id, PuntosControl::CONFIRMACION);
        $nueva = $r['corrida'];
        expect(Venta::query()->count())->toBe($ventasEnPunto)
            ->and(b1Instante()->format('Y-m-d H:i:s'))->toBe($relojPunto)
            ->and($nueva->activa)->toBeTrue()->and($nueva->estado)->toBe('pausada')->and($nueva->corrida_origen_id)->toBe($a->id)
            ->and($a->fresh()->estado)->toBe('finalizada') // la original no se borra: conserva sus resultados
            ->and(SimulacionEvento::query()->where('corrida_id', $a->id)->count())->toBeGreaterThanOrEqual($eventosA)
            ->and($r['seguridad']->tipo)->toBe('seguridad')
            ->and($r['mensaje'])->toContain('todas las tablas coinciden')
            ->and($p->fresh()->restauraciones)->toBe(1);

        // Se continúa desde el punto.
        Corridas::reanudar($nueva);
        EjecutorCiclo::ejecutar();
        expect(SimulacionCiclo::query()->where('corrida_id', $nueva->id)->count())->toBe(1);

        // Comparar puntos.
        $cmp = PuntosControl::comparar($p, $r['seguridad']);
        expect(collect($cmp['tablas'])->firstWhere('tabla', 'ventas')['diferencia'])->toBeGreaterThan(0);
    });
});

test('R2: un punto alterado, de otra corrida o con el motor vivo no se recupera y nada cambia', function () {
    $a = b1Corrida(['escenario' => 'mostrador']);
    ModoDemo::usar(function () use ($a) {
        EjecutorCiclo::ejecutar();
        $p = PuntosControl::crear($a->fresh(), 'Punto');
        EjecutorCiclo::ejecutar();
        $ventas = Venta::query()->count();

        // Motor vivo (latido reciente en SQLite).
        SimulacionMotor::query()->update(['estado' => 'corriendo', 'token' => 'x', 'latido_at' => now()->format('Y-m-d H:i:s.v')]);
        expect(fn () => PuntosControl::recuperar($p, $a->id, PuntosControl::CONFIRMACION))->toThrow(ValidationException::class, 'Detené el motor');
        SimulacionMotor::query()->update(['estado' => 'detenida', 'token' => null, 'latido_at' => null]);

        // Archivo alterado: la huella no coincide.
        file_put_contents(storage_path('app/'.$p->archivo), 'alterado');
        expect(PuntosControl::verificar($p))->not->toBe([])
            ->and(fn () => PuntosControl::recuperar($p, $a->id, PuntosControl::CONFIRMACION))->toThrow(ValidationException::class, 'huella')
            ->and(Venta::query()->count())->toBe($ventas)
            ->and(SimulacionPuntoControl::query()->where('tipo', 'seguridad')->count())->toBe(0);
    });
});

test('R2: los puntos automáticos se depuran solo hasta el límite; los manuales nunca', function () {
    config(['simulacion.puntos_automaticos_conservar' => 2]);
    $a = b1Corrida();
    ModoDemo::usar(function () use ($a) {
        PuntosControl::crear($a, 'Manual');
        foreach (range(1, 4) as $i) {
            PuntosControl::crear($a, "Auto {$i}", null, 'automatico');
        }
        expect(SimulacionPuntoControl::query()->where('tipo', 'automatico')->where('estado', 'disponible')->count())->toBe(2)
            ->and(SimulacionPuntoControl::query()->where('tipo', 'manual')->where('estado', 'disponible')->count())->toBe(1);
    });
});

// ================================================================== Seguridad

test('seguridad: corridas, reloj, avances, vencimientos y puntos no escriben nada en la base real', function () {
    $antes = b1HuellaReal();
    $a = b1Corrida(['escenario' => 'jornada']);
    ModoDemo::usar(function () use ($a) {
        foreach (range(1, 5) as $_) {
            EjecutorCiclo::ejecutar();
        }
        RelojVirtual::avanzar('semanas', 3);
        $p = PuntosControl::crear($a->fresh(), 'Seguridad');
        PuntosControl::recuperar($p, $a->id, PuntosControl::CONFIRMACION);
        Corridas::cerrar(SimulacionCorrida::activa(), 'finalizada');
    });
    expect(b1HuellaReal())->toBe($antes);
});

test('seguridad: fuera del modo simulación el panel del centro no opera', function () {
    $admin = e17Usuario('admin_programador');
    $this->actingAs($admin)->getJson('/panel/simulacion/corridas')->assertStatus(409);
    $this->actingAs($admin)->postJson('/panel/simulacion/reloj', ['accion' => 'pausar'])->assertStatus(409);
});
