<?php

namespace App\Http\Controllers\Panel\Clini;

use App\Http\Controllers\Controller;
use App\Http\Requests\ArticuloInventarioRequest;
use App\Models\ArticuloInventario;
use App\Models\CliniCarga;
use App\Models\CliniRenglon;
use App\Models\Marca;
use App\Models\ProveedorMovimiento;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clini\Cargas;
use App\Support\Clini\Chat;
use App\Support\Clini\Lectura;
use App\Support\Demo\Entorno;
use App\Support\Esquema\Clini;
use App\Support\Esquema\P01Complemento;
use App\Support\Inventario\AltaArticulo;
use App\Support\Inventario\Stock;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Clini (/panel/clini): pasarle un texto o un PDF, revisar lo que leyó y confirmar la carga de stock. Todas las rutas
 * exigen «clini.usar»; cada persona ve sus cargas y el Programador, todas (Cargas::ve).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class CliniController extends Controller
{
    private const MOTIVO = ['motivo' => ['required', 'string', 'min:5', 'max:450']];

    public function index(Request $request): Response
    {
        $u = $request->user();
        $migrada = Clini::migrada();

        return Inertia::render('Clini/Index', [
            'disponible' => $migrada,
            'demo' => Entorno::dePrueba(),
            'cupo' => $migrada ? Lectura::cupo($u) : null,
            'limites' => ['texto' => (int) config('clini.texto_maximo'), 'pdf_mb' => intdiv((int) config('clini.pdf_kb'), 1024)],
            // Estado de los servicios de IA del chat: solo para quien supervisa Clini (el Programador).
            'servicios' => Cargas::supervisa($u) ? Chat::servicios() : null,
            'cargas' => $migrada ? CliniCarga::query()->when(! Cargas::supervisa($u), fn ($q) => $q->where('user_id', $u->id))
                ->with('usuario:id,name', 'proveedor:id,nombre')->withCount('renglones')->withSum('renglones', 'cantidad')->orderByDesc('id')->paginate(20)
                ->through(fn (CliniCarga $c) => self::resumen($c) + ['renglones' => $c->renglones_count, 'unidades' => (int) $c->renglones_sum_cantidad]) : null,
        ]);
    }

    /** Lee el texto o el PDF y abre el borrador. */
    public function store(Request $request): RedirectResponse
    {
        Clini::exigir();
        $d = $request->validate([
            'texto' => ['nullable', 'required_without:archivo', 'string', 'max:'.config('clini.texto_maximo')],
            'archivo' => ['nullable', 'file', 'mimes:pdf', 'max:'.config('clini.pdf_kb')],
        ], [
            'texto.required_without' => 'Pegá el texto de la mercadería o elegí un PDF.',
            'texto.max' => 'El texto es demasiado largo: partilo en dos cargas.',
            'archivo.mimes' => 'El archivo tiene que ser un PDF.',
            'archivo.max' => 'El PDF no puede pesar más de 2 MB.',
            'archivo.uploaded' => 'No se pudo subir el PDF: no puede pesar más de 2 MB.',
        ]);
        $pdf = $request->file('archivo');
        // Con un PDF, el texto escrito no se usa: se lee una sola fuente.
        $texto = $pdf === null ? trim($d['texto']) : null;
        $carga = Cargas::crear(Lectura::leer($texto, $pdf, $request->user()), $texto, $pdf, $request->user());

        return redirect()->route('panel.clini.show', $carga)->with('success', 'Clini armó el borrador. Revisalo antes de confirmar: puede haber leído mal una cantidad o un precio.');
    }

    public function show(Request $request, CliniCarga $carga): Response
    {
        $this->exigirVer($request, $carga);
        $carga->load('usuario:id,name', 'proveedor:id,nombre', 'renglones.articulo');
        $ids = $carga->renglones->flatMap(fn (CliniRenglon $r) => [...($r->candidatos ?? []), $r->articulo_inventario_id])->filter()->unique();
        $articulos = ArticuloInventario::query()->whereIn('id', $ids)->with('marcaCatalogo', 'dispositivos.marca', 'dispositivos.codigos', 'proveedores')->get()->keyBy('id');

        return Inertia::render('Clini/Carga', [
            'carga' => self::resumen($carga) + [
                'texto' => $carga->texto,
                'aviso' => $carga->aviso,
                'proveedor_leido' => $carga->proveedor_leido,
                'comprobante_leido' => $carga->comprobante_leido,
                'proveedor_elegido' => $carga->proveedor?->only('id', 'nombre'),
                'motivo_reversion' => $carga->motivo_reversion,
                'compra_revertida' => $carga->estado === 'confirmada' && Cargas::compraRevertida($carga),
                'renglones' => $carga->renglones->map(fn (CliniRenglon $r) => self::renglon($r, $articulos))->values(),
            ],
            'demo' => Entorno::dePrueba(),
            'maximo' => (int) config('clini.renglones'),
            'comprobantes' => collect(ProveedorMovimiento::COMPROBANTES)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            'marcas' => Marca::orderBy('nombre')->get(['id', 'nombre']),
            'categorias' => P01Complemento::migrada() ? ArticuloInventario::CATEGORIAS : null,
            'puede_revertir' => Cargas::supervisa($request->user()),
        ]);
    }

    public function update(Request $request, CliniCarga $carga): RedirectResponse
    {
        $this->exigirVer($request, $carga);
        Cargas::guardar($carga, $request->validate($this->reglas())['renglones']);

        return back()->with('success', 'Borrador guardado.');
    }

    public function confirmar(Request $request, CliniCarga $carga): RedirectResponse
    {
        $this->exigirVer($request, $carga);
        $d = $request->validate($this->reglas() + [
            'destino' => ['required', Rule::in(array_keys(CliniCarga::DESTINOS))],
            'proveedor_id' => ['nullable', 'required_if:destino,compra', 'integer', 'exists:proveedores,id'],
            'comprobante_tipo' => ['nullable', Rule::in(array_keys(ProveedorMovimiento::COMPROBANTES))],
            'comprobante_numero' => ['nullable', 'string', 'max:60'],
            'vencimiento' => ['nullable', 'date_format:Y-m-d'],
        ], ['destino.required' => 'Elegí si es una compra o solo un ingreso de stock.', 'proveedor_id.required_if' => 'Elegí el proveedor.']);
        Cargas::confirmar($carga, $d['renglones'], $d, $request->user());

        return back()->with('success', $d['destino'] === 'compra'
            ? 'Carga confirmada: entró al stock y la compra quedó en la cuenta del proveedor.'
            : 'Carga confirmada: las unidades entraron al stock.');
    }

    public function descartar(Request $request, CliniCarga $carga): RedirectResponse
    {
        $this->exigirVer($request, $carga);
        Cargas::descartar($carga);

        return redirect()->route('panel.clini.index')->with('success', 'Carga descartada: no se movió nada.');
    }

    public function revertir(Request $request, CliniCarga $carga): RedirectResponse
    {
        Cargas::revertir($carga, $request->validate(self::MOTIVO, ['motivo.min' => 'Explicá el motivo (mínimo 5 caracteres).'])['motivo'], $request->user());

        return back()->with('success', 'Carga revertida: las unidades salieron del stock.');
    }

    public function archivo(Request $request, CliniCarga $carga): StreamedResponse
    {
        $this->exigirVer($request, $carga);
        $disco = Storage::disk('local');
        abort_unless($carga->archivo_ruta !== null && $disco->exists($carga->archivo_ruta), 404);

        return $disco->response($carga->archivo_ruta, "clini-{$carga->id}.pdf", ['Content-Type' => 'application/pdf', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * Artículo nuevo desde un renglón: mismas reglas que el alta del inventario; nace con stock 0 y lo suma la carga.
     * Con el proveedor de la carga queda vinculado como preferido, con el costo leído si está en la moneda del proveedor.
     */
    public function articuloNuevo(ArticuloInventarioRequest $request): JsonResponse
    {
        Clini::exigir();
        $extra = $request->validate([
            'clini_proveedor_id' => ['nullable', 'integer', Rule::exists('proveedores', 'id')->where('activo', true)],
            'clini_costo' => ['nullable', 'string', 'max:20'],
            'clini_moneda' => ['nullable', Rule::in(['ARS', 'USD'])],
        ]);
        [$a, $conCosto] = DB::transaction(function () use ($request, $extra) {
            $a = AltaArticulo::crearRapido($request);
            $conCosto = ($extra['clini_proveedor_id'] ?? null) === null ? null
                : Cargas::vincularProveedor($a, (int) $extra['clini_proveedor_id'], $extra['clini_costo'] ?? null, $extra['clini_moneda'] ?? 'ARS');

            return [$a, $conCosto];
        });

        return response()->json(['id' => $a->id, 'nombre' => Stock::nombre($a->fresh()), 'costo_guardado' => $conCosto]);
    }

    private function exigirVer(Request $request, CliniCarga $carga): void
    {
        abort_unless(Cargas::ve($request->user(), $carga), 403);
    }

    /** @return array<string, list<mixed>> */
    private function reglas(): array
    {
        return [
            'renglones' => ['present', 'array', 'max:'.config('clini.renglones')],
            'renglones.*.id' => ['nullable', 'integer'],
            'renglones.*.articulo_id' => ['nullable', 'integer'],
            'renglones.*.cantidad' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'renglones.*.costo' => ['nullable', 'string', 'max:20'],
            'renglones.*.precio_venta' => ['nullable', 'string', 'max:20'],
        ];
    }

    /** @return array<string, mixed> */
    private static function resumen(CliniCarga $c): array
    {
        $hora = fn (?CarbonInterface $f) => $f?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i');

        return [
            'id' => $c->id, 'estado' => $c->estado, 'estado_texto' => CliniCarga::ESTADOS[$c->estado],
            'fecha' => $hora($c->created_at), 'usuario' => $c->usuario?->name, 'archivo' => $c->archivo_ruta !== null ? $c->archivo_nombre : null,
            'destino' => $c->destino !== null ? CliniCarga::DESTINOS[$c->destino] : null, 'proveedor' => $c->proveedor?->nombre,
            'confirmada' => $hora($c->confirmada_at), 'revertida' => $hora($c->revertida_at),
        ];
    }

    /** @return array<string, mixed> */
    private static function renglon(CliniRenglon $r, Collection $articulos): array
    {
        $opcion = fn (int $id) => isset($articulos[$id]) ? ['id' => $id, 'nombre' => Stock::nombre($articulos[$id]), 'stock' => $articulos[$id]->stock] : null;
        $leido = $r->leido;

        return [
            'id' => $r->id, 'coincidencia' => $r->coincidencia, 'cantidad' => $r->cantidad, 'costo' => $r->costo === null ? null : Dinero::normalizar($r->costo),
            'precio_venta' => ($r->precio_venta ?? null) === null ? null : Dinero::normalizar((string) $r->precio_venta),
            'articulo' => $r->articulo_inventario_id !== null ? $opcion($r->articulo_inventario_id) : null,
            'candidatos' => collect($r->candidatos ?? [])->map($opcion)->filter()->values(),
            'leido' => $leido === null ? null : ['texto' => $leido['texto'], 'nombre' => $leido['nombre'] ?? $leido['modelo'], 'categoria' => $leido['categoria'],
                'en_dolares' => $leido['moneda'] === 'USD' ? $leido['costo'] : null,
                // Para completar el alta rápida con lo leído (lo que no se leyó llega vacío).
                'marca' => $leido['marca'] ?? null, 'modelo' => $leido['modelo'] ?? null, 'calidad' => $leido['calidad'] ?? null,
                'con_marco' => $leido['con_marco'] ?? null, 'color' => $leido['color'] ?? null],
        ];
    }
}
