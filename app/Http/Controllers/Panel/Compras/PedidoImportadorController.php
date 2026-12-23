<?php

namespace App\Http\Controllers\Panel\Compras;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Models\Marca;
use App\Models\PedidoImportador;
use App\Models\PedidoImportadorItem;
use App\Models\User;
use App\Support\Compras\PedidosImportador;
use App\Support\Esquema\P01Complemento;
use App\Support\Esquema\PedidosImportador as Esquema;
use App\Support\Inventario\Stock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Pedidos a importadores: cargar lo pedido, marcar lo que llegó y cancelar lo que no va a llegar (ver PedidosImportador). */
class PedidoImportadorController extends Controller
{
    public function index(Request $request): Response
    {
        $migrada = Esquema::migrada();
        $estado = in_array($request->query('estado'), ['abiertos', 'todos'], true) ? $request->query('estado') : 'abiertos';
        $pedidos = ! $migrada ? collect() : PedidoImportador::query()->with(['proveedor:id,nombre,moneda', 'items'])
            ->when($estado === 'abiertos', fn ($q) => $q->whereIn('estado', PedidoImportador::ABIERTOS))
            ->orderByDesc('fecha')->orderByDesc('id')->limit(200)->get();
        $usuarios = User::query()->whereIn('id', $pedidos->pluck('user_id')->unique())->pluck('name', 'id');

        return Inertia::render('Compras/Importadores', [
            'migrada' => $migrada,
            'estado' => $estado,
            'pedidos' => $pedidos->map(fn (PedidoImportador $p) => [
                'id' => $p->id, 'proveedor' => $p->proveedor?->nombre, 'fecha' => $p->fecha->format('d/m/Y'),
                'estado' => $p->estado, 'estado_texto' => PedidoImportador::ESTADOS[$p->estado] ?? $p->estado,
                'renglones' => $p->items->count(), 'pedidas' => $p->items->sum('cantidad'), 'recibidas' => $p->items->sum('recibida'),
                'pendientes' => $p->items->sum(fn (PedidoImportadorItem $i) => $i->pendiente()), 'cargado_por' => $usuarios[$p->user_id] ?? null,
            ])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        self::exigir();
        $d = $request->validate([
            'proveedor_id' => ['required', 'integer', Rule::exists('proveedores', 'id')],
            'fecha' => ['nullable', 'date_format:Y-m-d'],
            'nota' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.articulo_id' => ['nullable', 'integer', Rule::exists('articulos_inventario', 'id')],
            'items.*.descripcion' => ['nullable', 'required_without:items.*.articulo_id', 'string', 'max:255'],
            'items.*.cantidad' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.costo' => ['nullable', 'string', 'max:20', 'regex:/^\d{1,10}([.,]\d{1,2})?$/'],
        ], [
            'proveedor_id.required' => 'Elegí el importador.',
            'items.required' => 'Agregá al menos un renglón.',
            'items.*.descripcion.required_without' => 'Cada renglón necesita un artículo o una descripción.',
            'items.*.cantidad.min' => 'La cantidad tiene que ser 1 o más.',
            'items.*.costo.regex' => 'El costo es un importe, por ejemplo 12,50.',
        ]);
        $pedido = PedidosImportador::crear($d, $request->user());

        return redirect()->route('panel.compras.importadores.show', $pedido)->with('success', "Pedido n.º {$pedido->id} cargado. Lo pedido se sumó a «En camino».");
    }

    public function show(PedidoImportador $pedido): Response
    {
        self::exigir();
        $pedido->load(['proveedor:id,nombre,moneda', 'items.articulo']);

        return Inertia::render('Compras/Importador', [
            'pedido' => [
                'id' => $pedido->id, 'proveedor' => $pedido->proveedor?->nombre, 'moneda' => $pedido->proveedor?->moneda ?? 'ARS',
                'fecha' => $pedido->fecha->format('d/m/Y'), 'nota' => $pedido->nota, 'motivo_cancelacion' => $pedido->motivo_cancelacion,
                'estado' => $pedido->estado, 'estado_texto' => PedidoImportador::ESTADOS[$pedido->estado] ?? $pedido->estado,
                'abierto' => in_array($pedido->estado, PedidoImportador::ABIERTOS, true),
                'cargado_por' => User::query()->whereKey($pedido->user_id)->value('name'),
            ],
            'items' => $pedido->items->map(fn (PedidoImportadorItem $i) => [
                'id' => $i->id, 'descripcion' => $i->descripcion, 'cantidad' => $i->cantidad, 'recibida' => $i->recibida, 'cancelada' => $i->cancelada,
                'pendiente' => $i->pendiente(), 'costo' => $i->costo,
                'articulo' => $i->articulo ? ['id' => $i->articulo->id, 'nombre' => Stock::nombre($i->articulo), 'stock' => (int) $i->articulo->stock] : null,
            ])->values(),
            'marcas' => Marca::query()->orderBy('nombre')->get(['id', 'nombre']),
            'categorias' => P01Complemento::migrada() ? ArticuloInventario::CATEGORIAS : null,
        ]);
    }

    public function recibir(Request $request, PedidoImportador $pedido): RedirectResponse
    {
        self::exigir();
        $d = $request->validate([
            'llegadas' => ['required', 'array'],
            'llegadas.*.cantidad' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'llegadas.*.articulo_id' => ['nullable', 'integer'],
        ]);
        $p = PedidosImportador::recibir($pedido, $d['llegadas'], $request->user());

        return back()->with('success', $p->estado === 'recibido' ? 'Llegó todo: el stock ya está cargado.' : 'Stock cargado. Lo que falta sigue pendiente.');
    }

    public function cancelar(Request $request, PedidoImportador $pedido): RedirectResponse
    {
        self::exigir();
        $d = $request->validate(['motivo' => ['required', 'string', 'min:3', 'max:500']], ['motivo.required' => 'Escribí por qué no va a llegar.']);
        PedidosImportador::cancelarPendiente($pedido, $d['motivo'], $request->user());

        return back()->with('success', 'Lo pendiente quedó cancelado y se restó de «En camino».');
    }

    private static function exigir(): void
    {
        if (! Esquema::migrada()) {
            throw ValidationException::withMessages(['pedido' => 'Los pedidos a importadores necesitan una actualización de la base de datos que todavía no se aplicó.']);
        }
    }
}
