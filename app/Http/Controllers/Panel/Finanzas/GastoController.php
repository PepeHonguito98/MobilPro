<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\CuentaContable;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\MedioPago;
use App\Models\Proveedor;
use App\Support\Avatar\Gastos;
use App\Support\Avatar\ModoAvatar;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\DivisasDinero;
use App\Support\Estadisticas\Periodo;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Indicadores;
use App\Support\Finanzas\Tesoreria;
use App\Support\Impuestos\Desglose;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Gastos (etapa 19B): alta con comprobante opcional, anulación y categorías configurables. */
#[Middleware('auth')]
#[Middleware('verified')]
class GastoController extends Controller
{
    public function index(Request $request): Response
    {
        [$desde, $hasta] = Periodo::desdeRequest($request);
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $categoria = (int) $request->query('categoria', 0);
        $q = Gasto::query()->with(['categoria:id,nombre', 'proveedor:id,nombre', 'usuario:id,name', 'anuladoPor:id,name'])
            ->whereBetween('fecha', [$ini, $fin])->when($categoria > 0, fn ($w) => $w->where('categoria_id', $categoria));
        $porCategoria = (clone $q)->whereNull('anulado_at')->selectRaw('categoria_id, SUM(importe) AS total')->groupBy('categoria_id')->pluck('total', 'categoria_id');
        $categorias = GastoCategoria::query()->orderBy('orden')->orderBy('nombre')->get();
        $avatar = ModoAvatar::activo($request->user());

        return Inertia::render('Finanzas/Gastos', [
            'filtros' => ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d'), 'categoria' => $categoria > 0 ? (string) $categoria : ''],
            'gastos' => $q->orderByDesc('fecha')->orderByDesc('id')->paginate(40)->withQueryString()->through(fn (Gasto $g) => [
                'id' => $g->id, 'fecha' => $g->fecha->format('d/m/Y H:i'), 'categoria' => $g->categoria?->nombre, 'proveedor' => $g->proveedor?->nombre,
                'descripcion' => $g->descripcion, 'importe' => Dinero::normalizar($g->getRawOriginal('importe')), 'medio' => MedioPago::nombre($g->medio),
                // Divisas: lo pagado en la divisa y la cotización (el importe es su equivalente en pesos).
                'divisa' => ($g->getAttributes()['moneda'] ?? null) === null ? null : ['moneda' => (string) $g->getAttributes()['moneda'],
                    'cantidad' => Dinero::normalizar((string) $g->getAttributes()['importe_moneda']), 'cotizacion' => Dinero::normalizar((string) $g->getAttributes()['cotizacion'])],
                'comprobante' => $g->comprobante !== null, 'comprobante_numero' => $g->comprobante_numero, 'usuario' => $g->usuario?->name,
                'anulado' => $g->anulado_at !== null, 'anulacion' => $g->anulado_at ? "{$g->anuladoPor?->name}: {$g->anulacion_motivo}" : null,
                // MODO AVATAR: lo que hace falta para corregir, anular o recuperar el gasto.
                'avatar' => $avatar ? [
                    'bloqueo' => Gastos::motivoBloqueo($g), 'recuperable' => Gastos::recuperable($g), 'categoria_id' => (string) $g->categoria_id, 'proveedor_id' => (string) ($g->proveedor_id ?? ''),
                    'medio_clave' => $g->medio, 'fecha_edicion' => $g->fecha->format('Y-m-d\TH:i'),
                ] : null,
            ]),
            'total' => Dinero::normalizar((string) ($porCategoria->sum() ?: '0')),
            'por_categoria' => $categorias->filter(fn ($c) => isset($porCategoria[$c->id]))
                ->map(fn ($c) => ['clave' => (string) $c->id, 'texto' => $c->nombre, 'valor' => (float) $porCategoria[$c->id]])->sortByDesc('valor')->values(),
            'categorias' => $categorias->map(fn ($c) => ['id' => $c->id, 'nombre' => $c->nombre, 'activo' => $c->activo])->values(),
            'proveedores' => Proveedor::query()->where('activo', true)->orderBy('nombre')->get(['id', 'nombre'])->map(fn ($p) => ['valor' => (string) $p->id, 'texto' => $p->nombre])->values(),
            'medios' => collect(MedioPago::opciones())->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            // Divisas: cuentas activas con su moneda (de cuál sale el gasto) y las divisas con su valor cargado.
            'cuentas' => DivisasDinero::migrada() ? Cuentas::paraPago() : [],
            'divisas' => DivisasDinero::migrada() ? Divisas::opciones() : [],
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'alicuotas' => Desglose::opciones(),
            'demo' => ModoDemo::activo(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'categoria_id' => ['required', 'integer'],
            'proveedor_id' => ['nullable', 'integer', Rule::exists('proveedores', 'id')],
            'descripcion' => ['required', 'string', 'min:3', 'max:255'],
            'importe' => ['required_without:importe_moneda', 'nullable', 'string', 'max:20'],
            'medio' => ['required', 'string'],
            // Divisas: cuenta de la que sale el dinero; si es en divisa, el importe va en la divisa con su cotización.
            'cuenta_financiera_id' => ['nullable', 'integer'],
            'importe_moneda' => ['nullable', 'string', 'max:20'],
            'cotizacion' => ['nullable', 'string', 'max:20'],
            'comprobante_numero' => ['nullable', 'string', 'max:60'],
            'comprobante' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ] + Desglose::REGLAS, ['importe.required_without' => 'Indicá el importe.']);
        $d['importe'] = Dinero::desdeEntrada($d['importe'] ?? '') ?? '0';
        Tesoreria::gasto($d, $request->file('comprobante'), $request->user());

        return back()->with('success', 'Gasto registrado: salió de la caja.');
    }

    public function anular(Request $request, Gasto $gasto): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:500']]);
        Tesoreria::anularGasto($gasto, $d['motivo'], $request->user());

        return back()->with('success', 'Gasto anulado: el dinero volvió a la caja con una reversión.');
    }

