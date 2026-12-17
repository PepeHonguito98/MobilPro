<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\CajaMovimiento;
use App\Models\MedioPago;
use App\Models\RetiroCaja;
use App\Models\User;
use App\Models\Venta;
use App\Support\Avatar\CuentasFinancieras;
use App\Support\Avatar\Huerfanos;
use App\Support\Avatar\ModoAvatar;
use App\Support\Avatar\MovimientosCaja;
use App\Support\Avatar\Papelera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\DivisasDinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Esquema\EtapaBCaja;
use App\Support\Esquema\RetirosMercaderia;
use App\Support\Estadisticas\Periodo;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Indicadores;
use App\Support\Finanzas\Informes;
use App\Support\Finanzas\ResumenCaja;
use App\Support\Finanzas\Tesoreria;
use App\Support\Tesoreria\Bolsillo;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Jornadas;
use App\Support\Tesoreria\Retiros;
use App\Support\Ventas\HistorialVentas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
            'anulados' => $request->boolean('anulados') ? '1' : '',
            'cuenta' => self::filtroCuenta($request),
        ];
        $conCuentas = Etapa1Tesoreria::migrada();
        // MODO AVATAR: todos los registros, uno por uno, con eliminar y recuperar. Vista normal: resumen y solo lo vigente.
        $avatar = ModoAvatar::activo($request->user());
        $q = CajaMovimiento::query()->with(['usuario:id,name', 'reversion:id,revierte_id'])->whereBetween('fecha', [$ini, $fin])
            ->when($filtros['medio'] === 'sin', fn ($w) => $w->whereNull('medio'))
            ->when($filtros['medio'] !== '' && $filtros['medio'] !== 'sin', fn ($w) => $w->where('medio', $filtros['medio']))
            ->when($filtros['tipo'] !== '', fn ($w) => $w->where('tipo', $filtros['tipo']))
            ->when($filtros['usuario'] !== '', fn ($w) => $w->where('user_id', (int) $filtros['usuario']))
            ->when($conCuentas && $filtros['cuenta'] === 'sin', fn ($w) => $w->whereNull('cuenta_financiera_id'))
            ->when($conCuentas && ! in_array($filtros['cuenta'], ['', 'sin'], true), fn ($w) => $w->where('cuenta_financiera_id', (int) $filtros['cuenta']));
        // Totales en pesos (sin el dinero en divisa) y, aparte, los de cada divisa en su moneda.
        $totales = DivisasDinero::soloPesos(clone $q)->selectRaw('SUM(CASE WHEN sentido > 0 THEN importe ELSE 0 END) AS entradas, SUM(CASE WHEN sentido < 0 THEN importe ELSE 0 END) AS salidas')->first();
        $totalesDivisas = ! DivisasDinero::migrada() ? [] : (clone $q)->whereNotNull('moneda')
            ->selectRaw('moneda, SUM(CASE WHEN sentido > 0 THEN importe_moneda ELSE 0 END) AS entradas, SUM(CASE WHEN sentido < 0 THEN importe_moneda ELSE 0 END) AS salidas')
            ->groupBy('moneda')->orderBy('moneda')->get()
            ->map(fn ($r) => ['moneda' => (string) $r->moneda, 'entradas' => Dinero::normalizar((string) $r->entradas), 'salidas' => Dinero::normalizar((string) $r->salidas)])->all();
        // Lo anulado se compensa con su reversión: en la vista normal no se lista, salvo que se pida.
        $q->when(! $avatar && $filtros['anulados'] === '', fn ($w) => $w->where('tipo', '!=', 'reversion')->whereDoesntHave('reversion'));

        // Cobros de órdenes eliminadas (papelera) o inexistentes: se marcan para que no pasen por ingresos normales.
        $sinOrden = Huerfanos::ids();
        // Cuentas con su color y saldo actual (tarjetas de arriba y distintivo de cada movimiento).
        $cuentas = $conCuentas ? collect(Cuentas::listar(conInterna: true))->keyBy('id') : collect();
        // La interna de los socios nombra sus movimientos, pero en cero no tiene tarjeta.
        $interna = Bolsillo::id();
        $listaCuentas = $cuentas->reject(fn (array $c) => $c['id'] === $interna && Dinero::comparar($c['saldo'], '0') === 0)->values();

        $pagina = $q->orderByDesc('fecha')->orderByDesc('id')->paginate(40)->withQueryString();
        $estadosAvatar = $avatar ? MovimientosCaja::estados($pagina->getCollection()) : [];
        // Movimientos de una venta: enlace a la venta, solo si el usuario puede abrirla (si no, daría 403). Una venta en
        // la papelera del MODO AVATAR no se abre desde Ventas: con el modo encendido, el enlace va a su registro.
        // Retiros del personal de la página: qué se compró, el vuelto y lo que falta rendir (la compra no mueve la caja).
        $idsRetiro = $pagina->getCollection()->where('tipo', 'retiro_personal')->pluck('id')->all();
        $retiros = $idsRetiro === [] || ! EtapaBCaja::migrada() ? collect() : RetiroCaja::query()
            ->with(RetirosMercaderia::migrada() ? ['rendiciones.articulo'] : [])->whereIn('caja_movimiento_id', $idsRetiro)->get()
            ->mapWithKeys(fn (RetiroCaja $r) => [(int) $r->caja_movimiento_id => ['id' => $r->id, 'estado' => $r->estado()]
                + (RetirosMercaderia::migrada() ? Retiros::resumen($r) : [])]);
        $tipoVenta = (new Venta)->getMorphClass();
        $idsVenta = $pagina->getCollection()->where('origen_type', $tipoVenta)->pluck('origen_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $abribles = $request->user()->can('ventas.ver') ? HistorialVentas::abribles($idsVenta, $request->user()) : [];
        $ventas = $idsVenta === [] ? collect() : Venta::query()->withoutGlobalScope(Papelera::ALCANCE)->whereIn('id', $idsVenta)->get()
            ->mapWithKeys(fn (Venta $v) => [$v->id => [
                'id' => $v->id, 'numero' => $v->numero, 'eliminada' => ($v->getAttributes()['avatar_eliminada_at'] ?? null) !== null,
            ]])
            ->map(fn (array $v) => $v + ['abrible' => $v['eliminada'] ? $avatar : isset($abribles[$v['id']])]);

        return Inertia::render('Finanzas/Caja', [
            'filtros' => $filtros,
            'movimientos' => $pagina->through(fn (CajaMovimiento $m) => [
                'id' => $m->id, 'fecha' => $m->fecha->format('d/m/Y H:i'), 'tipo' => $m->tipo, 'tipo_texto' => $m->textoTipo(),
                'sentido' => $m->sentido, 'importe' => Dinero::normalizar($m->getRawOriginal('importe')), 'medio' => MedioPago::nombre($m->medio),
                'concepto' => $m->concepto, 'observaciones' => $m->observaciones, 'usuario' => $m->usuario?->name, 'estado' => $m->estado(),
                'cuenta' => ($m->getAttributes()['cuenta_financiera_id'] ?? null) === null ? null : ($cuentas[$m->cuenta_financiera_id]['nombre'] ?? null),
                'cuenta_id' => $m->getAttributes()['cuenta_financiera_id'] ?? null,
                'cuenta_color' => ($m->getAttributes()['cuenta_financiera_id'] ?? null) === null ? null : ($cuentas[$m->cuenta_financiera_id]['color'] ?? null),
                // Divisas: cantidad en la divisa y cotización usada (el importe es su equivalente en pesos).
                'divisa' => ($m->getAttributes()['moneda'] ?? null) === null ? null : [
                    'moneda' => (string) $m->getAttributes()['moneda'], 'cantidad' => Dinero::normalizar((string) $m->getAttributes()['importe_moneda']),
                    'cotizacion' => Dinero::normalizar((string) $m->getAttributes()['cotizacion']),
                ],
                'venta' => $m->origen_type === $tipoVenta ? ($ventas[(int) $m->origen_id] ?? null) : null,
                'retiro' => $retiros[$m->id] ?? null,
                'historico' => (bool) $m->historico, 'sin_orden' => isset($sinOrden[$m->id]), 'anulable' => in_array($m->tipo, Tesoreria::MANUALES, true) && $m->estado() === 'vigente' && Bolsillo::bloqueo($m) === null,
                // MODO AVATAR: además, si se puede pasar a otra cuenta del mismo medio (cobros y devoluciones).
                'avatar' => isset($estadosAvatar[$m->id]) ? $estadosAvatar[$m->id] + [
                    'bloqueo_mover' => $m->estado() === 'vigente' ? CuentasFinancieras::bloqueoMover($m) : 'No está vigente.',
                    'medio' => $m->medio, 'cuenta_id' => $m->getAttributes()['cuenta_financiera_id'] ?? null,
                ] : null,
            ]),
            'resumen' => ResumenCaja::calcular($ini, $fin, $filtros),
            'totales' => ['entradas' => Dinero::normalizar((string) ($totales->entradas ?? '0')), 'salidas' => Dinero::normalizar((string) ($totales->salidas ?? '0'))],
            'totales_divisas' => $totalesDivisas,
            'saldos' => Informes::saldosPorMedio(now(CuentaCorriente::ZONA)->format('Y-m-d H:i:s')),
            'cuentas' => $conCuentas ? self::saldosPorCuenta($listaCuentas) : [],
            'opciones' => [
                'medios' => collect(MedioPago::opciones())->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
                // Etapa 1: cuentas financieras activas (con su medio) para elegir en un ingreso o ajuste.
                'cuentas' => collect(Cuentas::listar(true))->map(fn ($c) => ['valor' => (string) $c['id'], 'texto' => $c['nombre'], 'medio' => $c['medio'], 'moneda' => $c['moneda']])->values(),
                // Divisas activas con su valor cargado (se propone como cotización y se puede corregir).
                'divisas' => Divisas::opciones(),
                'cuentas_filtro' => $listaCuentas->map(fn (array $c) => ['valor' => (string) $c['id'], 'texto' => $c['nombre']])
                    ->push(['valor' => 'sin', 'texto' => 'Sin cuenta'])->values(),
                'tipos' => collect(Caja::TIPOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t['texto']])->values(),
                'usuarios' => User::query()->whereIn('id', CajaMovimiento::query()->select('user_id')->distinct())->orderBy('name')->get(['id', 'name'])
                    ->map(fn ($u) => ['valor' => (string) $u->id, 'texto' => $u->name])->values(),
            ],
            // Aperturas y cierres de Caja del día en el período (las diferencias ajustadas figuran además como movimientos).
            'jornadas' => Jornadas::registro($filtros['desde'], $filtros['hasta']),
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'demo' => Entorno::dePrueba(),
        ]);
    }

    /** Filtro por cuenta: el id de una cuenta, «sin» (sin cuenta asignada) o vacío. */
    private static function filtroCuenta(Request $request): string
    {
        $valor = (string) $request->query('cuenta', '');

        return $valor === 'sin' || ctype_digit($valor) ? $valor : '';
    }

    /**
     * Tarjetas de saldo actual por cuenta: las activas y las inactivas con saldo, más «Sin cuenta» por medio si queda
     * saldo de movimientos sin cuenta asignada. Su suma es el total por medio.
     *
     * @param  Collection<int, array<string, mixed>>  $cuentas
     * @return list<array{id: int|string, nombre: string, color: ?string, medio: string, saldo: string, sistema: bool, moneda: string}>
     */
    private static function saldosPorCuenta(Collection $cuentas): array
    {
        $tarjetas = $cuentas->filter(fn (array $c) => $c['activa'] || Dinero::comparar($c['saldo'], '0') !== 0)
            ->map(fn (array $c) => ['id' => $c['id'], 'nombre' => $c['nombre'], 'color' => $c['color'], 'medio' => $c['medio_texto'],
                'saldo' => $c['saldo'], 'sistema' => (bool) $c['sistema'], 'moneda' => $c['moneda']])->values();
        $sinCuenta = DB::table('caja_movimientos')->whereNull('cuenta_financiera_id')->selectRaw('medio, SUM(importe * sentido) AS saldo')->groupBy('medio')->get();
        foreach ($sinCuenta as $f) {
            $saldo = Dinero::normalizar((string) ($f->saldo ?? '0'));
            if (Dinero::comparar($saldo, '0') !== 0) {
                $tarjetas->push(['id' => 'sin', 'nombre' => 'Sin cuenta', 'color' => null, 'medio' => MedioPago::nombre($f->medio), 'saldo' => $saldo, 'sistema' => true, 'moneda' => Divisas::PRINCIPAL]);
            }
        }

        return $tarjetas->all();
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in(['ingreso', 'ajuste', 'transferencia'])],
            'cuenta_financiera_id' => ['nullable', 'integer'],
            'importe' => ['required_without:importe_moneda', 'nullable', 'string', 'max:20'],
            'importe_moneda' => ['nullable', 'string', 'max:20'],
            'cotizacion' => ['nullable', 'string', 'max:20'],
            'medio' => ['required', 'string'],
            'medio_destino' => ['nullable', 'string'],
            'sentido' => ['nullable', 'integer', Rule::in([1, -1])],
            'concepto' => ['required_unless:tipo,transferencia', 'nullable', 'string', 'max:190'],
            'observaciones' => ['nullable', 'string', 'max:500'],
            'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ], ['concepto.required_unless' => 'Indicá el concepto.', 'importe.required_without' => 'Indicá el importe.']);
        $d['importe'] = Dinero::desdeEntrada($d['importe'] ?? '') ?? '0';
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
