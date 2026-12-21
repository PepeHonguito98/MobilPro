<?php

namespace App\Http\Controllers\Panel\Compras;

use App\Http\Controllers\Controller;
use App\Http\Requests\ArticuloInventarioRequest;
use App\Models\ArticuloInventario;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\MedioPago;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\DivisasDinero;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\Pedidos as EsquemaPedidos;
use App\Support\Esquema\ProveedoresMoneda;
use App\Support\Esquema\StockProveedores;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Tesoreria;
use App\Support\Impuestos\Desglose;
use App\Support\Inventario\AltaArticulo;
use App\Support\Inventario\Stock;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Tesoreria\Compras;
use App\Support\Tesoreria\Cuentas;
use App\Support\Ventas\Pedidos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Compras de mercadería en un solo lugar (menú: «Nueva compra» en Acciones y «Compras» en Finanzas).
 *
 * Registra la misma compra que la cuenta del proveedor (Tesoreria::movimientoProveedor, tipo «compra»): deuda o pago
 * en el momento, ingreso al stock y costo de cada ítem. Con un pedido elegido, lo que entra queda reservado para él.
 * Revertir una compra sigue en la cuenta del proveedor.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class CompraController extends Controller
{
    public function index(Request $request): Response
    {
        $filtros = [
            'proveedor' => $request->integer('proveedor') ?: '',
            'estado' => in_array($request->query('estado'), ['pendiente', 'pagada'], true) ? (string) $request->query('estado') : '',
            'desde' => self::fecha($request->query('desde')),
            'hasta' => self::fecha($request->query('hasta')),
        ];
        $consulta = ProveedorMovimiento::query()->with(['proveedor:id,nombre', 'usuario:id,name'])->where('tipo', 'compra')
            ->when($filtros['proveedor'] !== '', fn ($q) => $q->where('proveedor_id', $filtros['proveedor']))
            ->when($filtros['desde'] !== '', fn ($q) => $q->where('fecha', '>=', $filtros['desde'].' 00:00:00'))
            ->when($filtros['hasta'] !== '', fn ($q) => $q->where('fecha', '<=', $filtros['hasta'].' 23:59:59'))
            ->orderByDesc('fecha')->orderByDesc('id');
        $todas = (clone $consulta)->get(['id', 'importe']);
        $pagado = Compras::pagadoPorCompra($todas->pluck('id')->all());
        $revertidas = ProveedorMovimiento::query()->whereIn('revierte_id', $todas->pluck('id'))->pluck('revierte_id')->flip();
        $estado = fn (int $id, string $importe) => isset($revertidas[$id]) ? 'revertida'
            : (Dinero::esPositivo(Dinero::restar($importe, $pagado[$id] ?? '0.00')) ? 'pendiente' : 'pagada');
        if ($filtros['estado'] !== '') {
            $ids = $todas->filter(fn ($c) => $estado($c->id, Dinero::normalizar((string) $c->getRawOriginal('importe'))) === $filtros['estado'])->pluck('id');
            $consulta->whereIn('id', $ids);
        }
        $compras = $consulta->paginate(30)->withQueryString();
        $ids = collect($compras->items())->pluck('id')->all();
        $conStock = InventarioMovimiento::query()->where('origen_type', (new ProveedorMovimiento)->getMorphClass())->whereIn('origen_id', $ids)
            ->where('tipo', 'ingreso_mercaderia')->distinct()->pluck('origen_id')->flip();
        $pedidos = EsquemaPedidos::migrada() ? PedidoItem::query()->join('pedidos', 'pedidos.id', '=', 'pedido_items.pedido_id')
            ->whereIn('compra_id', $ids)->get(['compra_id', 'pedidos.id', 'pedidos.numero'])->keyBy('compra_id') : collect();

        $vigentes = $todas->reject(fn ($c) => isset($revertidas[$c->id]));

        return Inertia::render('Compras/Index', [
            'compras' => $compras->through(function (ProveedorMovimiento $c) use ($pagado, $estado, $conStock, $pedidos) {
                $importe = Dinero::normalizar((string) $c->getRawOriginal('importe'));

                return [
                    'id' => $c->id, 'fecha' => $c->fecha->format('d/m/Y H:i'), 'proveedor' => $c->proveedor?->nombre, 'proveedor_id' => $c->proveedor_id,
                    'descripcion' => $c->descripcion, 'comprobante' => $c->comprobante_numero, 'importe' => $importe,
                    'pagado' => $pagado[$c->id] ?? '0.00', 'estado' => $estado($c->id, $importe), 'items' => count($c->lineas ?? []),
                    'stock' => isset($conStock[$c->id]), 'usuario' => $c->usuario?->name,
                    'pedido' => ($p = $pedidos->get($c->id)) ? ['id' => (int) $p->id, 'numero' => $p->numero] : null,
                ];
            }),
            'filtros' => $filtros,
            'proveedores' => Proveedor::query()->orderBy('nombre')->get(['id', 'nombre']),
            'totales' => [
                'importe' => $vigentes->reduce(fn ($s, $c) => Dinero::sumar($s, Dinero::normalizar((string) $c->getRawOriginal('importe'))), '0.00'),
                'pendiente' => $vigentes->reduce(function ($s, $c) use ($pagado) {
                    $falta = Dinero::restar(Dinero::normalizar((string) $c->getRawOriginal('importe')), $pagado[$c->id] ?? '0.00');

                    return Dinero::esPositivo($falta) ? Dinero::sumar($s, $falta) : $s;
                }, '0.00'),
            ],
        ]);
    }

    /**
     * Lista de compras: lo que hay que salir a comprar (para el stock, una orden o un pedido), las órdenes de compra en
     * curso y, al tomarla, de dónde sale la plata.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('Compras/Create', [
            'lista' => OrdenCompraController::resumen(),
            // De dónde sale el efectivo al tomarla: la caja y las cuentas en pesos, con su saldo.
            'cuentas' => DivisasDinero::migrada() ? collect(Cuentas::paraPago())->filter(fn (array $c) => $c['moneda'] === Divisas::PRINCIPAL && $c['medio'] !== 'efectivo')->values()->all() : [],
            'categorias' => P01Complemento::migrada() ? ArticuloInventario::CATEGORIAS : null,
            'marcas' => Marca::query()->orderBy('nombre')->get(['id', 'nombre']),
        ]);
    }

    /** Anotar una compra ya hecha (con su comprobante, fecha y pago), fuera de la lista de compras. */
    public function anotar(Request $request): Response
    {
        return Inertia::render('Compras/Anotar', [
            'opciones' => [
                'comprobantes' => collect(ProveedorMovimiento::COMPROBANTES)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
                // Primero «con la caja del día» (efectivo de hoy, figura en el cierre); después cada medio.
                'medios' => collect(self::mediosDePago())
                    ->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
            ],
            // De qué cuenta sale el pago (con su saldo) y las divisas con su valor, como en Gastos.
            'cuentas' => DivisasDinero::migrada() ? Cuentas::paraPago() : [],
            'divisas' => DivisasDinero::migrada() ? Divisas::opciones() : [],
            'ahora' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'alicuotas' => Desglose::opciones(),
            'categorias' => P01Complemento::migrada() ? ArticuloInventario::CATEGORIAS : null,
            'marcas' => Marca::query()->orderBy('nombre')->get(['id', 'nombre']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'proveedor_id' => ['required', 'integer', Rule::exists('proveedores', 'id')],
            'pedido_id' => ['nullable', 'integer'],
            'fecha' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'vencimiento' => ['nullable', 'date_format:Y-m-d'],
            'comprobante_tipo' => ['nullable', Rule::in(array_keys(ProveedorMovimiento::COMPROBANTES))],
            'comprobante_numero' => ['nullable', 'string', 'max:60'],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'importe' => ['required', 'string', 'max:20'],
            'lineas' => ['nullable', 'array', 'max:50'],
            'lineas.*.tipo' => ['required', Rule::in(array_keys(Costos::TIPOS))],
            'lineas.*.id' => ['required', 'integer'],
            'lineas.*.descripcion' => ['nullable', 'string', 'max:120'],
            'lineas.*.cantidad' => ['required', 'integer', 'min:1', 'max:100000'],
            'lineas.*.costo_unitario' => ['required', 'string', 'max:20'],
            'lineas.*.precio_venta' => ['nullable', 'string', 'max:20'],
            'ingresar_stock' => ['boolean'],
            'pagar_ahora' => ['nullable', 'string', 'max:30'],
            // De qué cuenta salió la plata (vacío: la cuenta por defecto del medio). En divisa, cantidad y cotización.
            'cuenta_financiera_id' => ['nullable', 'integer'],
            'importe_moneda' => ['nullable', 'string', 'max:20'],
            'cotizacion' => ['nullable', 'string', 'max:20'],
            // Pago desde varias cuentas (las cajitas): cada una con su importe (en divisa, cantidad y cotización).
            'pagos' => ['nullable', 'array', 'max:10'],
            'pagos.*.cuenta_financiera_id' => ['required', 'integer'],
            'pagos.*.importe' => ['nullable', 'string', 'max:20'],
            'pagos.*.importe_moneda' => ['nullable', 'string', 'max:20'],
            'pagos.*.cotizacion' => ['nullable', 'string', 'max:20'],
        ] + Desglose::REGLAS, ['proveedor_id.required' => 'Elegí el proveedor.', 'importe.required' => 'Indicá el importe total.']);
        $d['tipo'] = 'compra';
        $d['importe'] = Dinero::desdeEntrada($d['importe']) ?? '0';
        $pedido = null;
        if (! empty($d['pedido_id'])) {
            Pedidos::exigir();
            $pedido = Pedido::findOrFail($d['pedido_id']);
            if (empty($d['ingresar_stock']) || ($d['lineas'] ?? []) === []) {
                return back()->withErrors(['pedido_id' => 'Para apartar la mercadería para el pedido, cargá los ítems y dejá marcado «Ingresar al stock».'])->withInput();
            }
        }
        $proveedor = Proveedor::findOrFail($d['proveedor_id']);
        unset($d['proveedor_id'], $d['pedido_id']);
        $compra = DB::transaction(function () use ($proveedor, $d, $pedido, $request) {
            $compra = Tesoreria::movimientoProveedor($proveedor, $d, $request->user());
            if ($pedido !== null) {
                Pedidos::vincularCompra($pedido, $compra);
            }

            return $compra;
        });

        $texto = 'Compra a '.$proveedor->nombre.' registrada'.(! empty($d['pagar_ahora']) ? ' y pagada' : ' (queda en Por pagar)').'.';
        if ($pedido !== null) {
            return redirect()->route('panel.pedidos.show', $pedido)->with('success', $texto.' Lo que entró quedó reservado para el pedido.');
        }

        return redirect()->route('panel.compras.index')->with('success', $texto.(! empty($d['ingresar_stock']) && ($d['lineas'] ?? []) !== [] ? ' Los ítems entraron al stock.' : '').' Compra #'.$compra->id.'.');
    }

    /**
     * «¿Se pagó en el momento?»: primero efectivo y transferencia (con sus cuentas en cajitas), después «con la caja del
     * día» y el resto de los medios.
     *
     * @return array<string, string>
     */
    private static function mediosDePago(): array
    {
        $medios = MedioPago::opciones();
        $primeros = array_intersect_key($medios, array_flip(['efectivo', 'transferencia']));

        return $primeros + [Tesoreria::PAGAR_CON_CAJA => 'Con el efectivo de la caja del día'] + $medios;
    }

    /**
     * Precio de venta y costo de unos artículos con un proveedor, para completar las líneas de la compra.
     * Precio solo con «inventario.precios» y costo solo con «inventario.costos» (DatosEconomicos).
     */
    public function preciosProveedor(Request $request): JsonResponse
    {
        $d = $request->validate(['proveedor_id' => ['required', 'integer'], 'articulos' => ['required', 'array', 'max:50'], 'articulos.*' => ['integer']]);
        if (! StockProveedores::migrada()) {
            return response()->json([]);
        }
        $verPrecios = DatosEconomicos::mostrarPrecios($request->user());
        $verCostos = DatosEconomicos::mostrarCostos($request->user());
        $moneda = ProveedoresMoneda::migrada() ? DB::table('proveedores')->where('id', $d['proveedor_id'])->value('moneda') : null;
        $enPesos = $moneda === null || $moneda === '' || $moneda === Divisas::PRINCIPAL;
        $filas = DB::table('articulo_proveedor')->where('proveedor_id', $d['proveedor_id'])->whereIn('articulo_inventario_id', $d['articulos'])
            ->get(['articulo_inventario_id', 'precio_venta', 'coste_usdt']);

        return response()->json($filas->mapWithKeys(fn ($f) => [(int) $f->articulo_inventario_id => [
            'precio' => $verPrecios && $f->precio_venta !== null ? Dinero::normalizar((string) $f->precio_venta) : null,
            // El costo se carga en pesos: solo se sugiere si el proveedor trabaja en pesos.
            'costo' => $verCostos && $enPesos && $f->coste_usdt !== null ? Dinero::normalizar((string) $f->coste_usdt) : null,
        ]]));
    }

    /** Alta rápida de un artículo desde Nueva compra (nace con stock 0: lo suma la compra). */
    public function articuloNuevo(ArticuloInventarioRequest $request): JsonResponse
    {
        $a = AltaArticulo::crearRapido($request);

        return response()->json(['id' => $a->id, 'nombre' => Stock::nombre($a->fresh())]);
    }

    private static function fecha(mixed $valor): string
    {
        return is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) ? $valor : '';
    }
}