    public function comprobante(Gasto $gasto): StreamedResponse
    {
        abort_if($gasto->comprobante === null || ! Storage::disk('local')->exists($gasto->comprobante), 404);

        return Storage::disk('local')->response($gasto->comprobante, 'comprobante-gasto-'.$gasto->id.'.'.pathinfo($gasto->comprobante, PATHINFO_EXTENSION));
    }

    /** Nueva categoría: crea su cuenta contable de gasto (5.2.NN). */
    public function categoriaStore(Request $request): RedirectResponse
    {
        $d = $request->validate(['nombre' => ['required', 'string', 'min:3', 'max:60', Rule::unique('gasto_categorias', 'nombre')]],
            ['nombre.unique' => 'Ya existe una categoría con ese nombre.']);
        DB::transaction(function () use ($d) {
            $n = CuentaContable::query()->where('codigo', 'like', '5.2.%')->count() + 1;
            while (CuentaContable::query()->where('codigo', sprintf('5.2.%02d', $n))->exists()) {
                $n++;
            }
            $cuenta = CuentaContable::create(['codigo' => sprintf('5.2.%02d', $n), 'nombre' => trim($d['nombre']), 'tipo' => 'egreso', 'imputable' => true, 'activa' => true, 'sistema' => false]);
            GastoCategoria::create(['nombre' => trim($d['nombre']), 'activo' => true, 'orden' => (int) GastoCategoria::max('orden') + 10, 'cuenta_id' => $cuenta->id]);
        });

        return back()->with('success', 'Categoría agregada.');
    }

    public function categoriaUpdate(Request $request, GastoCategoria $categoria): RedirectResponse
    {
        $d = $request->validate([
            'nombre' => ['required', 'string', 'min:3', 'max:60', Rule::unique('gasto_categorias', 'nombre')->ignore($categoria->id)],
            'activo' => ['required', 'boolean'],
        ]);
        $categoria->update(['nombre' => trim($d['nombre']), 'activo' => $d['activo']]);

        return back()->with('success', 'Categoría actualizada.');
    }
}
