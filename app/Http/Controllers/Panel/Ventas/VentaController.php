<?php

namespace App\Http\Controllers\Panel\Ventas;

use App\Http\Controllers\Controller;
use App\Http\Requests\ArticuloInventarioRequest;
use App\Models\ArticuloInventario;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\InventarioMovimiento;
use App\Models\Marca;
use App\Models\MedioPago;
use App\Models\Pedido;
use App\Models\User;
use App\Models\Venta;
use App\Models\VentaDetalle;
use App\Models\VentaDevolucion;
use App\Models\VentaDevolucionDetalle;
use App\Models\VentaPago;
use App\Support\Ajustes\Apariencia;
use App\Support\Ajustes\Negocio;
use App\Support\Avatar\ModoAvatar;
use App\Support\Avatar\Papelera;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\Billetera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clientes\Excedente;
use App\Support\Compras\OrdenesCompra;
use App\Support\Esquema\Etapa22;
use App\Support\Esquema\OrdenesCompra as EsquemaOrdenesCompra;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\Pedidos as EsquemaPedidos;
use App\Support\Finanzas\Margen;
use App\Support\Finanzas\Transferencias;
use App\Support\Impuestos\Desglose;
use App\Support\Inventario\AltaArticulo;
use App\Support\Inventario\NombreArticulo;
use App\Support\Inventario\Stock;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\CuentasPorCategoria;
use App\Support\Ventas\ComprobanteParaEnviar;
use App\Support\Ventas\Devoluciones;
use App\Support\Ventas\HistorialVentas;
use App\Support\Ventas\RegistroVentas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Ventas (/panel/ventas): panel con indicadores y listado, punto de venta, ficha,
 * pagos posteriores, anulación y devoluciones parciales. Las reglas (stock, cuenta
 * corriente, numeración) están en App\Support\Ventas\RegistroVentas.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class VentaController extends Controller
{
    public function index(Request $request): Response
    {
        $filtros = [
            'buscar' => trim((string) $request->query('buscar', '')),
            'estado' => array_key_exists((string) $request->query('estado'), Venta::ESTADOS) ? (string) $request->query('estado') : '',
            'desde' => self::fecha($request->query('desde')),
            'hasta' => self::fecha($request->query('hasta')),
            'vendedor' => $request->integer('vendedor') ?: '',
        ];

        // Caja, etapa D: sin el historial completo, solo las ventas del día y las de pago pendiente.
        $completo = HistorialVentas::completo($request->user());
        $ventas = Venta::query()
            ->with(['cliente:id,nombre,apellido,deleted_at', 'usuario:id,name', 'detalles:id,venta_id,descripcion,cantidad', 'pagos:id,venta_id,medio'])
            ->withCount('detalles')
            ->when(! $completo, fn ($q) => HistorialVentas::limitar($q))
            ->when($filtros['buscar'] !== '', fn ($q) => self::filtrarBusqueda($q, $filtros['buscar']))
            ->when($filtros['estado'] !== '', fn ($q) => $q->where('estado', $filtros['estado']))
            ->when($filtros['desde'] !== '', fn ($q) => $q->where('fecha', '>=', $filtros['desde'].' 00:00:00'))
            ->when($filtros['hasta'] !== '', fn ($q) => $q->where('fecha', '<=', $filtros['hasta'].' 23:59:59'))
            ->when($filtros['vendedor'] !== '', fn ($q) => $q->where('user_id', $filtros['vendedor']))
            ->orderByDesc('fecha')->orderByDesc('id')
            ->paginate(25)->withQueryString()
            ->through(fn (Venta $v) => self::fila($v));

        $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
        $deHoy = Venta::query()->where('estado', '!=', 'anulada')->whereBetween('fecha', ["{$hoy} 00:00:00", "{$hoy} 23:59:59"]);
        $totalHoy = (clone $deHoy)->pluck('total')->reduce(fn ($s, $t) => Dinero::sumar($s, Dinero::normalizar($t)), '0.00');
        $devueltoHoy = VentaDevolucion::query()->whereBetween('created_at', [now(CuentaCorriente::ZONA)->startOfDay()->utc(), now(CuentaCorriente::ZONA)->endOfDay()->utc()])
            ->pluck('importe')->reduce(fn ($s, $t) => Dinero::sumar($s, Dinero::normalizar($t)), '0.00');

        $masVendidos = ! $completo ? collect() : VentaDetalle::query()
            ->join('ventas', 'ventas.id', '=', 'venta_detalles.venta_id')
            ->where('ventas.estado', '!=', 'anulada')
            ->where('ventas.fecha', '>=', now(CuentaCorriente::ZONA)->subDays(30)->format('Y-m-d 00:00:00'))
            // Complemento P01: las líneas «Otro» no son un producto (cada una es un texto distinto).
            ->where('producto_tipo', '!=', RegistroVentas::LINEA_OTRO)
            ->selectRaw('producto_tipo, producto_id, MAX(descripcion) AS descripcion, SUM(cantidad - cantidad_devuelta) AS unidades')
            ->groupBy('producto_tipo', 'producto_id')
            ->orderByDesc('unidades')->limit(5)->get()
            ->map(fn ($d) => ['descripcion' => $d->descripcion, 'tipo' => $d->producto_tipo, 'unidades' => (int) $d->unidades])
            ->filter(fn ($d) => $d['unidades'] > 0)->values();

        return Inertia::render('Ventas/Index', [
            'ventas' => $ventas,
            'filtros' => $filtros,
            'estados' => Venta::ESTADOS,
            'vendedores' => User::orderBy('name')->get(['id', 'name']),
            'indicadores' => [
                'total_hoy' => $totalHoy,
                'devuelto_hoy' => $devueltoHoy,
                'operaciones_hoy' => (clone $deHoy)->count(),
                'pendientes' => Venta::where('estado', 'pendiente')->count(),
                'anuladas_30' => $completo ? Venta::where('estado', 'anulada')->where('fecha', '>=', now(CuentaCorriente::ZONA)->subDays(30)->format('Y-m-d 00:00:00'))->count() : null,
            ],
            'mas_vendidos' => $masVendidos,
            'historial_completo' => HistorialVentas::muestraCompleto($request->user()),
            'pedidos_abiertos' => EsquemaPedidos::migrada() ? Pedido::query()->where('estado', 'abierto')->count() : null,
        ]);
    }

    /**
     * V1: artículo que está en el local pero nunca se cargó. Se crea desde la venta con las unidades que hay y su
     * precio, y vuelve listo para agregarse al carrito.
     */
    public function articuloNuevo(ArticuloInventarioRequest $request): JsonResponse
    {
        $stock = (int) $request->validated('stock');
        if ($stock < 1) {
            throw ValidationException::withMessages(['stock' => 'Indicá cuántas unidades hay en el local (al menos 1).']);
        }
        $a = AltaArticulo::crearRapido($request, $stock)->fresh();
        $precio = $a->getRawOriginal('precio_venta');

        return response()->json(['id' => $a->id, 'nombre' => Stock::nombre($a), 'stock' => (int) $a->stock,
            'precio' => $precio === null ? null : Dinero::normalizar((string) $precio)]);
    }

    public function create(Request $request): Response
    {
        $cliente = $request->integer('cliente') ? Cliente::query()->select('clientes.*')->conCuenta()->find($request->integer('cliente')) : null;

        return Inertia::render('Ventas/Create', [
            'medios' => MedioPago::opciones(),
            // Cuenta financiera de cada pago: se propone la del medio por defecto y se puede cambiar.
            'cuentas_cobro' => Cuentas::paraCobro(),
            // Medios cuya cuenta, sin elegir, sale de la categoría de lo vendido (CuentasPorCategoria).
            'medios_por_categoria' => CuentasPorCategoria::medios(),
            'pide_llegada' => Transferencias::activa(),
            // Etapa 3A: alícuotas activas para discriminar neto, impuesto y total (vacío en una base sin migrar).
            'alicuotas' => Desglose::opciones(),
            // Etapa 22: el saldo a favor del cliente se puede usar como medio (sin caja) en bases migradas.
            'saldo_habilitado' => Etapa22::migrada(),
            // Pedidos: selector «Venta | Pedido» (false en una base sin la migración).
            'pedidos' => EsquemaPedidos::migrada(),
            'modo_inicial' => EsquemaPedidos::migrada() && $request->query('modo') === 'pedido' ? 'pedido' : 'venta',
            // Pedido: lo que falta puede ir a la lista de compras (abierta o a una orden de compra en curso).
            'lista_compras' => EsquemaOrdenesCompra::listaCompras() ? ['en_curso' => OrdenesCompra::enCurso()] : null,
            // Para crear un artículo que no está en el inventario (venta o pedido).
            'marcas' => Marca::query()->orderBy('nombre')->get(['id', 'nombre']),
            // Complemento P01: categorías del inventario para el selector y la opción «Otro» (null sin la migración).
            'categorias' => P01Complemento::migrada() ? ArticuloInventario::CATEGORIAS : null,
            'cliente' => $cliente ? [
                'id' => $cliente->id,
                'nombre' => $cliente->nombreCompleto(),
                'contactos' => [],
                'cuenta' => CuentaCorriente::resumen($cliente->saldo ?? 0, (int) ($cliente->cantidad_movimientos ?? 0)),
                'billetera' => Billetera::resumen($cliente->id),
            ] : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $dinero = fn ($v) => $v === null || $v === '' ? null : (Dinero::desdeEntrada((string) $v) ?? $v);
        $request->merge([
            'descuento' => $dinero($request->input('descuento')) ?? '0.00',
            'lineas' => collect((array) $request->input('lineas', []))->map(fn ($l) => is_array($l) ? array_merge($l, ['precio' => $dinero($l['precio'] ?? null)]) : $l)->all(),
            'pagos' => collect((array) $request->input('pagos', []))->map(fn ($p) => is_array($p) ? array_merge($p, ['importe' => $dinero($p['importe'] ?? null)]) : $p)
                ->filter(fn ($p) => ! is_array($p) || $p['importe'] !== null)->values()->all(),
        ]);
        $datos = $request->validate([
            'cliente_id' => ['nullable', 'integer', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            'lineas' => ['required', 'array', 'min:1', 'max:60'],
            // Complemento P01: «otro» = línea escrita a mano (descripción y precio), sin producto ni stock.
            'lineas.*.tipo' => ['required', Rule::in(P01Complemento::migrada() ? ['articulo', 'equipo', RegistroVentas::LINEA_OTRO] : ['articulo', 'equipo'])],
            'lineas.*.id' => ['exclude_if:lineas.*.tipo,'.RegistroVentas::LINEA_OTRO, 'required', 'integer', 'min:1'],
            'lineas.*.descripcion' => ['exclude_unless:lineas.*.tipo,'.RegistroVentas::LINEA_OTRO, 'required', 'string', 'max:255'],
            'lineas.*.cantidad' => ['required', 'integer', 'min:1', 'max:999'],
            'lineas.*.precio' => ['nullable', 'regex:/^\d{1,12}\.\d{2}$/'],
            // Recuento de stock en curso: unidades que hay antes de vender (lo exige RegistroVentas si corresponde).
            'lineas.*.existentes' => ['nullable', 'integer', 'min:0', 'max:999999'],
            'lineas.*.proveedor_id' => ['nullable', 'integer', 'min:1'],
            'descuento' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'],
            'descuento_motivo' => ['nullable', 'string', 'max:255'],
            'descuento_autorizado_por' => ['nullable', 'string', 'max:120'],
            'pagos' => ['array', 'max:6'],
            // Etapa 22: «saldo» usa el saldo a favor del cliente (lo valida RegistroVentas).
            'pagos.*.medio' => ['required', Rule::in([...MedioPago::claves(), RegistroVentas::MEDIO_SALDO])],
            'excedente' => ['nullable', Rule::in(array_keys(Excedente::DESTINOS))],
            'pagos.*.importe' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'],
            // Cuenta financiera donde entra el dinero (opcional: sin ella, la del medio por defecto).
            'pagos.*.cuenta_financiera_id' => ['nullable', 'integer'],
            // Con transferencia: «llego» (ya se vio en la cuenta) o «despues» (queda a confirmar).
            'pagos.*.llegada' => ['nullable', Rule::in(array_keys(Transferencias::LLEGADAS))],
            'observaciones' => ['nullable', 'string', 'max:2000'],
        ] + Desglose::REGLAS, [
            'lineas.required' => 'Agregá al menos un producto.',
            'lineas.min' => 'Agregá al menos un producto.',
            'lineas.*.descripcion.required' => 'Escribí qué se vende en la línea «Otro».',
            'descuento.regex' => 'Descuento no válido.',
            'pagos.*.importe.regex' => 'Importe no válido.',
        ]);
        if (Dinero::esPositivo($datos['descuento']) && (trim((string) ($datos['descuento_motivo'] ?? '')) === '' || trim((string) ($datos['descuento_autorizado_por'] ?? '')) === '')) {
            return back()->withErrors(['descuento' => 'Un descuento necesita motivo y quién lo autorizó.'])->withInput();
        }
        foreach ($datos['lineas'] as $i => $l) {
            if ($l['tipo'] === RegistroVentas::LINEA_OTRO) {
                continue;
            }
            $tabla = $l['tipo'] === 'equipo' ? 'equipos_venta' : 'articulos_inventario';
            if (! DB::table($tabla)->where('id', $l['id'])->exists()) {
                return back()->withErrors(["lineas.{$i}" => 'El producto ya no existe.'])->withInput();
            }
        }

        Transferencias::exigirEleccion($datos['pagos'] ?? []);
        $venta = RegistroVentas::confirmar($datos, $request->user(), conRecuento: true);

        $soloOtros = collect($datos['lineas'])->every(fn ($l) => $l['tipo'] === RegistroVentas::LINEA_OTRO);

        return redirect()->route('panel.ventas.show', $venta)->with('success', "Venta {$venta->numero} confirmada.".($soloOtros ? '' : ' El stock se descontó.'));
    }

    /** Aviso de costo de la venta que se está armando (JSON). Solo lee: no impide vender ni guarda el costo. */
    public function margen(Request $request): JsonResponse
    {
        $dinero = fn ($v) => $v === null || $v === '' ? null : (Dinero::desdeEntrada((string) $v) ?? $v);
        $request->merge([
            'descuento' => $dinero($request->input('descuento')) ?? '0.00',
            'lineas' => collect((array) $request->input('lineas', []))->map(fn ($l) => is_array($l) ? array_merge($l, ['precio' => $dinero($l['precio'] ?? null)]) : $l)->all(),
        ]);
        $datos = $request->validate([
            'lineas' => ['required', 'array', 'min:1', 'max:60'],
            'lineas.*.tipo' => ['required', Rule::in(['articulo', 'equipo', RegistroVentas::LINEA_OTRO])],
            'lineas.*.id' => ['exclude_if:lineas.*.tipo,'.RegistroVentas::LINEA_OTRO, 'required', 'integer', 'min:1'],
            'lineas.*.descripcion' => ['nullable', 'string', 'max:255'],
            'lineas.*.cantidad' => ['required', 'integer', 'min:1', 'max:999'],
            'lineas.*.precio' => ['nullable', 'regex:/^\d{1,12}\.\d{2}$/'],
            'lineas.*.proveedor_id' => ['nullable', 'integer', 'min:1'],
            'descuento' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'],
        ] + Desglose::REGLAS);

        return response()->json(['margen' => Margen::deVentaNueva($datos, $request->user())]);
    }

    /**
     * Búsqueda de ventas (JSON) por número, cliente o producto, para ir a la venta desde otras pantallas (Caja).
     * Sin el historial completo, solo las que el usuario puede abrir (las del día y las pendientes). Con el MODO AVATAR
     * también las de la papelera, marcadas (se abren desde su registro del avatar).
     */
    public function buscar(Request $request): JsonResponse
    {
        $avatar = ModoAvatar::activo($request->user());
        $texto = trim((string) $request->query('q', ''));
        if (mb_strlen($texto) < 2) {
            return response()->json([]);
        }

        return response()->json(Venta::query()
            ->with(['cliente:id,nombre,apellido,deleted_at', 'usuario:id,name', 'detalles:id,venta_id,descripcion,cantidad', 'pagos:id,venta_id,medio'])
            ->withCount('detalles')
            ->when($avatar, fn ($q) => $q->withoutGlobalScope(Papelera::ALCANCE))
            ->when(! HistorialVentas::completo($request->user()), fn ($q) => HistorialVentas::limitar($q))
            ->tap(fn ($q) => self::filtrarBusqueda($q, $texto))
            ->orderByDesc('fecha')->orderByDesc('id')->limit(10)->get()
            ->map(fn (Venta $v) => self::fila($v) + ['eliminada' => ($v->getAttributes()['avatar_eliminada_at'] ?? null) !== null])->values());
    }

    public function show(Request $request, Venta $venta): Response
    {
        abort_unless(HistorialVentas::puedeVer($venta, $request->user()) || HistorialVentas::abiertaDesdeCliente($venta, $request), 403, 'Solo socios y Programador ven el historial completo de ventas.');
        $venta->load(['cliente', 'usuario:id,name', 'anuladaPor:id,name', 'detalles', 'pagos.usuario:id,name', 'devoluciones.detalles', 'devoluciones.usuario:id,name']);

        return Inertia::render('Ventas/Show', [
            // V2: comprobante para mandarle al cliente (texto con emojis e imagen).
            'para_enviar' => ComprobanteParaEnviar::deVenta($venta),
            'venta' => self::fila($venta) + [
                'subtotal' => Dinero::normalizar($venta->getRawOriginal('subtotal')),
                'descuento' => Dinero::normalizar($venta->getRawOriginal('descuento')),
                // Etapa 3A: desglose neto / impuesto / total, si se registró (vacío = no discriminado).
                'desglose' => Desglose::deComprobante($venta),
                // Aviso de costo: los montos solo con «inventario.costos».
                'margen' => Margen::deVenta($venta, $request->user()),
                'descuento_motivo' => $venta->descuento_motivo,
                'descuento_autorizado_por' => $venta->descuento_autorizado_por,
                'observaciones' => $venta->observaciones,
                'anulada' => $venta->estado === 'anulada' ? [
                    'fecha' => $venta->anulada_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                    'por' => $venta->anuladaPor?->name,
                    'motivo' => $venta->anulacion_motivo,
                ] : null,
                'detalles' => $venta->detalles->map(fn (VentaDetalle $d) => [
                    'id' => $d->id,
                    'tipo' => $d->producto_tipo,
                    'producto_id' => $d->producto_id,
                    'descripcion' => $d->descripcion,
                    'condicion' => $d->condicion,
                    'cantidad' => $d->cantidad,
                    'cantidad_devuelta' => $d->cantidad_devuelta,
                    'precio_unitario' => Dinero::normalizar($d->getRawOriginal('precio_unitario')),
                    'subtotal' => Dinero::normalizar($d->getRawOriginal('subtotal')),
                ])->values(),
                // Transferencias de esta venta: llegó al cobrar, sin confirmar, confirmada o no llegó.
                'transferencias' => Transferencias::lista($venta),
                'pagos' => $venta->pagos->map(fn (VentaPago $p) => [
                    'id' => $p->id,
                    'medio' => MedioPago::nombre($p->medio),
                    'importe' => Dinero::normalizar($p->getRawOriginal('importe')),
                    'fecha' => $p->created_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                    'usuario' => $p->usuario?->name,
                ])->values(),
                'devoluciones' => $venta->devoluciones->map(fn (VentaDevolucion $d) => [
                    'id' => $d->id,
                    // Etapa 22: modalidad, estado y venta del cambio (null en bases sin migrar).
                    'modalidad' => $d->modalidad ? (Devoluciones::MODALIDADES[$d->modalidad] ?? $d->modalidad) : null,
                    'estado' => $d->estado,
                    'estado_texto' => $d->estado ? (Devoluciones::ESTADOS[$d->estado] ?? $d->estado) : null,
                    'venta_cambio' => $d->venta_cambio_id ? ['id' => $d->venta_cambio_id, 'numero' => Venta::query()->whereKey($d->venta_cambio_id)->value('numero')] : null,
                    'fecha' => $d->created_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                    'motivo' => $d->motivo,
                    'importe' => Dinero::normalizar($d->getRawOriginal('importe')),
                    'usuario' => $d->usuario?->name,
                    'items' => $d->detalles->map(fn ($x) => [
                        'id' => $x->id,
                        'descripcion' => $venta->detalles->firstWhere('id', $x->venta_detalle_id)?->descripcion,
                        'cantidad' => $x->cantidad,
                        'importe' => Dinero::normalizar($x->getRawOriginal('importe')),
                        'estado' => $x->estado,
                        'destino' => $x->estado ? (Devoluciones::ESTADOS_ITEM[$x->estado] ?? $x->estado) : ($x->destino === 'stock' ? 'Volvió al stock' : 'Separado para revisión'),
                        'pendiente' => in_array($x->estado, ['pendiente_revision', 'revision_tecnica'], true),
                        'resolucion' => $x->resolucion,
                    ])->values(),
                ])->values(),
                'totales' => $venta->cliente_id ? CuentaCorriente::totalesDeOrigen($venta) : null,
                'movimientos_stock' => InventarioMovimiento::query()
                    ->where(fn ($q) => $q->where(fn ($q) => $q->where('origen_type', 'venta')->where('origen_id', $venta->id))
                        ->orWhere(fn ($q) => $q->where('origen_type', 'venta_devolucion')->whereIn('origen_id', $venta->devoluciones->pluck('id'))))
                    ->orderBy('id')->get()
                    ->map(fn (InventarioMovimiento $m) => [
                        'id' => $m->id,
                        'tipo' => InventarioMovimiento::TIPOS[$m->tipo] ?? $m->tipo,
                        'cantidad' => $m->cantidad,
                        'stock_anterior' => $m->stock_anterior,
                        'stock_posterior' => $m->stock_posterior,
                        'fecha' => $m->created_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                    ])->values(),
                'movimientos_cuenta' => $venta->cliente_id ? ClienteMovimiento::query()->where('origen_type', 'venta')->where('origen_id', $venta->id)
                    ->orderBy('id')->get()->map(fn (ClienteMovimiento $m) => [
                        'id' => $m->id,
                        'tipo' => ClienteMovimiento::TIPOS[$m->tipo]['texto'] ?? $m->tipo,
                        'concepto' => $m->concepto,
                        'importe' => Dinero::normalizar($m->getRawOriginal('importe')),
                        'signo' => (int) $m->signo,
                    ])->values() : [],
            ],
            'medios' => MedioPago::opciones(),
            // Cobrar saldo: cuenta donde entra el pago y, con transferencia, si ya llegó.
            'cuentas_cobro' => Cuentas::paraCobro(),
            'medios_por_categoria' => CuentasPorCategoria::medios(),
            'pide_llegada' => Transferencias::activa(),
            // Etapa 22: flujo guiado de devolución.
            'devolucion_guiada' => Etapa22::migrada(),
            'modalidades' => Devoluciones::MODALIDADES,
            'destinos' => collect(Devoluciones::DESTINOS)->map(fn ($d) => $d[1]),
            'saldo_cliente' => $venta->cliente_id ? Billetera::disponible($venta->cliente_id) : null,
            'puede_cambio' => VistaPreviaRol::muestra(request()->user(), 'ventas.crear'),
        ]);
    }

    public function pago(Request $request, Venta $venta): RedirectResponse
    {
        $request->merge(['importe' => Dinero::desdeEntrada((string) $request->input('importe')) ?? $request->input('importe')]);
        $datos = $request->validate([
            'importe' => ['required', 'regex:/^\d{1,12}\.\d{2}$/', 'not_in:0.00'],
            'medio' => ['required', Rule::in([...MedioPago::claves(), RegistroVentas::MEDIO_SALDO])],
            // Cuenta donde entra (opcional: sin ella, la del medio por defecto) y, con transferencia, si ya llegó.
            'cuenta_financiera_id' => ['nullable', 'integer'],
            'llegada' => ['nullable', Rule::in(array_keys(Transferencias::LLEGADAS))],
        ], ['importe.regex' => 'Escribí un importe válido.', 'importe.not_in' => 'El importe tiene que ser mayor que cero.']);
        if (Transferencias::activa() && $datos['medio'] === Transferencias::MEDIO && empty($datos['llegada'])) {
            throw ValidationException::withMessages(['llegada' => 'Indicá si la transferencia ya llegó o llega más tarde.']);
        }
        RegistroVentas::registrarPago($venta, $datos['medio'], $datos['importe'], $request->user(),
            isset($datos['cuenta_financiera_id']) ? (int) $datos['cuenta_financiera_id'] : null, $datos['llegada'] ?? null);

        return back()->with('success', 'Pago registrado.');
    }

    public function anular(Request $request, Venta $venta): RedirectResponse
    {
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:255'],
            'vuelve_al_stock' => ['required', 'boolean'],
        ], ['motivo.required' => 'Indicá el motivo de la anulación.', 'motivo.min' => 'Explicá un poco más el motivo.']);
        RegistroVentas::anular($venta, $datos['motivo'], (bool) $datos['vuelve_al_stock'], $request->user());

        return back()->with('success', "Venta {$venta->numero} anulada.");
    }

    public function devolucion(Request $request, Venta $venta): RedirectResponse
    {
        // Etapa 22: flujo guiado (modalidad, estado por producto, cambio, token de idempotencia).
        if (Etapa22::migrada()) {
            return $this->devolucionGuiada($request, $venta);
        }
        $datos = $request->validate([
            'motivo' => ['required', 'string', 'min:3', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.detalle_id' => ['required', 'integer'],
            'items.*.cantidad' => ['required', 'integer', 'min:0', 'max:999'],
            'items.*.destino' => ['required', Rule::in(['stock', 'revision'])],
            // Etapa 17A: venta sin cliente = se reintegra dinero por este medio.
            'medio' => ['nullable', Rule::in(MedioPago::claves())],
        ], ['motivo.required' => 'Indicá el motivo de la devolución.']);
        RegistroVentas::devolver($venta, $datos['items'], $datos['motivo'], $request->user(), $datos['medio'] ?? null);

        return back()->with('success', 'Devolución registrada.');
    }

    private function devolucionGuiada(Request $request, Venta $venta): RedirectResponse
    {
        $dinero = fn ($v) => $v === null || $v === '' ? null : (Dinero::desdeEntrada((string) $v) ?? $v);
        $cambio = $request->input('cambio');
        if (is_array($cambio)) {
            $cambio['descuento'] = $dinero($cambio['descuento'] ?? null) ?? '0.00';
            $cambio['lineas'] = collect((array) ($cambio['lineas'] ?? []))->map(fn ($l) => is_array($l) ? array_merge($l, ['precio' => $dinero($l['precio'] ?? null)]) : $l)->all();
            $cambio['pagos'] = collect((array) ($cambio['pagos'] ?? []))->map(fn ($p) => is_array($p) ? array_merge($p, ['importe' => $dinero($p['importe'] ?? null)]) : $p)
                ->filter(fn ($p) => ! is_array($p) || $p['importe'] !== null)->values()->all();
            $request->merge(['cambio' => $cambio]);
        }
        $datos = $request->validate([
            // Sin token ni modalidad (formulario anterior) se usa lo de siempre: saldo con cliente, reintegro sin él.
            'token' => ['nullable', 'string', 'min:8', 'max:40'],
            'motivo' => ['required', 'string', 'min:3', 'max:255'],
            'modalidad' => ['nullable', Rule::in(array_keys(Devoluciones::MODALIDADES))],
            'items' => ['required', 'array', 'min:1', 'max:60'],
            'items.*.detalle_id' => ['required', 'integer'],
            'items.*.cantidad' => ['required', 'integer', 'min:0', 'max:999'],
            'items.*.destino' => ['required', Rule::in(array_keys(Devoluciones::DESTINOS))],
            'medio' => ['nullable', Rule::in(MedioPago::claves())],
            // D1: de qué cuenta sale el reintegro (vacío = la por defecto del medio).
            'cuenta_financiera_id' => ['nullable', 'integer'],
            'cambio' => ['nullable', 'array', 'required_if:modalidad,cambio'],
            'cambio.lineas' => ['required_with:cambio', 'array', 'min:1', 'max:60'],
            'cambio.lineas.*.tipo' => ['required', Rule::in(['articulo', 'equipo'])],
            'cambio.lineas.*.id' => ['required', 'integer', 'min:1'],
            'cambio.lineas.*.cantidad' => ['required', 'integer', 'min:1', 'max:999'],
            'cambio.lineas.*.precio' => ['nullable', 'regex:/^\d{1,12}\.\d{2}$/'],
            'cambio.descuento' => ['nullable', 'regex:/^\d{1,12}\.\d{2}$/'],
            'cambio.descuento_motivo' => ['nullable', 'string', 'max:255'],
            'cambio.descuento_autorizado_por' => ['nullable', 'string', 'max:120'],
            'cambio.pagos' => ['array', 'max:6'],
            'cambio.pagos.*.medio' => ['required', Rule::in(MedioPago::claves())],
            'cambio.pagos.*.importe' => ['required', 'regex:/^\d{1,12}\.\d{2}$/'],
            'cambio.pagos.*.cuenta_financiera_id' => ['nullable', 'integer'],
            'cambio.excedente' => ['nullable', Rule::in(['saldo', 'reintegro'])],
            'cambio.medio_excedente' => ['nullable', Rule::in(MedioPago::claves())],
            'cambio.cuenta_excedente_id' => ['nullable', 'integer'],
        ], [
            'motivo.required' => 'Indicá el motivo de la devolución.',
            'cambio.required_if' => 'Elegí los productos que se lleva a cambio.',
            'cambio.lineas.required_with' => 'Elegí los productos que se lleva a cambio.',
        ]);
        $datos['modalidad'] ??= $venta->cliente_id ? 'saldo' : 'reintegro';
        if ($datos['modalidad'] !== 'cambio') {
            unset($datos['cambio']);
        } elseif (Dinero::esPositivo($datos['cambio']['descuento'] ?? '0.00')
            && (trim((string) ($datos['cambio']['descuento_motivo'] ?? '')) === '' || trim((string) ($datos['cambio']['descuento_autorizado_por'] ?? '')) === '')) {
            return back()->withErrors(['cambio' => 'Un descuento necesita motivo y quién lo autorizó.']);
        }
        $devolucion = Devoluciones::registrar($venta, $datos, $request->user());
        $msg = 'Devolución registrada.';
        if ($devolucion->venta_cambio_id) {
            $nueva = Venta::query()->find($devolucion->venta_cambio_id);

            return redirect()->route('panel.ventas.show', $nueva)->with('success', "Cambio registrado: devolución de {$venta->numero} y venta {$nueva->numero}.");
        }

        return back()->with('success', $msg);
    }

    /** Etapa 22: resolver un producto separado (vuelve al stock o se descarta). */
    public function resolverItem(Request $request, Venta $venta, VentaDevolucionDetalle $item): RedirectResponse
    {
        abort_unless(VentaDevolucion::query()->whereKey($item->devolucion_id)->where('venta_id', $venta->id)->exists(), 404);
        $datos = $request->validate([
            'resultado' => ['required', Rule::in(['stock', 'descartado', 'proveedor'])],
            'resolucion' => ['required', 'string', 'min:3', 'max:255'],
        ], ['resolucion.required' => 'Contá qué se revisó.']);
        Devoluciones::resolverItem($item, $datos['resultado'], $datos['resolucion'], $request->user());

        return back()->with('success', match ($datos['resultado']) {
            'stock' => 'El producto volvió al stock.',
            'proveedor' => 'El producto quedó para devolver al proveedor (se ve en Faltantes).',
            default => 'El producto quedó descartado.',
        });
    }

    /**
     * Complemento P01: comprobante de la venta para imprimir o guardar como PDF (mismo formato que el de
     * las órdenes). Muestra cada línea tal como quedó registrada, incluidas las «Otro» con su descripción.
     * No es una factura fiscal.
     */
    public function comprobante(Request $request, Venta $venta): Response
    {
        abort_unless(HistorialVentas::puedeVer($venta, $request->user()), 403, 'Solo socios y Programador ven el historial completo de ventas.');
        $venta->load(['cliente', 'usuario:id,name', 'detalles', 'pagos']);

        return Inertia::render('Ventas/Comprobante', [
            // Nombre comercial configurable (Ajustes); el resto de los datos, de config/taller.php.
            'taller' => array_merge((array) config('taller.datos'), ['nombre' => Negocio::nombreComercial()]),
            'logo' => Apariencia::logoUrl('comprobante'),
            'venta' => self::fila($venta) + [
                'subtotal' => Dinero::normalizar($venta->getRawOriginal('subtotal')),
                'descuento' => Dinero::normalizar($venta->getRawOriginal('descuento')),
                'observaciones' => $venta->observaciones,
                'anulada' => $venta->estado === 'anulada',
                'detalles' => $venta->detalles->map(fn (VentaDetalle $d) => [
                    'id' => $d->id,
                    'tipo' => $d->producto_tipo,
                    // El nombre guardado puede terminar en « · PROVEEDOR»: el cliente no lo ve.
                    'descripcion' => NombreArticulo::sinProveedor((string) $d->descripcion),
                    'condicion' => $d->condicion,
                    'cantidad' => $d->cantidad,
                    'cantidad_devuelta' => $d->cantidad_devuelta,
                    'precio_unitario' => Dinero::normalizar($d->getRawOriginal('precio_unitario')),
                    'subtotal' => Dinero::normalizar($d->getRawOriginal('subtotal')),
                ])->values(),
                'pagos' => $venta->pagos->map(fn (VentaPago $p) => [
                    'medio' => MedioPago::nombre($p->medio),
                    'importe' => Dinero::normalizar($p->getRawOriginal('importe')),
                ])->values(),
            ],
        ]);
    }

    /**
     * Historial en Nueva venta: las últimas 30 ventas (con el mismo buscador y el mismo límite de fechas que el listado),
     * para consultarlas sin dejar la venta que se está cargando.
     */
    public function historial(Request $request): JsonResponse
    {
        $buscar = mb_substr(trim((string) $request->query('buscar', '')), 0, 100);
        $ventas = Venta::query()
            ->with(['cliente:id,nombre,apellido,deleted_at', 'usuario:id,name', 'detalles:id,venta_id,descripcion,cantidad', 'pagos:id,venta_id,medio'])
            ->withCount('detalles')
            ->when(! HistorialVentas::completo($request->user()), fn ($q) => HistorialVentas::limitar($q))
            ->when($buscar !== '', fn ($q) => self::filtrarBusqueda($q, $buscar))
            ->orderByDesc('fecha')->orderByDesc('id')->limit(30)->get()
            ->map(fn (Venta $v) => self::fila($v))->values();

        return response()->json($ventas);
    }

    /** Buscador del listado: número, número anterior, cliente o producto. */
    private static function filtrarBusqueda(Builder $q, string $texto): void
    {
        $like = Normalizador::contiene($texto);
        $q->where(fn ($q) => $q->whereRaw(Normalizador::columna('numero').' LIKE ? ESCAPE \'!\'', [$like])
            ->orWhereRaw(Normalizador::columna('COALESCE(numero_anterior, \'\')').' LIKE ? ESCAPE \'!\'', [$like]) // etapa 16B
            ->orWhereHas('cliente', fn ($c) => $c->withTrashed()->buscar($texto))
            ->orWhereHas('detalles', fn ($d) => $d->whereRaw(Normalizador::columna('descripcion').' LIKE ? ESCAPE \'!\'', [$like])));
    }

    private static function fila(Venta $v): array
    {
        return [
            'id' => $v->id,
            'numero' => $v->numero,
            'numero_anterior' => $v->numero_anterior, // etapa 16B
            'fecha' => $v->fecha->format('d/m/Y H:i'),
            'cliente' => $v->cliente ? ['id' => $v->cliente->id, 'nombre' => $v->cliente->nombreCompleto(), 'baja' => $v->cliente->trashed()] : null,
            'vendedor' => $v->usuario?->name,
            'total' => Dinero::normalizar($v->getRawOriginal('total')),
            'estado' => $v->estado,
            'estado_texto' => Venta::ESTADOS[$v->estado] ?? $v->estado,
            'productos' => $v->detalles_count ?? $v->detalles->count(),
            // Resumen para el listado: los dos primeros productos y los medios con que se pagó.
            'resumen' => $v->detalles->take(2)->map(fn ($d) => ($d->cantidad > 1 ? "{$d->cantidad} × " : '').$d->descripcion)->implode(' · ')
                .($v->detalles->count() > 2 ? ' y '.($v->detalles->count() - 2).' más' : ''),
            'medios' => $v->pagos->pluck('medio')->unique()->map(fn ($m) => MedioPago::nombre($m))->values()->all(),
        ];
    }

    private static function fecha(mixed $valor): string
    {
        return is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor) ? $valor : '';
    }
}
