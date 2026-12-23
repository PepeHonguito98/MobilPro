<?php

namespace App\Http\Controllers\Panel\Finanzas;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Models\CostoHistorial;
use App\Models\EquipoVenta;
use App\Models\OrdenCosto;
use App\Models\OrdenReparacion;
use App\Support\Catalogo\Normalizador;
use App\Support\Clientes\Dinero;
use App\Support\Estadisticas\Periodo;
use App\Support\Finanzas\Costos;
use App\Support\Finanzas\Indicadores;
use App\Support\Finanzas\Informes;
use App\Support\Inventario\Stock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Costos y márgenes (etapa 19C). Registrar un costo NO cambia el precio de venta ni el stock:
 * solo agrega una fila al historial (la última es el costo actual).
 */
#[Middleware('auth')]
#[Middleware('verified')]
class CostoController extends Controller
{
    public function index(Request $request): Response
    {
        [$desde, $hasta] = Periodo::desdeRequest($request);
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $texto = trim((string) $request->query('q', ''));
        $vista = in_array($request->query('vista'), ['ventas', 'reparaciones'], true) ? (string) $request->query('vista') : 'ventas';

        $ventas = DB::table('ventas')->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin])->orderByDesc('fecha')->orderByDesc('id')
            ->paginate(25, ['id', 'numero', 'fecha', 'total'], 'pagina_ventas')->withQueryString()
            ->through(fn ($v) => ['id' => $v->id, 'numero' => $v->numero, 'fecha' => Periodo::fecha($v->fecha)?->format('d/m/Y')] + Costos::margenVenta((int) $v->id));
        $ordenes = DB::table('orden_entregas as e')->join('ordenes_reparacion as o', 'o.id', '=', 'e.orden_id')
            ->whereBetween('e.fecha', [Indicadores::utc($ini), Indicadores::utc($fin)])->orderByDesc('e.fecha')
            ->paginate(25, ['o.id', 'o.numero', 'e.fecha'], 'pagina_ordenes')->withQueryString()
            ->through(fn ($o) => ['id' => $o->id, 'numero' => $o->numero, 'fecha' => Periodo::fecha($o->fecha)?->format('d/m/Y')] + Costos::margenOrden((int) $o->id));

        return Inertia::render('Finanzas/Costos', [
            'filtros' => ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d'), 'q' => $texto, 'vista' => $vista],
            'resumen' => Informes::margenes($ini, $fin),
            'ventas' => $vista === 'ventas' ? $ventas : null,
            'reparaciones' => $vista === 'reparaciones' ? $ordenes : null,
            'items' => mb_strlen($texto) >= 2 ? self::items($texto) : [],
            'historial' => self::historial(),
            'tipos_costo_orden' => collect(OrdenCosto::TIPOS)->map(fn ($t, $v) => ['valor' => $v, 'texto' => $t])->values(),
        ]);
    }

    /** Últimos costos registrados (los ítems se cargan de a lote, sin N+1). */
    private static function historial(): array
    {
        $filas = CostoHistorial::query()->with('usuario:id,name')->orderByDesc('id')->limit(30)->get();
        $art = ArticuloInventario::query()->with('marcaCatalogo')->whereIn('id', $filas->where('item_type', 'articulo')->pluck('item_id'))->get()->keyBy('id');
        $eq = EquipoVenta::query()->with('dispositivo.marca')->whereIn('id', $filas->where('item_type', 'equipo')->pluck('item_id'))->get()->keyBy('id');
        $nombre = fn (CostoHistorial $c) => match ($c->item_type) {
            'articulo' => isset($art[$c->item_id]) ? Stock::nombre($art[$c->item_id]) : null,
            'equipo' => isset($eq[$c->item_id]) ? Stock::nombre($eq[$c->item_id]) : null,
            default => null,
        };

        return $filas->map(fn (CostoHistorial $c) => [
            'id' => $c->id, 'fecha' => $c->created_at->format('d/m/Y H:i'), 'item' => $nombre($c) ?? $c->concepto ?? '—',
            'tipo' => $c->item_type, 'costo' => Dinero::normalizar((string) $c->getRawOriginal('costo')), 'origen' => $c->origen,
            'observaciones' => $c->observaciones, 'usuario' => $c->usuario?->name,
        ])->all();
    }

    public function store(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(Costos::TIPOS))],
            'id' => ['required', 'integer'],
            'costo' => ['required', 'string', 'max:20'],
            'observaciones' => ['nullable', 'string', 'max:255'],
        ]);
        $costo = Dinero::desdeEntrada($d['costo']) ?? throw ValidationException::withMessages(['costo' => 'Ingresá un costo válido.']);
        Costos::registrar($d['tipo'], (int) $d['id'], $costo, $request->user(), 'manual', null, $d['observaciones'] ?? null);

        return back()->with('success', 'Costo registrado. El precio de venta no cambió.');
    }

    public function ordenStore(Request $request, OrdenReparacion $orden): RedirectResponse
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(OrdenCosto::TIPOS))],
            'descripcion' => ['required', 'string', 'min:3', 'max:255'],
            'importe' => ['required', 'string', 'max:20'],
        ]);
        Costos::asignarAOrden($orden, $d['tipo'], $d['descripcion'], Dinero::desdeEntrada($d['importe']) ?? '0', $request->user());

        return back()->with('success', 'Costo asignado a la orden.');
    }

    public function ordenRevertir(Request $request, OrdenCosto $costo): RedirectResponse
    {
        Costos::revertirDeOrden($costo, $request->user());

        return back()->with('success', 'Costo revertido.');
    }

    /** @return list<array<string, mixed>> */
    private static function items(string $texto): array
    {
        $like = Normalizador::contiene($texto);
        $articulos = ArticuloInventario::query()->with('marcaCatalogo')
            ->where(fn (Builder $q) => $q->whereRaw(Normalizador::columna('modelo').' LIKE ? ESCAPE \'!\'', [$like])->orWhereRaw(Normalizador::columna('codigo').' LIKE ? ESCAPE \'!\'', [$like])
                ->orWhereRaw(Normalizador::columna("COALESCE(marca, '') || ' ' || COALESCE(modelo, '')")." LIKE ? ESCAPE '!'", [$like]))
            ->orderBy('id')->limit(20)->get();
        $equipos = EquipoVenta::query()->whereHas('dispositivo', fn ($d) => $d->buscar($texto))->with('dispositivo.marca')->orderBy('id')->limit(10)->get();
        $costosA = Costos::actuales('articulo', $articulos->pluck('id')->all());
        $costosE = Costos::actuales('equipo', $equipos->pluck('id')->all());
        $fila = fn (string $tipo, $p, ?string $costo) => [
            'clave' => "{$tipo}:{$p->id}", 'tipo' => $tipo, 'id' => $p->id, 'nombre' => Stock::nombre($p),
            'precio' => $p->getRawOriginal('precio_venta') !== null ? Dinero::normalizar((string) $p->getRawOriginal('precio_venta')) : null,
            'costo' => $costo, 'stock' => $p->stock,
        ];

        return $articulos->map(fn ($a) => $fila('articulo', $a, $costosA[$a->id] ?? null))
            ->concat($equipos->map(fn ($e) => $fila('equipo', $e, $costosE[$e->id] ?? null)))->values()->all();
    }
}
