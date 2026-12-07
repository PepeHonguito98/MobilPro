<?php

namespace App\Http\Controllers\Panel\Simulacion;

use App\Http\Controllers\Controller;
use App\Models\SimulacionClienteEspera;
use App\Models\SimulacionClienteHistorial;
use App\Models\SimulacionClienteVirtual;
use App\Models\SimulacionEmpleado;
use App\Models\SimulacionEscenario;
use App\Models\SimulacionIntervencion;
use App\Models\SimulacionReclamo;
use App\Models\SimulacionReloj;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Clientes\CatalogoClientes;
use App\Support\Simulacion\Clientes\ClientesVirtuales;
use App\Support\Simulacion\Escenarios\CatalogoEscenarios;
use App\Support\Simulacion\Escenarios\EconomiaSimulada;
use App\Support\Simulacion\Escenarios\Escenarios;
use App\Support\Simulacion\Intervenciones\Intervenciones;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Negocio simulado del Centro de simulación (bloque 3: R6 clientes virtuales, R7 escenarios
 * combinables, R8 intervención manual). Las rutas exigen «simulacion.usar» y todo actúa solo
 * con el modo simulación activo, sobre la base demo: no hay clientes, órdenes, pagos,
 * inventario ni contabilidad reales, y no se envía ningún mensaje.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class NegocioController extends Controller
{
    /** Estado actual del negocio, escenarios, intervenciones y catálogos. */
    public function estado(): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }

        return response()->json($this->datos());
    }

    // ---------------------------------------------------------------- Clientes y perfiles

    public function clientes(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $d = $request->validate(['buscar' => ['nullable', 'string', 'max:60'], 'estado' => ['nullable', Rule::in(array_keys(CatalogoClientes::ESTADOS))],
            'perfil' => ['nullable', 'integer'], 'origen' => ['nullable', Rule::in(['generado', 'manual'])], 'pagina' => ['nullable', 'integer', 'min:1']]);
        $q = SimulacionClienteVirtual::query()
            ->when($d['buscar'] ?? null, fn ($q, $b) => $q->where(fn ($q) => $q->where('nombre', 'like', "%{$b}%")->orWhere('apellido', 'like', "%{$b}%")->orWhere('codigo', 'like', "%{$b}%")))
            ->when($d['estado'] ?? null, fn ($q, $e) => $q->where('estado', $e))
            ->when($d['perfil'] ?? null, fn ($q, $p) => $q->where('perfil_id', $p))
            ->when($d['origen'] ?? null, fn ($q, $o) => $q->where('origen', $o));
        $total = (clone $q)->count();
        $pagina = (int) ($d['pagina'] ?? 1);
        $perfiles = $this->nombresPerfiles();
        $lista = $q->orderByRaw("case when estado = 'en_local' then 0 else 1 end")->orderByDesc('ultima_visita')->orderByDesc('id')
            ->forPage($pagina, 40)->get()->map(fn ($c) => ClientesVirtuales::paraMostrar($c, $perfiles))->values();

        return response()->json(['clientes' => $lista, 'total' => $total, 'pagina' => $pagina, 'paginas' => (int) max(1, ceil($total / 40))]);
    }

    /** Ficha de un cliente: rasgos, historial y reclamos. */
    public function cliente(int $cliente): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $c = SimulacionClienteVirtual::query()->findOrFail($cliente);
        $zona = Escenarios::zona();
        $hechos = CatalogoClientes::HECHOS;

        return response()->json([
            'cliente' => ClientesVirtuales::paraMostrar($c, $this->nombresPerfiles()),
            'historial' => SimulacionClienteHistorial::query()->where('cliente_virtual_id', $c->id)->orderByDesc('instante')->orderByDesc('id')->limit(200)->get()
                ->map(fn ($h) => ['id' => $h->id, 'instante' => $h->instante?->setTimezone($zona)->format('d/m/Y H:i'), 'tipo' => $h->tipo, 'texto' => $hechos[$h->tipo] ?? $h->tipo,
                    'detalle' => $h->detalle, 'importe' => $h->importe !== null ? (string) $h->importe : null, 'delta' => $h->satisfaccion_delta, 'satisfaccion' => $h->satisfaccion,
                    'corrida_id' => $h->corrida_id])->values(),
            'reclamos' => SimulacionReclamo::query()->where('cliente_virtual_id', $c->id)->orderByDesc('id')->limit(50)->get()
                ->map(fn ($x) => $this->reclamo($x))->values(),
        ]);
    }

    public function crearCliente(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $c = ClientesVirtuales::crear($request->all(), $request->user());

        return response()->json(['mensaje' => "Cliente virtual {$c->nombreCompleto()} ({$c->codigo}) creado.", 'cliente' => ClientesVirtuales::paraMostrar($c, $this->nombresPerfiles())]);
    }

    public function actualizarCliente(Request $request, int $cliente): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $c = ClientesVirtuales::actualizar(SimulacionClienteVirtual::query()->findOrFail($cliente), $request->all(), $request->user());

        return response()->json(['mensaje' => "Cambios de {$c->nombreCompleto()} guardados.", 'cliente' => ClientesVirtuales::paraMostrar($c, $this->nombresPerfiles())]);
    }

    public function perfiles(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $n = ClientesVirtuales::guardarPerfiles((array) $request->input('perfiles', []), $request->user());

        return response()->json(['mensaje' => "Perfiles guardados ({$n})."] + $this->datos());
    }

    // ---------------------------------------------------------------- Escenarios

    public function crearEscenario(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $e = Escenarios::crear($request->all(), $request->user());

        return response()->json(['mensaje' => "Escenario «{$e->nombre}» creado".($e->activo ? ' y activado.' : ' (inactivo).')] + $this->datos());
    }

    public function actualizarEscenario(Request $request, int $escenario): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $e = Escenarios::actualizar($this->escenarioEditable($escenario), $request->all(), $request->user());

        return response()->json(['mensaje' => "Escenario «{$e->nombre}» guardado."] + $this->datos());
    }

    public function estadoEscenario(Request $request, int $escenario): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $d = $request->validate(['activo' => ['required', 'boolean']]);
        $mensaje = Escenarios::cambiarEstado($this->escenarioEditable($escenario), (bool) $d['activo'], $request->user());

        return response()->json(['mensaje' => $mensaje] + $this->datos());
    }

    // ---------------------------------------------------------------- Intervenciones

    public function intervenir(Request $request): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $r = Intervenciones::registrar($request->only(['tipo', 'parametros', 'motivo', 'cuando', 'ejecutar_en', 'repeticion']), $request->user());

        return response()->json(['mensaje' => $r['mensaje'], 'intervencion' => Intervenciones::paraMostrar($r['intervencion'])] + $this->datos());
    }

    public function cancelarIntervencion(Request $request, int $intervencion): JsonResponse
    {
        if ($r = $this->noDisponible()) {
            return $r;
        }
        $d = $request->validate(['motivo' => ['nullable', 'string', 'max:255']]);
        $mensaje = Intervenciones::cancelar(SimulacionIntervencion::query()->findOrFail($intervencion), $request->user(), $d['motivo'] ?? null);

        return response()->json(['mensaje' => $mensaje] + $this->datos());
    }

    // ---------------------------------------------------------------- Datos

    private function datos(): array
    {
        $reloj = SimulacionReloj::actual();
        $ahora = $reloj->instante ? CarbonImmutable::instance($reloj->instante)->utc() : null;
        $corridaId = $reloj->corrida_id;
        $estado = $ahora ? Escenarios::estado($ahora, $corridaId) : null;
        $ref = $ahora ?? CarbonImmutable::instance(RelojNegocio::real());
        $escenarios = SimulacionEscenario::query()->where(fn ($q) => $q->whereNull('corrida_id')->when($corridaId, fn ($q) => $q->orWhere('corrida_id', $corridaId)))
            ->orderByDesc('activo')->orderByDesc('prioridad')->orderByDesc('id')->limit(100)->get();
        $enLocal = SimulacionClienteEspera::query()->whereIn('estado', ['esperando', 'atendiendo'])->get();
        $vistos = SimulacionClienteVirtual::query()->whereIn('estado', ['activo', 'en_local']);

        return [
            'ahora' => $ahora?->setTimezone(Escenarios::zona())->format('Y-m-d\TH:i'),
            'corrida_id' => $corridaId,
            'negocio' => [
                'factores' => $estado['factores'] ?? CatalogoEscenarios::NEUTROS,
                'resumen' => $estado['resumen'] ?? [],
                'condiciones' => $estado['condiciones'] ?? [],
                'conflictos' => $estado['conflictos'] ?? [],
                'vigentes' => $estado['escenarios'] ?? [],
                'clientes' => [
                    'esperando' => $enLocal->where('estado', 'esperando')->count(),
                    'atendiendo' => $enLocal->where('estado', 'atendiendo')->count(),
                    'por_motivo' => $enLocal->where('estado', 'esperando')->countBy(fn ($e) => $e->motivo ?? $e->tipo)->all(),
                    'activos' => (clone $vistos)->count(),
                    'total' => SimulacionClienteVirtual::query()->count(),
                    'perdidos' => SimulacionClienteVirtual::query()->where('estado', 'perdido')->count(),
                    'satisfaccion' => ($s = (clone $vistos)->avg('satisfaccion')) !== null ? round((float) $s, 1) : null,
                    'fidelidad' => ($f = (clone $vistos)->avg('fidelidad')) !== null ? round((float) $f, 1) : null,
                ],
                'reclamos' => [
                    'abiertos' => SimulacionReclamo::query()->whereIn('estado', ['abierto', 'atendiendo'])->count(),
                    'recientes' => SimulacionReclamo::query()->orderByDesc('id')->limit(8)->get()->map(fn ($x) => $this->reclamo($x))->values(),
                ],
                'economia' => $corridaId ? EconomiaSimulada::totales($corridaId) : null,
            ],
            'escenarios' => $escenarios->map(fn ($e) => Escenarios::paraMostrar($e, $ref))->values(),
            'programadas' => $corridaId ? SimulacionIntervencion::query()->where('corrida_id', $corridaId)->where('estado', 'programada')
                ->orderBy('ejecutar_en')->orderBy('id')->limit(100)->get()->map(fn ($i) => Intervenciones::paraMostrar($i))->values() : [],
            'intervenciones' => SimulacionIntervencion::query()->whereIn('estado', ['ejecutada', 'cancelada', 'fallida'])
                ->when($corridaId, fn ($q) => $q->where('corrida_id', $corridaId))->orderByDesc('updated_at')->orderByDesc('id')->limit(60)->get()
                ->map(fn ($i) => Intervenciones::paraMostrar($i))->values(),
            'perfiles' => collect(ClientesVirtuales::perfiles())->map(fn ($p) => ['id' => $p->id, 'clave' => $p->clave, 'nombre' => $p->nombre, 'descripcion' => $p->descripcion,
                'peso' => $p->peso, 'activo' => $p->activo, 'rasgos' => $p->rasgos])->values(),
            'empleados' => SimulacionEmpleado::query()->where('estado_laboral', '!=', 'inactivo')->orderBy('apellido')->get()
                ->map(fn ($e) => ['id' => $e->id, 'nombre' => $e->nombreCompleto(), 'rol' => $e->rol])->values(),
            'catalogo' => [
                'condiciones' => CatalogoEscenarios::paraFormulario(),
                'clientes' => CatalogoClientes::paraFormulario(),
                'intervenciones' => Intervenciones::paraFormulario(),
                'estados_intervencion' => collect(Intervenciones::ESTADOS)->map(fn ($t, $k) => ['valor' => $k, 'texto' => $t])->values(),
            ],
        ];
    }

    private function reclamo(SimulacionReclamo $x): array
    {
        $zona = Escenarios::zona();
        $c = SimulacionClienteVirtual::query()->find($x->cliente_virtual_id);

        return ['id' => $x->id, 'tipo' => $x->tipo, 'motivo' => $x->motivo, 'estado' => $x->estado, 'cliente' => $c?->nombreCompleto(), 'cliente_id' => $x->cliente_virtual_id,
            'creado' => $x->creado?->setTimezone($zona)->format('d/m/Y H:i'), 'resuelto' => $x->resuelto?->setTimezone($zona)->format('d/m/Y H:i'), 'resultado' => $x->resultado];
    }

    /** @return array<int, string> */
    private function nombresPerfiles(): array
    {
        return collect(ClientesVirtuales::perfiles())->mapWithKeys(fn ($p) => [$p->id => $p->nombre])->all();
    }

    /** Los escenarios temporales de una intervención se manejan con intervenciones (no se editan como configuración). */
    private function escenarioEditable(int $id): SimulacionEscenario
    {
        $e = SimulacionEscenario::query()->findOrFail($id);
        abort_if($e->origen === 'intervencion' && $e->corrida_id !== SimulacionReloj::actual()->corrida_id, 404);

        return $e;
    }

    private function noDisponible(): ?JsonResponse
    {
        if (! ModoDemo::activo()) {
            return response()->json(['message' => 'El modo simulación no está activo.'], 409);
        }
        if (! Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_intervenciones')) {
            return response()->json(['message' => 'Falta aplicar la migración de clientes virtuales, escenarios e intervenciones (bloque 3) en la base de demostración.'], 503);
        }

        return null;
    }
}
