<?php

namespace App\Http\Controllers\Panel\Simulacion;

use App\Http\Controllers\Controller;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionEstado;
use App\Models\SimulacionEvento;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\ReinicioDemo;
use App\Support\Simulacion\Corridas\Corridas;
use App\Support\Simulacion\Motor\ControlMotor;
use App\Support\Simulacion\Motor\SupervisorMotor;
use App\Support\Simulacion\Simulador;
use App\Support\Simulacion\Tiempo\RelojVirtual;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Panel del simulador (etapas R0–R2): VISOR y CONTROL del motor de servidor, del reloj
 * virtual y de la corrida activa. El navegador ya
 * no ejecuta pasos: consulta el estado (contrastado con el proceso real) y los eventos
 * nuevos, y manda órdenes (iniciar, pausar, reanudar, detener) que el motor obedece.
 *
 * Solo responde con el modo simulación activo (pedido ya pasado a la base demo); si no,
 * 409. Ruta y servicio exigen el permiso «simulacion.usar».
 */
#[Middleware('auth')]
#[Middleware('verified')]
class SimulacionController extends Controller
{
    private const EVENTOS_POR_PAGINA = 30;

    public function estado(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $despues = $request->integer('despues_id') ?: null;
        $q = SimulacionEvento::query()->orderByDesc('id')->limit($despues ? 50 : self::EVENTOS_POR_PAGINA);
        if ($despues) {
            $q->where('id', '>', $despues);
        }
        if ($corrida = $request->integer('corrida_id')) {
            $q->where('corrida_id', $corrida);
        }

        return response()->json($this->respuesta($q->get()->all(), $despues === null));
    }

    /** Historial paginado hacia atrás (eventos anteriores a `antes_id`). */
    public function eventos(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $datos = $request->validate(['antes_id' => ['nullable', 'integer', 'min:1'], 'limite' => ['nullable', 'integer', 'min:1', 'max:100'],
            'corrida_id' => ['nullable', 'integer', 'min:1'], 'tipo' => ['nullable', 'string', 'max:15']]);
        $limite = (int) ($datos['limite'] ?? self::EVENTOS_POR_PAGINA);
        $eventos = SimulacionEvento::query()
            ->when($datos['antes_id'] ?? null, fn ($q, $id) => $q->where('id', '<', $id))
            ->when($datos['corrida_id'] ?? null, fn ($q, $id) => $q->where('corrida_id', $id))
            ->when($datos['tipo'] ?? null, fn ($q, $t) => $q->where('tipo', $t))
            ->orderByDesc('id')->limit($limite + 1)->get();

        return response()->json([
            'eventos' => $eventos->take($limite)->map(fn (SimulacionEvento $e) => Simulador::paraMostrar($e))->values(),
            'hay_mas' => $eventos->count() > $limite,
        ]);
    }

    public function control(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $datos = $request->validate([
            'accion' => ['required', Rule::in(['iniciar', 'pausar', 'reanudar', 'detener', 'reiniciar', 'escenario', 'intervalo'])],
            'valor' => ['nullable', 'string', 'max:30'],
            // Etapa 21: reiniciar borra los datos de la demo; se confirma escribiendo REINICIAR.
            'confirmacion' => ['exclude_unless:accion,reiniciar', 'required', 'in:REINICIAR'],
        ], ['confirmacion.required' => 'Para reiniciar, escribí REINICIAR.', 'confirmacion.in' => 'Para reiniciar, escribí REINICIAR.']);
        $usuario = $request->user();

        $error = false;
        $mensaje = match ($datos['accion']) {
            'iniciar' => (function () use ($usuario, &$error) {
                $r = ControlMotor::iniciar($usuario);
                $error = ! empty($r['error']);

                return $r['mensaje'];
            })(),
            'pausar' => tap('Motor en pausa.', fn () => ControlMotor::pausar($usuario)),
            'reanudar' => (function () use ($usuario, &$error) {
                $r = ControlMotor::reanudar($usuario);
                $error = ! empty($r['error']);

                return $r['mensaje'];
            })(),
            'detener' => tap('Deteniendo el motor…', fn () => ControlMotor::detener($usuario)),
            'reiniciar' => tap('Simulación reiniciada.', fn () => ControlMotor::reiniciar($usuario)),
            'escenario' => tap('Escenario actualizado.', fn () => ControlMotor::escenario((string) $datos['valor'], $usuario)),
            'intervalo' => tap('Intervalo actualizado.', fn () => ControlMotor::intervalo((int) $datos['valor'], $usuario)),
        };

        return response()->json(['mensaje' => $mensaje, 'error' => $error] + $this->respuesta(SimulacionEvento::query()->orderByDesc('id')->limit(self::EVENTOS_POR_PAGINA)->get()->all(), true));
    }

