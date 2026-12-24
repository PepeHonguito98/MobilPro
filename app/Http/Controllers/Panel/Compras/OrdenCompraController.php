<?php

namespace App\Http\Controllers\Panel\Compras;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Models\Faltante;
use App\Models\Marca;
use App\Models\OrdenCompra;
use App\Models\OrdenCompraItem;
use App\Models\OrdenReparacion;
use App\Models\Pedido;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Compras\OrdenesCompra;
use App\Support\Esquema\DivisasDinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Esquema\OrdenesCompra as Esquema;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\PersonalHoras;
use App\Support\Finanzas\Divisas;
use App\Support\Inventario\Stock;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Tesoreria\Bolsillo;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Retiros;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Órdenes de compra (la listita): ver la lista abierta y las en curso, ponerla en curso (la tomo yo o se la mando a
 * alguien por WhatsApp, con o sin efectivo de la caja), cerrarla al volver y anularla. Pedir un repuesto desde una orden.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class OrdenCompraController extends Controller
{
    /**
     * Lo que muestra el modal «Órdenes en curso» de Nueva compra.
     *
     * @return array<string, mixed>
     */
    public static function resumen(): array
    {
        if (! Esquema::migrada()) {
            return ['disponible' => false, 'abierta' => [], 'en_curso' => [], 'destinatarios' => [], 'texto' => ''];
        }
        $abierta = OrdenesCompra::abierta();

        return [
            'disponible' => true,
            'abierta' => $abierta->map(fn (Faltante $f) => ['id' => $f->id, 'descripcion' => $f->descripcion, 'cantidad' => $f->cantidad,
                'orden' => $f->orden?->numero, 'orden_id' => $f->orden_id, 'nota' => $f->nota, 'pidio' => $f->usuario?->name,
                'proveedor' => $f->proveedor?->nombre, 'proveedor_elegido' => $f->proveedor ? ['id' => $f->proveedor->id, 'nombre' => $f->proveedor->nombre] : null,
                'inventario' => $f->articulo_inventario_id !== null,
                'pedido' => Esquema::listaCompras() && $f->pedidoItem?->pedido ? ['id' => $f->pedidoItem->pedido->id, 'numero' => $f->pedidoItem->pedido->numero] : null,
            ])->values()->all(),
            'en_curso' => OrdenCompra::query()->with(['tomadaPor:id,name', 'retiro'])->withCount('items')->where('estado', 'en_curso')->orderBy('id')->get()
                ->map(fn (OrdenCompra $oc) => ['id' => $oc->id, 'numero' => $oc->numero, 'tiene' => $oc->tomadaPor?->name, 'medio' => $oc->getAttribute('medio'),
                    'desde' => $oc->tomada_at->format('d/m H:i'), 'renglones' => $oc->items_count,
                    'efectivo' => $oc->retiro ? Dinero::normalizar((string) $oc->retiro->getRawOriginal('importe')) : null])->values()->all(),
            'destinatarios' => OrdenesCompra::destinatarios(),
            'texto' => OrdenesCompra::texto('Lista de compras', $abierta),
        ];
    }

    /** Historial de las órdenes de compra (las listas que se tomaron), con filtros por estado, fechas y número. */
    public function index(Request $request): Response
    {
        Esquema::exigir();
        $filtros = [
            'estado' => array_key_exists((string) $request->query('estado'), OrdenCompra::ESTADOS) ? (string) $request->query('estado') : '',
            'desde' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('desde')) ? (string) $request->query('desde') : '',
            'hasta' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('hasta')) ? (string) $request->query('hasta') : '',
            'buscar' => mb_substr(trim((string) $request->query('buscar', '')), 0, 30),
        ];
        $verPrecios = DatosEconomicos::mostrarPrecios($request->user());
        $ordenes = OrdenCompra::query()->with(['tomadaPor:id,name', 'items:id,orden_compra_id,resultado,cantidad,costo_unitario'])
            ->when($filtros['estado'] !== '', fn ($q) => $q->where('estado', $filtros['estado']))
            ->when($filtros['desde'] !== '', fn ($q) => $q->where('tomada_at', '>=', Carbon::parse($filtros['desde'], CuentaCorriente::ZONA)->startOfDay()->utc()))
            ->when($filtros['hasta'] !== '', fn ($q) => $q->where('tomada_at', '<=', Carbon::parse($filtros['hasta'], CuentaCorriente::ZONA)->endOfDay()->utc()))
            ->when($filtros['buscar'] !== '', fn ($q) => $q->whereRaw('LOWER(numero) LIKE ?', ['%'.mb_strtolower($filtros['buscar']).'%']))
            ->orderByDesc('id')->paginate(30)->withQueryString();

        return Inertia::render('Compras/Ordenes', [
            'ordenes' => $ordenes->through(function (OrdenCompra $oc) use ($verPrecios) {
                $comprados = $oc->items->where('resultado', 'comprado');

                return [
                    'id' => $oc->id, 'numero' => $oc->numero, 'estado' => $oc->estado, 'estado_texto' => OrdenCompra::ESTADOS[$oc->estado] ?? $oc->estado,
                    'tomada' => $oc->tomada_at->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'tiene' => $oc->tomadaPor?->name,
                    'medio' => $oc->getAttribute('medio'), 'cerrada' => $oc->cerrada_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                    'renglones' => $oc->items->count(), 'comprados' => $comprados->count(),
                    'total' => $verPrecios && $oc->estado === 'cerrada'
                        ? $comprados->reduce(fn (string $t, OrdenCompraItem $i) => Dinero::sumar($t, Dinero::multiplicar(Dinero::normalizar((string) $i->costo_unitario), (string) $i->cantidad)), '0.00')
                        : null,
                ];
            }),
            'filtros' => $filtros,
            'estados' => OrdenCompra::ESTADOS,
        ]);
    }

    /** Un repuesto comprado para una orden que quedó en el inventario: lo carga a la orden quien hace de cajero. */
    public function aLaOrden(Request $request, OrdenCompraItem $item): RedirectResponse
    {
        OrdenesCompra::cargarALaOrden($item, $request->user());

        return back()->with('success', "«{$item->descripcion}» quedó cargado en la orden.");
    }

    /**
     * Orden de compra cerrada: el proveedor de un artículo comprado pasa a ser su favorito (también cambia el inventario).
     * Alcanza con registrar compras (decisión del propietario, enero de 2027).
     */
    public function favorito(Request $request, OrdenCompraItem $item): RedirectResponse
    {
        $nombre = OrdenesCompra::hacerFavorito($item, $request->user());

        return back()->with('success', "«{$nombre}» es ahora el proveedor favorito de «{$item->descripcion}».");
    }

    /** La lista abierta pasa a estar en curso. */
    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'tomada_por' => ['nullable', 'integer'],
            'enviada' => ['boolean'],
            'efectivo' => ['nullable', 'string', 'max:20'],
            'faltantes' => ['nullable', 'array', 'max:500'],
            'faltantes.*' => ['integer'],
            'medio' => ['nullable', 'string', 'in:efectivo,transferencia'],
            'origenes' => ['nullable', 'array', 'max:12'],
            'origenes.*.cuenta_financiera_id' => ['nullable', 'integer'],
            'origenes.*.importe' => ['nullable', 'string', 'max:20'],
        ]);
        $oc = OrdenesCompra::ponerEnCurso($d, $request->user());

        return redirect()->route('panel.compras.ordenes.show', $oc)->with('success', "Orden de compra {$oc->numero} en curso.");
    }

    public function show(Request $request, OrdenCompra $ordenCompra): Response
    {
        Esquema::exigir();
        $ordenCompra->load(['items.orden:id,numero,estado', 'items.articulo.dispositivos.marca', 'items.proveedor:id,nombre', 'tomadaPor:id,name', 'retiro',
            ...(Esquema::listaCompras() ? ['items.pedidoItem.pedido:id,numero'] : [])]);
        $u = $request->user();
        $retiro = $ordenCompra->retiro;
        $verPrecios = DatosEconomicos::mostrarPrecios($u);
        // Proveedor favorito de cada artículo comprado («articulo:proveedor»).
        $articulos = $ordenCompra->items->pluck('articulo_inventario_id')->filter()->unique()->values();
        $favoritos = $articulos->isEmpty() ? collect() : DB::table('articulo_proveedor')->whereIn('articulo_inventario_id', $articulos)->where('preferido', true)
            ->get(['articulo_inventario_id', 'proveedor_id'])->map(fn ($v) => $v->articulo_inventario_id.':'.$v->proveedor_id);

        return Inertia::render('Compras/OrdenCompra', [
            'orden_compra' => [
                'id' => $ordenCompra->id, 'numero' => $ordenCompra->numero, 'estado' => $ordenCompra->estado,
                'estado_texto' => OrdenCompra::ESTADOS[$ordenCompra->estado] ?? $ordenCompra->estado,
                'tiene' => $ordenCompra->tomadaPor?->name, 'desde' => $ordenCompra->tomada_at->format('d/m/Y H:i'),
                'cerrada' => $ordenCompra->cerrada_at?->format('d/m/Y H:i'), 'pago' => $ordenCompra->pago, 'motivo_anulacion' => $ordenCompra->motivo_anulacion,
                'medio' => $ordenCompra->getAttribute('medio'),
                'retiro' => $retiro ? [
                    'importe' => Dinero::normalizar((string) $retiro->getRawOriginal('importe')),
                    'sin_rendir' => Dinero::restar(Dinero::normalizar((string) $retiro->getRawOriginal('importe')), Retiros::rendidoParcial($retiro)),
                    'pendiente' => $retiro->estado() === 'pendiente',
                    'puede_cargar' => $retiro->estado() === 'pendiente' && ((int) $retiro->user_id === $u->id || $u->can('caja.supervisar')),
                ] : null,
            ],
            'items' => $ordenCompra->items->map(fn (OrdenCompraItem $i) => [
                'id' => $i->id, 'descripcion' => $i->descripcion, 'cantidad_pedida' => $i->cantidad_pedida, 'nota' => $i->nota,
                'orden' => $i->orden ? ['id' => $i->orden->id, 'numero' => $i->orden->numero] : null,
                'pedido' => Esquema::listaCompras() && $i->pedidoItem?->pedido ? ['id' => $i->pedidoItem->pedido->id, 'numero' => $i->pedidoItem->pedido->numero] : null,
                'resultado' => $i->resultado, 'resultado_texto' => OrdenCompraItem::RESULTADOS[$i->resultado] ?? $i->resultado,
                'articulo' => $i->articulo ? ['id' => $i->articulo->id, 'nombre' => Stock::nombre($i->articulo),
                    // Para encontrarlo en el listado del inventario («Ver en el inventario»).
                    'categoria' => $i->articulo->getAttribute('categoria'), 'buscar' => self::textoParaBuscar($i->articulo),
                    'precio' => $verPrecios && $i->articulo->getRawOriginal('precio_venta') !== null ? Dinero::normalizar((string) $i->articulo->getRawOriginal('precio_venta')) : null] : null,
                'proveedor' => $i->proveedor ? ['id' => $i->proveedor->id, 'nombre' => $i->proveedor->nombre] : null,
                // Si ese proveedor ya es el favorito (preferido) del artículo; null sin artículo o sin proveedor.
                'favorito' => $i->articulo && $i->proveedor_id !== null ? $favoritos->contains($i->articulo->id.':'.$i->proveedor_id) : null,
                'cantidad' => $i->cantidad, 'costo_unitario' => $i->costo_unitario !== null ? Dinero::normalizar((string) $i->costo_unitario) : null,
                'precio_venta' => $verPrecios && $i->precio_venta !== null ? Dinero::normalizar((string) $i->precio_venta) : null, 'destino' => $i->destino,
            ])->values()->all(),
            'texto' => OrdenesCompra::texto("Orden de compra {$ordenCompra->numero}", $ordenCompra->items),
            // La lista escrita para pasarle a quien sale a comprar (copiar y pegar), mientras está en curso.
            'texto_para_pasar' => $ordenCompra->estado === 'en_curso' ? OrdenesCompra::textoParaQuienVa($ordenCompra) : null,
            'destinatarios' => OrdenesCompra::destinatarios(),
            'cuentas' => DivisasDinero::migrada() ? Cuentas::paraPago() : [],
            // C2: de dónde más pudo salir el efectivo al cerrar (solo para quien puede registrar salidas de plata).
            'efectivo_extra' => $ordenCompra->estado === 'en_curso' && $u->can('caja.retirar') && Etapa1Tesoreria::migrada() ? [
                'cuentas' => collect(Cuentas::listar(true))->filter(fn (array $c) => $c['medio'] === 'efectivo' && $c['moneda'] === Divisas::PRINCIPAL && $c['id'] !== Bolsillo::id())
                    ->map(fn (array $c) => ['valor' => (string) $c['id'], 'texto' => $c['nombre']])->values()->all(),
                'socios' => PersonalHoras::migrada() ? Bolsillo::socios($u) : [],
            ] : null,
            'divisas' => DivisasDinero::migrada() ? Divisas::opciones() : [],
            'marcas' => Marca::query()->orderBy('nombre')->get(['id', 'nombre']),
            'categorias' => P01Complemento::migrada() ? ArticuloInventario::CATEGORIAS : null,
        ]);
    }

    /** Lo que se escribe en el buscador del inventario para encontrar el artículo: su equipo principal o su marca y modelo. */
    private static function textoParaBuscar(ArticuloInventario $articulo): string
    {
        $principal = $articulo->dispositivos->first(fn ($d) => (bool) $d->pivot->principal) ?? $articulo->dispositivos->first();

        return trim($principal ? ($principal->marca?->nombre.' '.$principal->modelo) : ($articulo->marca.' '.$articulo->modelo));
    }

    public function cerrar(Request $request, OrdenCompra $ordenCompra): RedirectResponse
    {
        $d = $request->validate([
            'pago' => ['nullable', 'string', 'in:retiro,cuentas'],
            'vuelto' => ['nullable', 'string', 'max:20'],
            // Volvió más vuelto del esperado: la diferencia entra como sobrante de caja (lo confirma quien cierra).
            'sobrante' => ['nullable', 'boolean'],
            'pagos' => ['nullable', 'array', 'max:10'],
            'pagos.*.cuenta_financiera_id' => ['required', 'integer'],
            'pagos.*.importe' => ['nullable', 'string', 'max:20'],
            'pagos.*.importe_moneda' => ['nullable', 'string', 'max:20'],
            'pagos.*.cotizacion' => ['nullable', 'string', 'max:20'],
            // C2: efectivo que se puso de otro lado (otra cuenta de efectivo o el bolsillo de un socio).
            'extras' => ['nullable', 'array', 'max:10'],
            'extras.*.tipo' => ['required', 'string', 'in:cuenta,socio'],
            'extras.*.cuenta_financiera_id' => ['nullable', 'integer'],
            'extras.*.socio_id' => ['nullable', 'integer'],
            'extras.*.modo' => ['nullable', 'string', 'in:aporte,devolver'],
            'extras.*.importe' => ['nullable', 'string', 'max:20'],
            'items' => ['required', 'array', 'max:500'],
            'items.*.resultado' => ['required', 'string', 'in:comprado,no_comprado'],
            'items.*.articulo_inventario_id' => ['nullable', 'integer'],
            'items.*.cantidad' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'items.*.costo_unitario' => ['nullable', 'string', 'max:20'],
            'items.*.precio_venta' => ['nullable', 'string', 'max:20'],
            'items.*.proveedor_id' => ['nullable', 'integer'],
            'items.*.destino' => ['nullable', 'string', 'in:orden,inventario,pedido'],
        ], ['items.*.resultado.required' => 'Indicá si se compró cada renglón.']);
        // El precio de venta solo lo fija quien ve precios.
        if (! DatosEconomicos::mostrarPrecios($request->user())) {
            $d['items'] = array_map(fn (array $i) => ['precio_venta' => null] + $i, $d['items']);
        }
        OrdenesCompra::cerrar($ordenCompra, $d, $request->user());

        return redirect()->route('panel.compras.ordenes.show', $ordenCompra)->with('success', "Orden de compra {$ordenCompra->numero} cerrada: lo comprado quedó registrado.");
    }

    /** C1: suma a esta orden de compra en curso algo que no estaba en la lista. */
    public function agregarItem(Request $request, OrdenCompra $ordenCompra): RedirectResponse
    {
        $d = $request->validate([
            'articulo_inventario_id' => ['nullable', 'integer', 'exists:articulos_inventario,id'],
            'descripcion' => ['nullable', 'required_without:articulo_inventario_id', 'string', 'min:2', 'max:200'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:10000'],
            'nota' => ['nullable', 'string', 'max:500'],
        ], ['descripcion.required_without' => 'Elegí un artículo o escribí qué se compró.']);
        $item = OrdenesCompra::agregarAEnCurso($ordenCompra, $d, $request->user());

        return back()->with('success', "«{$item->descripcion}» se sumó a la orden de compra {$ordenCompra->numero}.");
    }

    public function anular(Request $request, OrdenCompra $ordenCompra): RedirectResponse
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:500']], ['motivo.min' => 'Explicá por qué se anula (mínimo 5 caracteres).']);
        OrdenesCompra::anular($ordenCompra, $d['motivo'], $request->user());

        return redirect()->route('panel.compras.create')->with('success', "Orden de compra {$ordenCompra->numero} anulada: sus renglones volvieron a la lista.");
    }

    /** Suma un renglón a la lista de compras (para el stock). */
    public function agregar(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'articulo_inventario_id' => ['nullable', 'integer', 'exists:articulos_inventario,id'],
            'descripcion' => ['nullable', 'required_without:articulo_inventario_id', 'string', 'min:2', 'max:200'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:1000'],
            'proveedor_id' => ['nullable', 'integer', 'exists:proveedores,id'],
            'nota' => ['nullable', 'string', 'max:500'],
            'orden' => ['nullable', 'string', 'max:30'],
        ], ['descripcion.required_without' => 'Elegí un artículo o escribí qué hay que comprar.']);
        abort_if(filled($d['orden'] ?? null) && ! $request->user()->can('ordenes.ver'), 403, 'No podés ver órdenes.');
        $f = OrdenesCompra::agregar($d, $request->user());

        return back()->with('success', "Agregado a la lista: {$f->cantidad} × {$f->descripcion}.");
    }

    /** Cambia las unidades, el proveedor o la nota de un renglón de la lista. */
    public function editar(Request $request, Faltante $faltante): RedirectResponse
    {
        $d = $request->validate([
            'cantidad' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'proveedor_id' => ['sometimes', 'nullable', 'integer', 'exists:proveedores,id'],
            'nota' => ['sometimes', 'nullable', 'string', 'max:500'],
            'orden' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);
        abort_if(array_key_exists('orden', $d) && ! $request->user()->can('ordenes.ver'), 403, 'No podés ver órdenes.');
        OrdenesCompra::editar($faltante, $d);

        return back();
    }

    /** Saca un renglón de la lista. */
    public function quitar(Request $request, Faltante $faltante): RedirectResponse
    {
        OrdenesCompra::quitar($faltante, $request->user());

        return back()->with('success', "Quitado de la lista: {$faltante->descripcion}.");
    }

    /** Lo que le falta a un pedido de cliente pasa a la lista de compras. */
    public function desdePedido(Request $request, Pedido $pedido): RedirectResponse
    {
        // Lo manda quien registra compras o quien crea pedidos (como el técnico desde su orden); tomar y cerrar la lista, no.
        abort_unless($request->user()->can('compras.registrar') || $request->user()->can('ventas.crear'), 403);
        $d = $request->validate(['orden_compra_id' => ['nullable', 'integer']]);
        $n = OrdenesCompra::desdePedido($pedido, $request->user(), isset($d['orden_compra_id']) ? (int) $d['orden_compra_id'] : null);
        $donde = isset($d['orden_compra_id']) ? 'la orden de compra en curso' : 'la lista de compras';

        return back()->with('success', $n === 1 ? "Se agregó 1 renglón a {$donde}." : "Se agregaron {$n} renglones a {$donde}.");
    }

    /** Un técnico pide un repuesto desde la orden (aunque no haya stock ni esté en el inventario). */
    public function pedirDesdeOrden(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate([
            'articulo_inventario_id' => ['nullable', 'integer', 'exists:articulos_inventario,id'],
            'descripcion' => ['nullable', 'required_without:articulo_inventario_id', 'string', 'min:2', 'max:200'],
            'cantidad' => ['required', 'integer', 'min:1', 'max:1000'],
            'nota' => ['nullable', 'string', 'max:500'],
            'orden_compra_id' => ['nullable', 'integer'],
        ], ['descripcion.required_without' => 'Elegí un artículo o escribí qué repuesto hace falta.']);
        $f = OrdenesCompra::pedirDesdeOrden($orden, $d, $request->user());
        $donde = ! empty($d['orden_compra_id']) ? 'Se sumó a la orden de compra en curso.' : 'Quedó en la lista de compras.';

        return back()->with('success', "Pedido: {$f->cantidad} × {$f->descripcion}. {$donde}");
    }
}
