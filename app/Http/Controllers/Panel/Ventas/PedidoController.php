<?php

namespace App\Http\Controllers\Panel\Ventas;

use App\Http\Controllers\Controller;
use App\Http\Requests\ArticuloInventarioRequest;
use App\Models\MedioPago;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\Billetera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clientes\Excedente;
use App\Support\Compras\OrdenesCompra;
use App\Support\Esquema\OrdenesCompra as EsquemaOrdenesCompra;
use App\Support\Finanzas\Transferencias;
use App\Support\Inventario\AltaArticulo;
use App\Support\Inventario\Stock;
use App\Support\Tesoreria\Cuentas;
use App\Support\Ventas\ComprobanteParaEnviar;
use App\Support\Ventas\Pedidos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pedidos de clientes: se crean desde «Nueva venta» (selector Venta | Pedido) y se listan en Historial de ventas.
 * La lógica está en App\Support\Ventas\Pedidos.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class PedidoController extends Controller
{
    /** Filtro del listado: los pedidos que no se transformaron en venta (abiertos y cancelados). */
    private const SIN_VENTA = 'sin_venta';

    public function index(Request $request): Response
    {
        Pedidos::exigir();
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            // «sin_venta»: los que no se transformaron en venta (abiertos y cancelados).
            'estado' => array_key_exists((string) $request->query('estado'), Pedido::ESTADOS) || $request->query('estado') === self::SIN_VENTA ? (string) $request->query('estado') : '',
        ];
        $pedidos = Pedido::query()->with(['cliente:id,nombre,apellido,deleted_at', 'items', 'usuario:id,name', 'venta:id,numero'])
            ->when($filtros['estado'] === self::SIN_VENTA, fn ($q) => $q->whereIn('estado', ['abierto', 'cancelado']))
            ->when($filtros['estado'] !== '' && $filtros['estado'] !== self::SIN_VENTA, fn ($q) => $q->where('estado', $filtros['estado']))
            ->when($filtros['buscar'] !== '', function ($q) use ($filtros) {
                $like = Normalizador::contiene($filtros['buscar']);
                $q->where(fn ($q) => $q->whereRaw(Normalizador::columna('numero').' LIKE ? ESCAPE \'!\'', [$like])
                    ->orWhereHas('cliente', fn ($c) => $c->withTrashed()->buscar($filtros['buscar']))
                    ->orWhereHas('items', fn ($i) => $i->whereRaw(Normalizador::columna('descripcion').' LIKE ? ESCAPE \'!\'', [$like])));
            })
            ->orderByRaw("CASE WHEN estado = 'abierto' THEN 0 ELSE 1 END")->orderByDesc('id')
            ->paginate(25)->withQueryString();
        $senias = CuentaCorriente::totalesDeOrigenes(collect($pedidos->items()));

        return Inertia::render('Ventas/Pedidos', [
            'pedidos' => $pedidos->through(fn (Pedido $p) => [
                'id' => $p->id, 'numero' => $p->numero, 'fecha' => $p->fecha->format('d/m/Y H:i'), 'cliente' => $p->cliente?->nombreCompleto(),
                'items' => $p->items->map(fn (PedidoItem $i) => "{$i->cantidad} × {$i->descripcion}")->join(', '),
                'total' => Pedidos::total($p), 'senia' => $senias[$p->id]['pagado'] ?? '0.00',
                'estado' => $p->estado, 'situacion' => Pedidos::situacion($p), 'venta' => $p->venta?->numero, 'usuario' => $p->usuario?->name,
                // Días que lleva (abierto) o que llevó hasta cancelarse; fecha y motivo de la cancelación.
                // Días de calendario: «fecha» se guarda en hora local; «cerrado_at» y now(), en UTC.
                'dias' => (int) Carbon::parse($p->fecha->format('Y-m-d'))->diffInDays(Carbon::parse(
                    ($p->estado === 'cancelado' && $p->cerrado_at ? $p->cerrado_at->copy() : now())->timezone(CuentaCorriente::ZONA)->format('Y-m-d'))),
                'cerrado' => $p->estado === 'cancelado' ? $p->cerrado_at?->timezone(CuentaCorriente::ZONA)->format('d/m/Y H:i') : null,
                'motivo' => $p->estado === 'cancelado' ? $p->motivo_cancelacion : null,
            ]),
            'filtros' => $filtros,
            'estados' => Pedido::ESTADOS,
            'abiertos' => Pedido::query()->where('estado', 'abierto')->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Pedidos::exigir();
        $datos = $this->validar($request, [
            'cliente_id' => ['required', 'integer', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            'lineas' => ['required', 'array', 'min:1', 'max:30'],
            'lineas.*.id' => ['required', 'integer', 'min:1'],
            'lineas.*.cantidad' => ['required', 'integer', 'min:1', 'max:999'],
            'lineas.*.precio' => ['nullable', 'regex:/^\d{1,12}\.\d{2}$/'],
            'lineas.*.proveedor_id' => ['nullable', 'integer', 'min:1'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            // Lo que falta va a la lista de compras (abierta o a una orden de compra en curso).
            'a_la_lista' => ['boolean'],
            'orden_compra_id' => ['nullable', 'integer'],
        ], ['cliente_id.required' => 'Un pedido necesita el cliente.', 'lineas.required' => 'Agregá al menos un artículo.', 'lineas.min' => 'Agregá al menos un artículo.']);
        if (($datos['pagos'] ?? []) !== [] && ! $request->user()->can('ventas.cobrar')) {
            abort(403);
        }
        Transferencias::exigirEleccion($datos['pagos'] ?? []);
        $aLaLista = ! empty($datos['a_la_lista']) && EsquemaOrdenesCompra::listaCompras();
        $ordenCompraId = ! empty($datos['orden_compra_id']) ? (int) $datos['orden_compra_id'] : null;
        unset($datos['a_la_lista'], $datos['orden_compra_id']);
        [$pedido, $agregados] = DB::transaction(function () use ($datos, $request, $aLaLista, $ordenCompraId) {
            $pedido = Pedidos::crear($datos, $request->user());

            return [$pedido, $aLaLista ? OrdenesCompra::desdePedido($pedido, $request->user(), $ordenCompraId, true) : 0];
        });
        $senia = Pedidos::senado($pedido);

        return redirect()->route('panel.pedidos.show', $pedido)->with('success', "Pedido {$pedido->numero} creado"
            .(Dinero::esPositivo($senia) ? ' con '.Dinero::formatear($senia).' de seña (entró a la caja y queda a favor del cliente).' : ' sin seña.')
            .($agregados > 0 ? ' Lo que falta quedó en la lista de compras.' : ''));
    }

    public function show(Request $request, Pedido $pedido): Response
    {
        $pedido->load(['items.articulo:id,stock', 'cliente', 'usuario:id,name', 'venta:id,numero']);
        $compras = ProveedorMovimiento::query()->with('proveedor:id,nombre')->whereIn('id', $pedido->items->pluck('compra_id')->filter())->get()->keyBy('id');
        // Proveedor elegido en cada artículo (columna de la migración 2027_01_08; sin ella, ninguno).
        $elegidos = $pedido->items->pluck('proveedor_id')->filter()->unique();
        $proveedores = $elegidos->isEmpty() ? collect() : Proveedor::query()->whereIn('id', $elegidos)->pluck('nombre', 'id');
        $total = Pedidos::total($pedido);
        $senia = Pedidos::senado($pedido);
        $usuario = $request->user();

        return Inertia::render('Ventas/Pedido', [
            // V2: comprobante para mandarle al cliente (texto con emojis e imagen).
            'para_enviar' => ComprobanteParaEnviar::dePedido($pedido),
            'pedido' => [
                'id' => $pedido->id, 'numero' => $pedido->numero, 'fecha' => $pedido->fecha->format('d/m/Y H:i'),
                'estado' => $pedido->estado, 'estado_texto' => Pedido::ESTADOS[$pedido->estado] ?? $pedido->estado, 'situacion' => Pedidos::situacion($pedido),
                'cliente' => ['id' => $pedido->cliente_id, 'nombre' => $pedido->cliente?->nombreCompleto()],
                'observaciones' => $pedido->observaciones, 'usuario' => $pedido->usuario?->name,
                'items' => $pedido->items->map(fn (PedidoItem $i) => [
                    'id' => $i->id, 'articulo_id' => $i->articulo_inventario_id, 'descripcion' => $i->descripcion, 'cantidad' => $i->cantidad,
                    'reservado' => $i->reservado, 'precio' => $i->getRawOriginal('precio') === null ? null : Dinero::normalizar((string) $i->getRawOriginal('precio')),
                    'stock' => $i->articulo?->stock,
                    'proveedor' => $i->proveedor_id !== null ? ($proveedores[$i->proveedor_id] ?? null) : null,
                    'compra' => ($c = $compras->get($i->compra_id)) ? ['id' => $c->id, 'proveedor' => $c->proveedor?->nombre, 'proveedor_id' => $c->proveedor_id, 'fecha' => $c->fecha->format('d/m/Y')] : null,
                ])->all(),
                'total' => $total,
                'senia' => $senia,
                'falta' => $total === null ? null : (Dinero::esPositivo(Dinero::restar($total, $senia)) ? Dinero::restar($total, $senia) : '0.00'),
                'venta' => $pedido->venta ? ['id' => $pedido->venta->id, 'numero' => $pedido->venta->numero] : null,
                'cerrado_at' => $pedido->cerrado_at?->timezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                'motivo_cancelacion' => $pedido->motivo_cancelacion,
            ],
            'saldo_disponible' => Billetera::disponible($pedido->cliente_id, $pedido),
            'medios' => MedioPago::opciones(),
            'cuentas_cobro' => Cuentas::paraCobro(),
            'pide_llegada' => Transferencias::activa(),
            'permite' => [
                'cobrar' => $usuario->can('ventas.cobrar'),
                'entregar' => $usuario->can('ventas.crear'),
                'cancelar' => $usuario->can('ventas.anular'),
                'comprar' => $usuario->can('compras.registrar'),
                // Mandar lo que falta a la lista de compras: quien registra compras o quien crea pedidos.
                'a_la_lista' => EsquemaOrdenesCompra::listaCompras() && ($usuario->can('compras.registrar') || $usuario->can('ventas.crear')),
            ],
            'compras_en_curso' => OrdenesCompra::enCurso(),
        ]);
    }

    public function senia(Request $request, Pedido $pedido): RedirectResponse
    {
        $datos = $this->validar($request, [], [], true);
        Transferencias::exigirEleccion($datos['pagos']);
        Pedidos::senia($pedido, $datos['pagos'], $request->user());

        return back()->with('success', 'Seña registrada: entró a la caja y queda a favor del cliente.');
    }

    public function precios(Request $request, Pedido $pedido): RedirectResponse
    {
        $dinero = fn ($v) => $v === null || $v === '' ? null : (Dinero::desdeEntrada((string) $v) ?? $v);
        $request->merge(['precios' => collect((array) $request->input('precios', []))->map($dinero)->all()]);
        $d = $request->validate(['precios' => ['required', 'array'], 'precios.*' => ['nullable', 'regex:/^\d{1,12}\.\d{2}$/']], ['precios.*.regex' => 'Precio no válido.']);
        Pedidos::precios($pedido, $d['precios']);

        return back()->with('success', 'Precio guardado.');
    }

    public function reservar(Pedido $pedido): RedirectResponse
    {
        $apartadas = Pedidos::reservar($pedido);

        return back()->with($apartadas > 0 ? 'success' : 'error', $apartadas > 0
            ? "Se apartaron {$apartadas} ".($apartadas === 1 ? 'unidad' : 'unidades').' del stock para el pedido.'
            : 'No hay stock libre para apartar: registrá la compra cuando llegue.');
    }

    public function entregar(Request $request, Pedido $pedido): RedirectResponse
    {
        $datos = $this->validar($request, [
            'excedente' => ['nullable', Rule::in(array_keys(Excedente::DESTINOS))],
        ]);
        if (($datos['pagos'] ?? []) !== [] && ! $request->user()->can('ventas.cobrar')) {
            abort(403);
        }
        Transferencias::exigirEleccion($datos['pagos'] ?? []);
        $venta = Pedidos::entregar($pedido, $datos['pagos'] ?? [], $datos['excedente'] ?? null, $request->user());

        return redirect()->route('panel.ventas.show', $venta)->with('success', "Pedido {$pedido->numero} entregado: se creó la venta {$venta->numero} con la seña aplicada. El stock se descontó.");
    }

    public function cancelar(Request $request, Pedido $pedido): RedirectResponse
    {
        $d = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
            'senia' => ['required', Rule::in(['a_favor', 'devolver'])],
            'medio' => ['nullable', 'required_if:senia,devolver', Rule::in(MedioPago::claves())],
            'cuenta_financiera_id' => ['nullable', 'integer'],
        ], ['motivo.required' => 'Explicá por qué se cancela el pedido.', 'motivo.min' => 'Explicá por qué se cancela el pedido.', 'medio.required_if' => 'Elegí con qué medio se devuelve la seña.']);
        Pedidos::cancelar($pedido, $d['motivo'], $d['senia'] === 'devolver' ? ['medio' => $d['medio'], 'cuenta_financiera_id' => $d['cuenta_financiera_id'] ?? null] : null, $request->user());

        return back()->with('success', "Pedido {$pedido->numero} cancelado.".($d['senia'] === 'devolver' ? ' La seña se devolvió por caja.' : ' La seña queda a favor del cliente.'));
    }

    /** Alta rápida de un artículo para pedirlo (nace con stock 0; lo suma la compra). */
    public function articuloNuevo(ArticuloInventarioRequest $request): JsonResponse
    {
        Pedidos::exigir();
        $a = AltaArticulo::crearRapido($request);

        return response()->json(['id' => $a->id, 'nombre' => Stock::nombre($a->fresh())]);
    }

    /**
     * Valida los pagos (seña o cobro al entregar) junto con las reglas propias de la acción.
     *
     * @param  array<string, mixed>  $reglas
     * @param  array<string, string>  $mensajes
     * @return array<string, mixed>
     */
    private function validar(Request $request, array $reglas, array $mensajes = [], bool $pagosObligatorios = false): array
    {
        $dinero = fn ($v) => $v === null || $v === '' ? null : (Dinero::desdeEntrada((string) $v) ?? $v);
        $request->merge([
            'lineas' => collect((array) $request->input('lineas', []))->map(fn ($l) => is_array($l) ? array_merge($l, ['precio' => $dinero($l['precio'] ?? null)]) : $l)->all(),
            'pagos' => collect((array) $request->input('pagos', []))->map(fn ($p) => is_array($p) ? array_merge($p, ['importe' => $dinero($p['importe'] ?? null)]) : $p)
                ->filter(fn ($p) => ! is_array($p) || $p['importe'] !== null)->values()->all(),
        ]);

        return $request->validate($reglas + [
            'pagos' => [$pagosObligatorios ? 'required' : 'nullable', 'array', 'max:6'],
            'pagos.*.medio' => ['required', Rule::in(MedioPago::claves())],
            'pagos.*.importe' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'],
            'pagos.*.cuenta_financiera_id' => ['nullable', 'integer'],
            'pagos.*.llegada' => ['nullable', Rule::in(array_keys(Transferencias::LLEGADAS))],
        ], $mensajes + ['pagos.required' => 'Escribí el importe de la seña.', 'pagos.*.importe.regex' => 'Importe no válido.']);
    }
}
