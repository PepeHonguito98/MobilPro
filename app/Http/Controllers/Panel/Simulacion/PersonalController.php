<?php

namespace App\Http\Controllers\Panel\Simulacion;

use App\Http\Controllers\Controller;
use App\Models\SimulacionClienteEspera;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEmpleadoTarea;
use App\Models\SimulacionJornada;
use App\Models\SimulacionReloj;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Personal\CatalogoPersonal;
use App\Support\Simulacion\Personal\Empleados;
use App\Support\Simulacion\Personal\Nomina;
use App\Support\Simulacion\Personal\Personal;
use App\Support\Simulacion\Personal\UsuariosVirtuales;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Personal virtual del Centro de simulación (bloque 2: R3 empleados, R4 comportamiento,
 * R5 nómina). Las rutas exigen «simulacion.usar» y todo actúa solo con el modo simulación
 * activo: los modelos están fijados a la conexión demo, la base real no se toca.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class PersonalController extends Controller
{
    /** Plantel, configuración, situación actual y catálogos. */
    public function estado(): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }

        return response()->json($this->datos());
    }

    public function configurar(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $p = Personal::configurar($request->only(['activo', 'config']), $request->user());

        return response()->json(['mensaje' => $request->has('activo')
            ? ($p->activo ? 'Modo empleados encendido: las operaciones las hacen los empleados virtuales.' : 'Modo empleados apagado: el simulador vuelve a operar por escenario.')
            : 'Configuración del personal guardada.'] + $this->datos());
    }

    public function accion(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $d = $request->validate(['accion' => ['required', Rule::in(['pausar', 'reanudar', 'ejemplo'])]]);
        $mensaje = match ($d['accion']) {
            'pausar' => Personal::pausar($request->user()),
            'reanudar' => Personal::reanudar($request->user()),
            'ejemplo' => 'Se cargó el plantel de ejemplo ('.Empleados::plantelEjemplo($request->user()).' empleados). Revisá y ajustá sueldos y horarios.',
        };

        return response()->json(['mensaje' => $mensaje] + $this->datos());
    }

    public function store(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $e = Empleados::crear($request->all(), $request->user());

        return response()->json(['mensaje' => "Empleado virtual {$e->nombreCompleto()} creado."] + $this->datos());
    }

    public function update(Request $request, int $empleado): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $e = Empleados::actualizar(SimulacionEmpleado::query()->findOrFail($empleado), $request->all(), $request->user());

        return response()->json(['mensaje' => "Cambios de {$e->nombreCompleto()} guardados."] + $this->datos());
    }

    public function estadoLaboral(Request $request, int $empleado): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $d = $request->validate(['estado' => ['required', Rule::in(array_keys(CatalogoPersonal::ESTADOS))]]);
        $mensaje = Empleados::cambiarEstado(SimulacionEmpleado::query()->findOrFail($empleado), $d['estado'], $request->user());

        return response()->json(['mensaje' => $mensaje] + $this->datos());
    }

    /** Detalle de un empleado: tareas, jornadas y liquidación del período. */
    public function show(Request $request, int $empleado): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $e = SimulacionEmpleado::query()->findOrFail($empleado);
        $corrida = $this->corrida($request);
        $zona = Nomina::zona();
        $ahora = SimulacionReloj::actual()->instante ? CarbonImmutable::instance(SimulacionReloj::actual()->instante) : null;
        $periodo = $request->validate(['periodo' => ['nullable', 'date_format:Y-m']])['periodo'] ?? ($ahora?->setTimezone($zona)->format('Y-m'));
        $tareas = $corrida ? SimulacionEmpleadoTarea::query()->where('corrida_id', $corrida->id)->where('empleado_id', $e->id)->orderByDesc('id')->limit(40)->get() : collect();
        $jornadas = $corrida ? SimulacionJornada::query()->where('corrida_id', $corrida->id)->where('empleado_id', $e->id)->orderByDesc('fecha')->limit(40)->get() : collect();
        $liquidacion = $corrida && $periodo ? Nomina::liquidacion($e, $periodo, $corrida->id, false) : null;

        return response()->json([
            'empleado' => Empleados::paraMostrar($e, $corrida?->id, $ahora),
            'corrida' => $corrida ? ['id' => $corrida->id, 'codigo' => $corrida->codigo] : null,
            'tareas' => $tareas->map(fn (SimulacionEmpleadoTarea $t) => [
                'id' => $t->id, 'tipo' => CatalogoPersonal::TAREAS[$t->tipo]['texto'] ?? $t->tipo, 'estado' => $t->estado, 'referencia' => $t->datos['referencia'] ?? null,
                'inicio' => $t->inicio?->toIso8601String(), 'fin' => $t->fin?->toIso8601String(), 'minutos' => $t->minutos_reales ?? $t->minutos_estimados,
                'error' => $t->con_error, 'detectado' => $t->error_detectado, 'intervencion' => $t->requiere_intervencion, 'resultado' => $t->resultado,
                'importe' => $t->importe !== null ? (string) $t->importe : null,
            ])->values(),
            'jornadas' => $jornadas->map(fn (SimulacionJornada $j) => [
                'fecha' => $j->fecha->format('Y-m-d'), 'estado' => $j->estado, 'asistencia' => CatalogoPersonal::ASISTENCIAS[$j->asistencia] ?? $j->asistencia,
                'clave' => $j->asistencia, 'entrada' => $j->entrada?->setTimezone($zona)->format('H:i'), 'salida' => ($j->salida ?? $j->salida_prevista)?->setTimezone($zona)->format('H:i'),
                'minutos_trabajados' => $j->minutos_trabajados, 'minutos_extra' => $j->minutos_extra, 'minutos_tarde' => $j->minutos_tarde, 'tareas' => $j->tareas,
                'errores' => $j->errores, 'total' => (string) $j->total,
            ])->values(),
            'liquidacion' => $liquidacion,
        ]);
    }

    /** Nómina y costos laborales por período (mes virtual) o rango, por empleado y total. */
    public function nomina(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $d = $request->validate(['periodo' => ['nullable', 'date_format:Y-m'], 'desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'empleado' => ['nullable', 'integer']]);
        $corrida = $this->corrida($request);
        if ($corrida === null) {
            return response()->json(['corrida' => null, 'periodos' => [], 'costos' => null, 'liquidaciones' => []]);
        }
        $periodos = SimulacionJornada::query()->where('corrida_id', $corrida->id)->orderBy('fecha')->pluck('fecha')
            ->map(fn ($f) => CarbonImmutable::instance($f)->format('Y-m'))->unique()->values()->all();
        $periodo = $d['periodo'] ?? null;
        [$desde, $hasta] = $periodo ? [$periodo.'-01', CarbonImmutable::parse($periodo.'-01')->endOfMonth()->format('Y-m-d')] : [$d['desde'] ?? null, $d['hasta'] ?? null];
        $costos = Nomina::costos($corrida->id, $desde, $hasta, $d['empleado'] ?? null);
        $liquidaciones = [];
        if ($periodo) {
            $cerrado = CarbonImmutable::parse($periodo.'-01', Nomina::zona())->endOfMonth() < (SimulacionReloj::actual()->instante ?? now());
            foreach (SimulacionEmpleado::query()->whereIn('id', collect($costos['empleados'])->pluck('empleado_id'))->get() as $e) {
                $liquidaciones[] = ['empleado_id' => $e->id, 'nombre' => $e->nombreCompleto()] + Nomina::liquidacion($e, $periodo, $corrida->id, $cerrado);
            }
        }

        return response()->json(['corrida' => ['id' => $corrida->id, 'codigo' => $corrida->codigo, 'nombre' => $corrida->nombre], 'periodos' => $periodos,
            'periodo' => $periodo, 'costos' => $costos, 'liquidaciones' => $liquidaciones]);
    }

    private function datos(): array
    {
        $reloj = SimulacionReloj::actual();
        $ahora = $reloj->instante ? CarbonImmutable::instance($reloj->instante) : null;
        $corridaId = $reloj->corrida_id;
        $empleados = SimulacionEmpleado::query()->orderByRaw("case when estado_laboral = 'inactivo' then 1 else 0 end")->orderBy('apellido')->orderBy('nombre')->get();
        $recientes = $corridaId ? SimulacionEmpleadoTarea::query()->where('corrida_id', $corridaId)->whereIn('estado', ['completada', 'fallida'])
            ->orderByDesc('fin')->orderByDesc('id')->limit(12)->get() : collect();
        $nombres = $empleados->mapWithKeys(fn ($e) => [$e->id => $e->nombreCompleto()]);

        return [
            'personal' => Personal::paraMostrar(),
            'empleados' => $empleados->map(fn ($e) => Empleados::paraMostrar($e, $corridaId, $ahora))->values(),
            'catalogo' => CatalogoPersonal::paraFormulario(),
            'situacion' => [
                'esperando' => SimulacionClienteEspera::query()->where('estado', 'esperando')->count(),
                'atendiendo' => SimulacionClienteEspera::query()->where('estado', 'atendiendo')->count(),
                'intervenciones' => SimulacionEmpleadoTarea::query()->where('estado', 'intervencion')->count(),
                'en_curso' => SimulacionEmpleadoTarea::query()->where('estado', 'en_curso')->count(),
            ],
            // S9: tareas que ningún empleado activo puede hacer (capacidad o permiso de MobilPro).
            'sin_cobertura' => UsuariosVirtuales::sinCobertura(),
            'recientes' => $recientes->map(fn ($t) => [
                'id' => $t->id, 'empleado' => $nombres[$t->empleado_id] ?? '—', 'tipo' => CatalogoPersonal::TAREAS[$t->tipo]['texto'] ?? $t->tipo, 'estado' => $t->estado,
                'referencia' => $t->datos['referencia'] ?? null, 'fin' => $t->fin?->toIso8601String(), 'minutos' => $t->minutos_reales, 'error' => $t->con_error,
                'resultado' => $t->resultado,
            ])->values(),
        ];
    }

    private function corrida(Request $request): ?SimulacionCorrida
    {
        $id = $request->integer('corrida') ?: SimulacionReloj::actual()->corrida_id;

        return $id ? SimulacionCorrida::query()->find($id) : SimulacionCorrida::query()->orderByDesc('id')->first();
    }

    private function noDisponible(): ?JsonResponse
    {
        if (! ModoDemo::activo()) {
            return response()->json(['message' => 'El modo simulación no está activo.'], 409);
        }
        if (! Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_empleados')) {
            return response()->json(['message' => 'Falta aplicar la migración de empleados virtuales y nómina (bloque 2) en la base de demostración.'], 503);
        }

        return null;
    }
}
