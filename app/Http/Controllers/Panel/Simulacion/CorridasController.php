<?php

namespace App\Http\Controllers\Panel\Simulacion;

use App\Http\Controllers\Controller;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionPuntoControl;
use App\Models\SimulacionReloj;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Corridas\PuntosControl;
use App\Support\Simulacion\Corridas\ResultadosCorrida;
use App\Support\Simulacion\Informes\ComparacionCorridas;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\SupervisorMotor;
use App\Support\Simulacion\Simulador;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Centro de simulación (bloque 1, etapa R2): corridas, historial, resultados, comparación
 * y puntos de control. Ruta y servicios exigen el permiso «simulacion.usar»; todo actúa
 * solo con el modo simulación activo (base demo verificada).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class CorridasController extends Controller
{
    private const POR_PAGINA = 15;

    /** La página completa (las secciones se cargan y actualizan por separado). */
    /** R11: pestañas del Centro, en orden. La elegida viaja en ?pestana= y sobrevive a la recarga. */
    public const PESTANAS = ['general', 'empleados', 'clientes', 'escenarios', 'tiempo', 'espectador', 'estadisticas', 'historial', 'puntos'];

    public function centro(Request $request): Response
    {
        $activa = ModoDemo::activo();
        $motivo = null;
        if (! $activa) {
            $motivo = 'inactiva';
        } else {
            try {
                if (! Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_corridas')) {
                    $motivo = 'sin_migracion';
                }
            } catch (\Throwable) {
                // La base de demostración no existe o no responde.
                $motivo = 'sin_demo';
            }
        }
        $pestana = $request->query('pestana');

        return Inertia::render('Simulacion/Centro', [
            'disponible' => $motivo === null,
            'activa' => $activa,
            'motivo' => $motivo,
            'pestana' => is_string($pestana) && in_array($pestana, self::PESTANAS, true) ? $pestana : 'general',
        ]);
    }

    /** Historial paginado (las más recientes primero). */
    public function index(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $datos = $request->validate(['pagina' => ['nullable', 'integer', 'min:1'], 'estado' => ['nullable', Rule::in(array_keys(SimulacionCorrida::ESTADOS))]]);
        $q = SimulacionCorrida::query()->when($datos['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))->orderByDesc('id');
        $total = (clone $q)->count();
        $pagina = (int) ($datos['pagina'] ?? 1);
        $corridas = $q->skip(($pagina - 1) * self::POR_PAGINA)->take(self::POR_PAGINA)->get();

        return response()->json([
            'corridas' => $corridas->map(function (SimulacionCorrida $c) {
                $d = Corridas::paraMostrar($c);
                $res = $c->cerrada() && is_array($c->resultados) ? $c->resultados : null;
                $d['principales'] = $res ? [
                    'ventas' => $res['grupos']['ventas']['cantidad']['valor'] ?? 0,
                    'importe' => $res['grupos']['ventas']['importe']['valor'] ?? '0.00',
                    'entregas' => $res['grupos']['reparaciones']['entregadas']['valor'] ?? 0,
                ] : null;

                return $d;
            })->values(),
            'pagina' => $pagina, 'paginas' => max(1, (int) ceil($total / self::POR_PAGINA)), 'total' => $total,
            'estados' => SimulacionCorrida::ESTADOS,
        ]);
    }

    /** Valores iniciales del formulario de corrida nueva. */
    public function formulario(): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }

        return response()->json([
            'valores' => Corridas::valoresIniciales(),
            'escenarios' => collect(Simulador::ESCENARIOS)->map(fn ($x, $k) => ['valor' => $k, 'texto' => $x['texto'], 'descripcion' => $x['descripcion']])->values(),
            'velocidades' => SimulacionReloj::VELOCIDADES,
            'duraciones' => array_keys(Corridas::DURACIONES),
            'zona' => SimulacionReloj::actual()->zona,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $c = Corridas::crear($request->except(['iniciar', 'iniciar_motor']), $request->user());
        $mensaje = "Corrida {$c->codigo} creada.";
        if ($request->boolean('iniciar')) {
            $mensaje .= ' '.$this->iniciarCorrida($c, $request->boolean('iniciar_motor', true), $request);
        }

        return response()->json(['mensaje' => $mensaje, 'corrida' => Corridas::paraMostrar($c->fresh())]);
    }

    /** Detalle de una corrida (solo lectura): configuración, resultados y puntos de control. */
    public function show(int $corrida): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $c = SimulacionCorrida::query()->findOrFail($corrida);

        return response()->json([
            'corrida' => Corridas::paraMostrar($c, true),
            'puntos' => $c->puntos()->orderByDesc('id')->limit(100)->get()->map(fn ($p) => PuntosControl::paraMostrar($p))->values(),
        ]);
    }

    public function accion(Request $request, int $corrida): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $datos = $request->validate([
            'accion' => ['required', Rule::in(['iniciar', 'pausar', 'reanudar', 'finalizar', 'cancelar'])],
            'motivo' => ['nullable', 'string', 'max:255'],
            'iniciar_motor' => ['boolean'],
            'confirmacion' => [Rule::requiredIf(in_array($request->input('accion'), ['finalizar', 'cancelar'], true)), 'nullable', 'in:CONFIRMAR'],
        ], ['confirmacion.required' => 'Confirmá la acción escribiendo CONFIRMAR.', 'confirmacion.in' => 'Confirmá la acción escribiendo CONFIRMAR.']);
        $c = SimulacionCorrida::query()->findOrFail($corrida);
        $u = $request->user();
        $mensaje = match ($datos['accion']) {
            'iniciar' => $this->iniciarCorrida($c, (bool) ($datos['iniciar_motor'] ?? true), $request),
            'pausar' => tap("Corrida {$c->codigo} en pausa.", fn () => Corridas::pausar($c, $u)),
            'reanudar' => tap("Corrida {$c->codigo} reanudada.", fn () => Corridas::reanudar($c, $u)),
            'finalizar' => $this->cerrar($c, 'finalizada', $datos['motivo'] ?? null, $request),
            'cancelar' => $this->cerrar($c, 'cancelada', $datos['motivo'] ?? null, $request),
        };

        return response()->json(['mensaje' => $mensaje, 'corrida' => Corridas::paraMostrar($c->fresh(), true)]);
    }

    /** Comparación de 2 a 4 corridas (estructura preparada para los informes de R9). */
    public function comparar(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $datos = $request->validate(['ids' => ['required', 'array', 'min:2', 'max:6'], 'ids.*' => ['integer', 'distinct'], 'equivalente' => ['nullable', 'boolean']]);
        $corridas = SimulacionCorrida::query()->whereIn('id', $datos['ids'])->get()->sortBy(fn ($c) => array_search($c->id, $datos['ids']))->values()->all();
        if (count($corridas) !== count($datos['ids'])) {
            throw ValidationException::withMessages(['ids' => 'Alguna de las corridas no existe.']);
        }

        // Bloque 4 (R9): comparación avanzada (períodos equivalentes, diferencias, advertencias).
        return response()->json(ResultadosCorrida::comparar($corridas) + [
            'avanzada' => ComparacionCorridas::comparar($corridas, $request->boolean('equivalente', true)),
        ]);
    }

    // ------------------------------------------------------------------ Puntos de control

    public function crearPunto(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $datos = $request->validate(['corrida_id' => ['required', 'integer'], 'nombre' => ['required', 'string', 'max:120'], 'descripcion' => ['nullable', 'string', 'max:2000']]);
        $c = SimulacionCorrida::query()->findOrFail($datos['corrida_id']);
        try {
            $p = PuntosControl::crear($c, $datos['nombre'], $datos['descripcion'] ?? null, 'manual', $request->user());
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['punto' => 'No se pudo crear el punto de control: '.mb_substr($e->getMessage(), 0, 300)]);
        }

        return response()->json(['mensaje' => "Punto de control «{$p->nombre}» creado.", 'punto' => PuntosControl::paraMostrar($p)]);
    }

    public function verificarPunto(int $punto): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $p = SimulacionPuntoControl::query()->findOrFail($punto);
        $problemas = PuntosControl::verificar($p);

        return response()->json([
            'punto' => PuntosControl::paraMostrar($p),
            'integro' => $problemas === [],
            'problemas' => $problemas,
            'motor_detenido' => SupervisorMotor::procesoVivo() === false,
            'corrida_activa' => SimulacionCorrida::activa()?->codigo,
            'confirmacion' => PuntosControl::CONFIRMACION,
        ]);
    }

    public function compararPuntos(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $datos = $request->validate(['a' => ['required', 'integer'], 'b' => ['required', 'integer', 'different:a']]);

        return response()->json(PuntosControl::comparar(SimulacionPuntoControl::query()->findOrFail($datos['a']), SimulacionPuntoControl::query()->findOrFail($datos['b'])));
    }

    public function recuperarPunto(Request $request, int $punto): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $datos = $request->validate(['corrida_id' => ['required', 'integer'], 'confirmacion' => ['required', 'string']],
            ['confirmacion.required' => 'Para recuperar el punto, escribí '.PuntosControl::CONFIRMACION.'.']);
        $p = SimulacionPuntoControl::query()->findOrFail($punto);
        try {
            $r = PuntosControl::recuperar($p, (int) $datos['corrida_id'], $datos['confirmacion'], $request->user());
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            // La recuperación es una sola transacción: si falló, los datos quedaron como estaban.
            throw ValidationException::withMessages(['punto' => 'No se pudo recuperar el punto (no se modificaron los datos): '.mb_substr($e->getMessage(), 0, 400)]);
        }

        return response()->json(['mensaje' => $r['mensaje'], 'corrida' => Corridas::paraMostrar($r['corrida'])]);
    }

    // ------------------------------------------------------------------ Ayudas

    private function iniciarCorrida(SimulacionCorrida $c, bool $iniciarMotor, Request $request): string
    {
        Corridas::iniciar($c, $request->user());
        $mensaje = "Corrida {$c->codigo} iniciada (reloj en ".RelojVirtual::texto($c->fresh()->inicio_virtual, SimulacionReloj::actual()->zona).').';
        if (config('simulacion.puntos_automaticos', true)) {
            try {
                PuntosControl::crear($c->fresh(), 'Inicio de la corrida', 'Punto automático al iniciar.', 'automatico', $request->user());
            } catch (Throwable $e) {
                $mensaje .= ' No se pudo crear el punto inicial: '.mb_substr($e->getMessage(), 0, 200);
            }
        }
        if ($iniciarMotor && SupervisorMotor::procesoVivo() !== true) {
            $r = ControlMotor::iniciar($request->user());
            $mensaje .= ' '.$r['mensaje'];
        }

        return $mensaje;
    }

    private function cerrar(SimulacionCorrida $c, string $estado, ?string $motivo, Request $request): string
    {
        // Punto final antes de cerrar (permite continuar esta corrida más adelante).
        $extra = '';
        if ($estado === 'finalizada' && $c->activa && config('simulacion.puntos_automaticos', true)) {
            try {
                PuntosControl::crear($c, 'Fin de la corrida', 'Punto automático al finalizar.', 'automatico', $request->user());
            } catch (Throwable $e) {
                $extra = ' No se pudo crear el punto final: '.mb_substr($e->getMessage(), 0, 200);
            }
        }
        Corridas::cerrar($c, $estado, $request->user(), $motivo);
        // Sin corrida activa el motor no tiene trabajo: se detiene.
        if (SupervisorMotor::procesoVivo() === true) {
            ControlMotor::detener($request->user(), 'La corrida '.$c->codigo.' se '.($estado === 'finalizada' ? 'finalizó' : 'canceló'));
            $extra .= ' El motor se está deteniendo.';
        }

        return "Corrida {$c->codigo} ".($estado === 'finalizada' ? 'finalizada' : 'cancelada').'. Sus resultados quedaron guardados.'.$extra;
    }

    private function noDisponible(): ?JsonResponse
    {
        if (! ModoDemo::activo()) {
            return response()->json(['message' => 'El modo simulación no está activo.'], 409);
        }
        if (! Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_corridas')) {
            return response()->json(['message' => 'Falta aplicar la migración del reloj virtual y las corridas (bloque 1) en la base de demostración.'], 503);
        }

        return null;
    }
}
