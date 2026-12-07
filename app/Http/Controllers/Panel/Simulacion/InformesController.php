<?php

namespace App\Http\Controllers\Panel\Simulacion;

use App\Http\Controllers\Controller;
use App\Models\SimulacionCorrida;
use App\Models\SimulacionReloj;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Espectador\Espectador;
use App\Support\Simulacion\Informes\InformeCorrida;
use App\Support\Simulacion\Informes\PeriodoInforme;
use App\Support\Simulacion\Personal\CatalogoPersonal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Informes (R9) y espectador (R10) del Centro de simulación. Todo es de SOLO LECTURA sobre la
 * base demo: ningún método escribe ni consulta información comercial real. Las rutas exigen
 * «simulacion.usar».
 */
#[Middleware('auth')]
#[Middleware('verified')]
class InformesController extends Controller
{
    /** Informe de una corrida para un período y filtros. */
    public function informe(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $d = $request->validate([
            'corrida_id' => ['nullable', 'integer'], 'desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d'],
            'empleado_id' => ['nullable', 'integer'], 'cliente_virtual_id' => ['nullable', 'integer'], 'producto' => ['nullable', 'string', 'max:40'],
            'servicio' => ['nullable', 'string', 'max:120'], 'escenario_id' => ['nullable', 'integer'],
        ]);
        $corridas = SimulacionCorrida::query()->where('estado', '!=', 'preparada')->orderByDesc('id')->limit(100)->get(['id', 'codigo', 'nombre', 'estado']);
        $id = $d['corrida_id'] ?? (SimulacionReloj::leer()->corrida_id ?? $corridas->first()?->id);
        if ($id === null) {
            return response()->json(['corridas' => [], 'informe' => null, 'opciones' => null]);
        }
        $c = SimulacionCorrida::query()->findOrFail($id);
        $p = PeriodoInforme::de($c, $d['desde'] ?? null, $d['hasta'] ?? null);

        return response()->json([
            'corridas' => $corridas->map(fn ($x) => ['id' => $x->id, 'codigo' => $x->codigo, 'nombre' => $x->nombre, 'estado' => $x->estado])->values(),
            'informe' => InformeCorrida::generar($c, $p, array_intersect_key($d, array_flip(['empleado_id', 'cliente_virtual_id', 'producto', 'servicio', 'escenario_id']))),
            'opciones' => InformeCorrida::opciones($c),
        ]);
    }

    /** Vista general de todos los empleados (ahora o en un momento anterior). */
    public function espectador(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }

        $tipos = collect(Espectador::TAREAS)->map(fn ($t, $k) => ['valor' => $k, 'texto' => CatalogoPersonal::TAREAS[$k]['texto'] ?? $t['verbo']])->values();

        return response()->json((new Espectador($this->momento($request)))->general() + ['tipos' => $tipos]);
    }

    public function espectadorEmpleado(Request $request, int $empleado): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }

        return response()->json((new Espectador($this->momento($request)))->empleado($empleado));
    }

    public function espectadorHistorial(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $f = $request->validate([
            'empleado_id' => ['nullable', 'integer'], 'corrida_id' => ['nullable', 'integer'], 'desde' => ['nullable', 'date_format:Y-m-d'], 'hasta' => ['nullable', 'date_format:Y-m-d'],
            'tipo' => ['nullable', Rule::in(array_keys(Espectador::TAREAS))], 'resultado' => ['nullable', Rule::in(['completada', 'rechazada', 'error', 'ayuda', 'decision', 'en_curso'])],
            'pagina' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json((new Espectador)->historial($f));
    }

    public function espectadorActividad(Request $request, int $tarea): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }

        return response()->json((new Espectador($this->momento($request)))->reconstruccion($tarea));
    }

    private function momento(Request $request): ?string
    {
        return $request->validate(['momento' => ['nullable', 'date_format:Y-m-d\TH:i']])['momento'] ?? null;
    }

    private function noDisponible(): ?JsonResponse
    {
        if (! ModoDemo::activo()) {
            return response()->json(['message' => 'El modo simulación no está activo.'], 409);
        }
        if (! Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_corridas')) {
            return response()->json(['message' => 'Falta aplicar las migraciones del simulador en la base de demostración.'], 503);
        }

        return null;
    }
}
