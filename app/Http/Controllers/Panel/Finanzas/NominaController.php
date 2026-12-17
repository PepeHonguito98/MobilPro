<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\CostoLaboral;
use App\Models\GastoCategoria;
use App\Models\MedioPago;
use App\Models\Personal;
use App\Models\PersonalHora;
use App\Models\User;
use App\Support\Avatar\ModoAvatar;
use App\Support\Avatar\Personas;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\Etapa4Nomina;
use App\Support\Esquema\PersonalHoras;
use App\Support\Finanzas\CostoLaboralGestion;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\HorasPersonal;
use App\Support\Finanzas\JornadaLaboral;
use App\Support\Tesoreria\Bolsillo;
use App\Support\Tesoreria\Cuentas;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Personal: sueldos, horas trabajadas y costo laboral de gestión (plan maestro económico, etapa 4). Exige
 * «personal.gestionar» (Programador y socios); registrar y anular costos, además, sus permisos de Finanzas. No liquida sueldos.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class NominaController extends Controller
{
    public function index(Request $request): Response
    {
        $migrada = Etapa4Nomina::migrada();
        $conHoras = $migrada && PersonalHoras::migrada();
        $avatar = $migrada && ModoAvatar::activo($request->user());
        $hoy = now(CuentaCorriente::ZONA);
        $desde = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('desde')) ? (string) $request->query('desde') : $hoy->copy()->subMonths(2)->format('Y-m');
        $hasta = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('hasta')) ? (string) $request->query('hasta') : $hoy->format('Y-m');
        $opc = fn ($c) => $c->map(fn ($x) => ['valor' => (string) $x->id, 'texto' => $x->nombre])->values();

        return Inertia::render('Finanzas/Nomina', [
            'disponible' => $migrada,
            'filtros' => ['desde' => $desde, 'hasta' => $hasta],
            'resumen' => CostoLaboralGestion::resumen($desde, $hasta),
            'personal' => $migrada ? Personal::query()->orderByDesc('activo')->orderBy('nombre')->get()->map(fn (Personal $p) => self::persona($p, $hoy) + ($avatar ? ['registros' => Personas::registros($p)] : []))->values() : [],
            // Horas trabajadas y con qué se pagan. Null: la base no tiene la migración.
            'horas' => $conHoras ? HorasPersonal::paraMostrar() : null,
            'plata' => $conHoras ? ['cuentas' => Cuentas::enPesos(), 'socios' => Bolsillo::socios($request->user())] : null,
            'jornada' => ['dia' => JornadaLaboral::HORAS_DIA, 'semana' => JornadaLaboral::HORAS_SEMANA, 'mes' => JornadaLaboral::horasDelMes($hoy)],
            'hoy' => $hoy->format('Y-m-d'),
            'costos' => $migrada ? CostoLaboral::query()->with('persona:id,nombre')->orderByDesc('id')->limit(30)->get()->map(fn ($c) => [
                'id' => $c->id, 'persona' => $c->persona?->nombre, 'personal_id' => $c->personal_id, 'periodo' => $c->periodo, 'concepto' => $c->concepto, 'importe' => Dinero::normalizar((string) $c->getRawOriginal('importe')),
                'anulado' => $c->anulado_at !== null, 'motivo' => $c->anulacion_motivo,
            ])->values() : [],
            'usuarios' => User::query()->orderBy('name')->get(['id', 'name'])->map(fn ($u) => ['valor' => (string) $u->id, 'texto' => $u->name])->values(),
            'categorias' => $opc(GastoCategoria::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre'])),
            'medios' => collect(MedioPago::opciones())->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            // Cuenta de la que sale el pago (en pesos o en divisa) y las divisas con su valor cargado.
            'cuentas' => Cuentas::paraPago(),
            'divisas' => Divisas::opciones(),
            'periodo_actual' => $hoy->format('Y-m'),
            'demo' => Entorno::dePrueba(),
        ]);
    }

    public function personaStore(Request $request): RedirectResponse
    {
        CostoLaboralGestion::crearPersona((string) $request->input('nombre'), $request->input('puesto'), $request->filled('user_id') ? (int) $request->input('user_id') : null, $request->user(),
            $request->only('tipo', 'precio_hora', 'sueldo_mensual'));

        return back()->with('success', 'Persona agregada.');
    }

    public function personaUpdate(Request $request, Personal $persona): RedirectResponse
    {
        CostoLaboralGestion::actualizarPersona($persona, $request->only('nombre', 'puesto', 'user_id', 'tipo', 'precio_hora', 'sueldo_mensual'), $request->user());

        return back()->with('success', 'Ficha actualizada.');
    }

    public function horasStore(Request $request): RedirectResponse
    {
        HorasPersonal::cargar($request->only('personal_id', 'fecha', 'horas', 'nota'), $request->user());

        return back()->with('success', 'Horas cargadas.');
    }

    public function horasUpdate(Request $request, PersonalHora $hora): RedirectResponse
    {
        HorasPersonal::corregir($hora, $request->only('fecha', 'horas', 'nota'));

        return back()->with('success', 'Horas corregidas.');
    }

    public function horasAnular(Request $request, PersonalHora $hora): RedirectResponse
    {
        HorasPersonal::anular($hora, $request->user());

        return back()->with('success', 'Horas quitadas.');
    }

    public function horasPagar(Request $request): RedirectResponse
    {
        $ids = array_map('intval', $request->validate(['ids' => ['required', 'array', 'min:1', 'max:300'], 'ids.*' => ['integer']], ['ids.required' => 'Elegí qué horas se pagan.'])['ids']);
        $costo = HorasPersonal::pagar($ids, $request->only('origen', 'cuenta_origen_id', 'socio_id', 'modo'), $request->user());

        return back()->with('success', 'Horas pagadas: '.Dinero::formatear(Dinero::normalizar((string) $costo->getRawOriginal('importe'))).'.');
    }

    /** @return array<string, mixed> */
    private static function persona(Personal $p, CarbonInterface $mes): array
    {
        $datos = $p->getAttributes();
        $importe = fn (string $campo) => ($datos[$campo] ?? null) === null ? null : Dinero::normalizar($datos[$campo]);
        $tipo = $datos['tipo'] ?? 'empleado';

        return ['id' => $p->id, 'nombre' => $p->nombre, 'puesto' => $p->puesto, 'activo' => $p->activo, 'user_id' => $p->user_id, 'tipo' => $tipo,
            'precio_hora' => $importe('precio_hora'), 'sueldo_mensual' => $importe('sueldo_mensual'),
            'costos' => JornadaLaboral::costos($tipo, $importe('precio_hora'), $importe('sueldo_mensual'), $mes)];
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
