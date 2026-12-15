<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\CostoLaboral;
use App\Models\GastoCategoria;
use App\Models\MedioPago;
use App\Models\Personal;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\Etapa4Nomina;
use App\Support\Finanzas\CostoLaboralGestion;
use App\Support\Finanzas\Divisas;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/** Personal y costo laboral de gestión (plan maestro económico, etapa 4). No liquida sueldos. */
#[Middleware('auth')]
#[Middleware('verified')]
class NominaController extends Controller
{
    public function index(Request $request): Response
    {
        $migrada = Etapa4Nomina::migrada();
        $hoy = now(CuentaCorriente::ZONA);
        $desde = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('desde')) ? (string) $request->query('desde') : $hoy->copy()->subMonths(2)->format('Y-m');
        $hasta = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('hasta')) ? (string) $request->query('hasta') : $hoy->format('Y-m');
        $opc = fn ($c) => $c->map(fn ($x) => ['valor' => (string) $x->id, 'texto' => $x->nombre])->values();

        return Inertia::render('Finanzas/Nomina', [
            'disponible' => $migrada,
            'filtros' => ['desde' => $desde, 'hasta' => $hasta],
            'resumen' => CostoLaboralGestion::resumen($desde, $hasta),
            'personal' => $migrada ? Personal::query()->orderByDesc('activo')->orderBy('nombre')->get()->map(fn ($p) => ['id' => $p->id, 'nombre' => $p->nombre, 'puesto' => $p->puesto, 'activo' => $p->activo])->values() : [],
            'costos' => $migrada ? CostoLaboral::query()->with('persona:id,nombre')->orderByDesc('id')->limit(30)->get()->map(fn ($c) => [
                'id' => $c->id, 'persona' => $c->persona?->nombre, 'periodo' => $c->periodo, 'concepto' => $c->concepto, 'importe' => Dinero::normalizar((string) $c->getRawOriginal('importe')),
                'anulado' => $c->anulado_at !== null, 'motivo' => $c->anulacion_motivo,
            ])->values() : [],
            'usuarios' => User::query()->orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['valor' => (string) $u->id, 'texto' => $u->name])->values(),
            'categorias' => $opc(GastoCategoria::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre'])),
            'medios' => collect(MedioPago::opciones())->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            // Cuenta de la que sale el pago (en pesos o en divisa) y las divisas con su valor cargado.
            'cuentas' => Cuentas::paraPago(),
            'divisas' => Divisas::opciones(),
            'periodo_actual' => $hoy->format('Y-m'),
            'demo' => ModoDemo::activo(),
        ]);
    }

    public function personaStore(Request $request): RedirectResponse
    {
        CostoLaboralGestion::crearPersona((string) $request->input('nombre'), $request->input('puesto'), $request->filled('user_id') ? (int) $request->input('user_id') : null, $request->user());

        return back()->with('success', 'Persona agregada.');
    }

    public function personaActivo(Request $request, Personal $persona): RedirectResponse
    {
        CostoLaboralGestion::activar($persona, $request->boolean('activo'));

        return back()->with('success', 'Ficha actualizada.');
    }

    public function costoStore(Request $request): RedirectResponse
    {
        $d = $request->only('personal_id', 'periodo', 'concepto', 'importe', 'categoria_id', 'medio', 'observaciones', 'cuenta_financiera_id', 'importe_moneda', 'cotizacion');
        $d['importe'] = Dinero::desdeEntrada((string) ($d['importe'] ?? '')) ?? '0';
        CostoLaboralGestion::registrar($d, $request->user());

        return back()->with('success', 'Costo registrado y pagado como gasto.');
    }

    public function costoAnular(Request $request, CostoLaboral $costo): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:255']]);
        CostoLaboralGestion::anular($costo, $d['motivo'], $request->user());

        return back()->with('success', 'Costo anulado.');
    }
}
