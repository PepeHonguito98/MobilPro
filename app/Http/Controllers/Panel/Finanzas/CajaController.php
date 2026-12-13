<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\CajaMovimiento;
use App\Models\CuentaFinanciera;
use App\Models\MedioPago;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Estadisticas\Periodo;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Indicadores;
use App\Support\Finanzas\Informes;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Caja (etapa 19A): el libro de movimientos de dinero con filtros por fecha, usuario, medio
 * y tipo; saldos por medio; ingresos, ajustes y transferencias manuales; anulación por
 * reversión. Los cobros, devoluciones, gastos y pagos se corrigen desde su propio módulo.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class CajaController extends Controller
{
    public function index(Request $request): Response
    {
        [$desde, $hasta] = Periodo::desdeRequest($request);
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $filtros = [
            'desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d'),
            'medio' => (string) $request->query('medio', ''), 'tipo' => array_key_exists((string) $request->query('tipo'), Caja::TIPOS) ? (string) $request->query('tipo') : '',
            'usuario' => (string) (int) $request->query('usuario', 0) === '0' ? '' : (string) (int) $request->query('usuario'),
        ];
        $q = CajaMovimiento::query()->with(['usuario:id,name', 'reversion:id,revierte_id'])->whereBetween('fecha', [$ini, $fin])
            ->when($filtros['medio'] === 'sin', fn ($w) => $w->whereNull('medio'))
            ->when($filtros['medio'] !== '' && $filtros['medio'] !== 'sin', fn ($w) => $w->where('medio', $filtros['medio']))
            ->when($filtros['tipo'] !== '', fn ($w) => $w->where('tipo', $filtros['tipo']))
            ->when($filtros['usuario'] !== '', fn ($w) => $w->where('user_id', (int) $filtros['usuario']));
        $totales = (clone $q)->selectRaw('SUM(CASE WHEN sentido > 0 THEN importe ELSE 0 END) AS entradas, SUM(CASE WHEN sentido < 0 THEN importe ELSE 0 END) AS salidas')->first();

        $cuentas = Etapa1Tesoreria::migrada() ? CuentaFinanciera::query()->pluck('nombre', 'id') : collect();

        return Inertia::render('Finanzas/Caja', [
            'filtros' => $filtros,
            'movimientos' => $q->orderByDesc('fecha')->orderByDesc('id')->paginate(40)->withQueryString()->through(fn (CajaMovimiento $m) => [
                'id' => $m->id, 'fecha' => $m->fecha->format('d/m/Y H:i'), 'tipo' => $m->tipo, 'tipo_texto' => $m->textoTipo(),
                'sentido' => $m->sentido, 'importe' => Dinero::normalizar($m->getRawOriginal('importe')), 'medio' => MedioPago::nombre($m->medio),
                'concepto' => $m->concepto, 'observaciones' => $m->observaciones, 'usuario' => $m->usuario?->name, 'estado' => $m->estado(),
                'cuenta' => ($m->getAttributes()['cuenta_financiera_id'] ?? null) === null ? null : ($cuentas[$m->cuenta_financiera_id] ?? null),
                'historico' => (bool) $m->historico, 'anulable' => in_array($m->tipo, Tesoreria::MANUALES, true) && $m->estado() === 'vigente',
            ]),
            'totales' => ['entradas' => Dinero::normalizar((string) ($totales->entradas ?? '0')), 'salidas' => Dinero::normalizar((string) ($totales->salidas ?? '0'))],
            'saldos' => Informes::saldosPorMedio(now(CuentaCorriente::ZONA)->format('Y-m-d H:i:s')),
            'opciones' => [
                'medios' => collect(MedioPago::opciones())->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
                // Etapa 1: cuentas financieras activas (con su medio) para elegir en un ingreso o ajuste.
                'cuentas' => collect(Cuentas::listar(true))->map(fn ($c) => ['valor' => (string) $c['id'], 'texto' => $c['nombre'], 'medio' => $c['medio']])->values(),
                'tipos' => collect(Caja::TIPOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t['texto']])->values(),
                'usuarios' => User::query()->whereIn('id', CajaMovimiento::query()->select('user_id')->distinct())->orderBy('name')->get(['id', 'name'])
                    ->map(fn ($u) => ['valor' => (string) $u->id, 'texto' => $u->name])->values(),
            ],
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'demo' => ModoDemo::activo(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in(['ingreso', 'ajuste', 'transferencia'])],
            'cuenta_financiera_id' => ['nullable', 'integer'],
            'importe' => ['required', 'string', 'max:20'],
            'medio' => ['required', 'string'],
            'medio_destino' => ['nullable', 'string'],
            'sentido' => ['nullable', 'integer', Rule::in([1, -1])],
            'concepto' => ['required_unless:tipo,transferencia', 'nullable', 'string', 'max:190'],
            'observaciones' => ['nullable', 'string', 'max:500'],
            'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ], ['concepto.required_unless' => 'Indicá el concepto.']);
        $d['importe'] = Dinero::desdeEntrada($d['importe']) ?? '0';
        $d['concepto'] ??= 'Transferencia';
        match ($d['tipo']) {
            'ingreso' => Tesoreria::ingreso($d, $request->user()),
            'ajuste' => Tesoreria::ajuste($d + ['sentido' => $d['sentido'] ?? 1], $request->user()),
            'transferencia' => Tesoreria::transferencia($d, $request->user()),
        };

        return back()->with('success', 'Movimiento registrado en la caja.');
    }

    public function anular(Request $request, CajaMovimiento $movimiento): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        Tesoreria::anularManual($movimiento, $d['motivo'], $request->user());

        return back()->with('success', 'Movimiento anulado: quedó la reversión en la caja.');
    }
}
