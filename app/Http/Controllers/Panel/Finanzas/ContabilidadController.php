<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\Ajuste;
use App\Models\Asiento;
use App\Models\CuentaContable;
use App\Models\PeriodoContable;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Estadisticas\Periodo;
use App\Support\Finanzas\Conciliacion;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Contabilidad (etapa 19E): libro diario, libro mayor, sumas y saldos, plan de cuentas y
 * períodos. Criterios de gestión interna: no es un sistema contable certificado ni fiscal.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class ContabilidadController extends Controller
{
    public const VISTAS = ['diario', 'mayor', 'balance', 'conciliacion', 'cuentas', 'periodos'];

    public function index(Request $request): Response
    {
        [$desde, $hasta] = Periodo::desdeRequest($request);
        $d = $desde->format('Y-m-d');
        $h = $hasta->format('Y-m-d');
        $vista = in_array($request->query('vista'), self::VISTAS, true) ? (string) $request->query('vista') : 'diario';
        $cuentaId = (int) $request->query('cuenta', 0);
        // Etapa 21.5: solo lectura (los asientos se generan al confirmar operaciones).
        $cuentas = CuentaContable::query()->orderBy('codigo')->get();
        $hoyCerrado = Contabilidad::periodoCerrado(now(CuentaCorriente::ZONA)->format('Y-m'));

        return Inertia::render('Finanzas/Contabilidad', [
            'filtros' => ['desde' => $d, 'hasta' => $h, 'vista' => $vista, 'cuenta' => $cuentaId > 0 ? (string) $cuentaId : ''],
            'diario' => $vista === 'diario' ? Asiento::query()->with(['lineas.cuenta:id,codigo,nombre', 'usuario:id,name', 'reversion:id,numero,revierte_id', 'revertido:id,numero'])
                ->whereBetween('fecha', [Contabilidad::desdeEfectivo($d), $h.' 23:59:59'])->orderByDesc('numero')->paginate(25)->withQueryString()->through(fn (Asiento $a) => [
                    'id' => $a->id, 'numero' => $a->numero, 'fecha' => $a->fecha->format('d/m/Y'), 'descripcion' => $a->descripcion, 'tipo' => $a->tipo,
                    'tipo_texto' => Asiento::TIPOS[$a->tipo] ?? $a->tipo, 'total' => Dinero::normalizar((string) $a->getRawOriginal('total')),
                    'usuario' => $a->usuario?->name, 'revertido_por' => $a->reversion?->numero, 'revierte' => $a->revertido?->numero,
                    'revertible' => ! in_array($a->tipo, ['reversion', 'apertura'], true) && $a->reversion === null && ! $hoyCerrado,
                    'lineas' => $a->lineas->map(fn ($l) => ['cuenta' => "{$l->cuenta?->codigo} {$l->cuenta?->nombre}", 'debe' => Dinero::normalizar((string) $l->getRawOriginal('debe')),
                        'haber' => Dinero::normalizar((string) $l->getRawOriginal('haber')), 'detalle' => $l->detalle])->all(),
                ]) : null,
            'mayor' => $vista === 'mayor' && $cuentaId > 0 && $cuentas->contains('id', $cuentaId) ? Contabilidad::mayor($cuentaId, $d, $h) : null,
            'balance' => $vista === 'balance' ? Contabilidad::sumasYSaldos($d, $h) : null,
            'resultado' => $vista === 'balance' ? Contabilidad::resultado($d, $h) : null,
            'cuentas' => $cuentas->map(fn (CuentaContable $c) => ['id' => $c->id, 'codigo' => $c->codigo, 'nombre' => $c->nombre, 'tipo' => $c->tipo,
                'tipo_texto' => CuentaContable::TIPOS[$c->tipo] ?? $c->tipo, 'imputable' => (bool) $c->imputable, 'activa' => (bool) $c->activa, 'sistema' => (bool) $c->sistema])->values(),
            'periodos' => $vista === 'periodos' ? self::periodos() : null,
            // Etapa 21.9: conciliación de cuentas corrientes con «Clientes» (al día de hoy, sin período).
            'conciliacion' => $vista === 'conciliacion' ? Conciliacion::clientes() : null,
            'cargos_manuales' => ((array) Ajuste::leer('contabilidad', []))['cuenta_cargos_manuales'] ?? null,
            'pendientes' => Contabilidad::pendientesDeSincronizar(),
            'fallo_sincronizacion' => Contabilidad::ultimoFallo(), // etapa 21.5
            'tipos_cuenta' => collect(CuentaContable::TIPOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            'hoy' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
        ]);
    }

    /** Asiento manual (partida doble). */
    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'descripcion' => ['required', 'string', 'min:5', 'max:255'],
            'lineas' => ['required', 'array', 'min:2', 'max:30'],
            'lineas.*.cuenta_id' => ['required', 'integer'],
            'lineas.*.debe' => ['nullable', 'string', 'max:20'],
            'lineas.*.haber' => ['nullable', 'string', 'max:20'],
            'lineas.*.detalle' => ['nullable', 'string', 'max:255'],
        ]);
        $lineas = [];
        foreach ($d['lineas'] as $i => $l) {
            $debe = filled($l['debe'] ?? null) ? Dinero::desdeEntrada($l['debe']) : '0';
            $haber = filled($l['haber'] ?? null) ? Dinero::desdeEntrada($l['haber']) : '0';
            if ($debe === null || $haber === null) {
                throw ValidationException::withMessages(["lineas.{$i}" => 'Importe inválido.']);
            }
            $lineas[] = [(int) $l['cuenta_id'], $debe, $haber, $l['detalle'] ?? null];
        }
        $a = Contabilidad::registrar($lineas, $d['fecha'], trim($d['descripcion']), 'manual', $request->user());

        return back()->with('success', "Asiento N.º {$a->numero} registrado.");
    }

    public function revertir(Request $request, Asiento $asiento): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:255']]);
        $r = Contabilidad::revertir($asiento, $d['motivo'], $request->user());

        return back()->with('success', "Asiento revertido con el N.º {$r->numero}.");
    }

    public function sincronizar(Request $request): RedirectResponse
    {
        $r = Contabilidad::sincronizarConCandado($request->user());
        if ($r === null) {
            return back()->with('success', 'Ya hay una sincronización en curso: en unos segundos los asientos van a estar al día.');
        }

        return back()->with('success', $r['creados'] === 0 ? 'La contabilidad ya estaba al día.' : "Se generaron {$r['creados']} asientos automáticos."
            .($r['en_periodo_cerrado'] > 0 ? " {$r['en_periodo_cerrado']} operaciones quedaron fuera por caer en períodos cerrados." : ''));
    }

    /**
     * Etapa 21.9: contrapartida contable de los cargos y ajustes manuales de cuenta corriente.
     * Vacío = sin asiento (criterio vigente). Al elegirla, la próxima sincronización asienta
     * los cargos manuales existentes y los nuevos (salvo los de períodos cerrados).
     */
    public function cargosManuales(Request $request): RedirectResponse
    {
        $d = $request->validate(['codigo' => ['nullable', 'string', Rule::exists('cuentas_contables', 'codigo')
            ->where('imputable', true)->where('activa', true)->whereIn('tipo', ['ingreso', 'egreso'])]],
            ['codigo.exists' => 'Elegí una cuenta imputable y activa de ingresos o egresos.']);
        Contabilidad::guardarCuentaCargosManuales($d['codigo'] ?? null, $request->user());

        return back()->with('success', filled($d['codigo'] ?? null)
            ? 'Cuenta elegida: los cargos manuales se asientan en la próxima sincronización.'
            : 'Los cargos manuales de cuenta corriente vuelven a quedar sin asiento.');
    }

    public function cuentaStore(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'codigo' => ['required', 'string', 'max:20', 'regex:/^\d+(\.\d+)*$/', Rule::unique('cuentas_contables', 'codigo')],
            'nombre' => ['required', 'string', 'min:3', 'max:120'],
            'tipo' => ['required', Rule::in(array_keys(CuentaContable::TIPOS))],
            'imputable' => ['required', 'boolean'],
        ], ['codigo.regex' => 'Usá números separados por puntos (por ejemplo 5.2.20).', 'codigo.unique' => 'Ya existe una cuenta con ese código.']);
        CuentaContable::create($d + ['activa' => true, 'sistema' => false]);

        return back()->with('success', 'Cuenta agregada al plan.');
    }

    public function cuentaUpdate(Request $request, CuentaContable $cuenta): RedirectResponse
    {
        $d = $request->validate(['nombre' => ['required', 'string', 'min:3', 'max:120'], 'activa' => ['required', 'boolean']]);
        if ($cuenta->sistema && ! $d['activa']) {
            throw ValidationException::withMessages(['activa' => 'Las cuentas del sistema no se desactivan: los asientos automáticos las usan.']);
        }
        $cuenta->update($d);
        Contabilidad::olvidarCuentas();

        return back()->with('success', 'Cuenta actualizada.');
    }

    public function cerrar(Request $request): RedirectResponse
    {
        $d = $request->validate(['periodo' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'], 'observaciones' => ['nullable', 'string', 'max:500']]);
        Contabilidad::cerrarPeriodo($d['periodo'], $request->user(), $d['observaciones'] ?? null);

        return back()->with('success', "Período {$d['periodo']} cerrado: ya no admite asientos.");
    }

    public function reabrir(Request $request): RedirectResponse
    {
        $d = $request->validate(['periodo' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'], 'motivo' => ['required', 'string', 'max:500']]);
        Contabilidad::reabrirPeriodo($d['periodo'], $request->user(), $d['motivo']);

        return back()->with('success', "Período {$d['periodo']} reabierto.");
    }

    /** Últimos 18 meses con su estado y cantidad de asientos. */
    private static function periodos(): array
    {
        $hoy = now(CuentaCorriente::ZONA)->startOfMonth();
        $guardados = PeriodoContable::query()->with('cerradoPor:id,name')->get()->keyBy('periodo');
        $cantidades = Asiento::query()->selectRaw('periodo, COUNT(*) AS n')->groupBy('periodo')->pluck('n', 'periodo');
        $res = [];
        for ($i = 0; $i < 18; $i++) {
            $p = $hoy->subMonths($i)->format('Y-m');
            $g = $guardados[$p] ?? null;
            $res[] = ['periodo' => $p, 'estado' => $g?->estado ?? 'abierto', 'asientos' => (int) ($cantidades[$p] ?? 0), 'en_curso' => $i === 0,
                'cerrado_por' => $g?->cerradoPor?->name, 'cerrado_at' => $g?->cerrado_at?->format('d/m/Y H:i'), 'observaciones' => $g?->observaciones];
        }

        return $res;
    }
}