    /** Etapa R1: controles del reloj virtual (sin recargar la página). */
    public function reloj(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $datos = $request->validate([
            'accion' => ['required', Rule::in(['iniciar', 'pausar', 'reanudar', 'detener', 'reiniciar', 'velocidad', 'avanzar'])],
            'valor' => ['nullable', 'integer'],
            'unidad' => ['exclude_unless:accion,avanzar', 'required', Rule::in(array_keys(RelojVirtual::UNIDADES))],
            'cantidad' => ['exclude_unless:accion,avanzar', 'required', 'integer', 'min:1'],
            'confirmacion' => ['exclude_unless:accion,reiniciar', 'required', 'in:REINICIAR'],
        ], ['confirmacion.required' => 'Para reiniciar el reloj, escribí REINICIAR.', 'confirmacion.in' => 'Para reiniciar el reloj, escribí REINICIAR.']);
        $usuario = $request->user();
        $mensaje = match ($datos['accion']) {
            'velocidad' => tap('Velocidad: ×'.(int) $datos['valor'].'.', fn () => RelojVirtual::velocidad((int) $datos['valor'], $usuario)),
            'avanzar' => RelojVirtual::avanzar($datos['unidad'], (int) $datos['cantidad'], $usuario)['mensaje'],
            default => RelojVirtual::controlar($datos['accion'], $usuario),
        };

        return response()->json(['mensaje' => $mensaje] + $this->respuesta(SimulacionEvento::query()->orderByDesc('id')->limit(self::EVENTOS_POR_PAGINA)->get()->all(), true));
    }

    /** Etapa 21: qué borraría «Reiniciar simulación» (solo lee). */
    public function reinicio(): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }

        return response()->json(ReinicioDemo::resumen());
    }

    private function noDisponible(): ?JsonResponse
    {
        if (! ModoDemo::activo()) {
            return response()->json(['message' => 'El modo simulación no está activo.'], 409);
        }
        if (! Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_motor')) {
            return response()->json(['message' => 'Falta aplicar la migración del motor de simulación (etapa R0) en la base de demostración.'], 503);
        }
        if (! Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_corridas')) {
            return response()->json(['message' => 'Falta aplicar la migración del reloj virtual y las corridas (bloque 1: R1–R2) en la base de demostración.'], 503);
        }

        return null;
    }

    /** @param  SimulacionEvento[]  $eventos */
    private function respuesta(array $eventos, bool $completo): array
    {
        $e = SimulacionEstado::actual();
        $motor = SupervisorMotor::diagnostico();
        $corrida = SimulacionCorrida::activa();

        return [
            'motor' => $motor,
            'reloj' => RelojVirtual::estado(in_array($motor['salud'], ['funcionando'], true)),
            'corrida' => $corrida ? Corridas::paraMostrar($corrida) : null,
            'simulacion' => ['escenario' => $e->escenario, 'reloj' => $e->reloj?->format('d/m H:i'), 'pasos' => $e->pasos],
            'escenarios' => collect(Simulador::ESCENARIOS)->map(fn ($x, $k) => ['valor' => $k, 'texto' => $x['texto'], 'descripcion' => $x['descripcion']])->values(),
            'intervalos' => config('simulacion.intervalos_permitidos'),
            'completo' => $completo, // true: la lista reemplaza a la anterior; false: son solo los nuevos
            'eventos' => array_map(fn (SimulacionEvento $ev) => Simulador::paraMostrar($ev), $eventos),
        ];
    }
}
