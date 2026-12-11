<?php

namespace App\Http\Controllers\Panel\Operaciones;

use App\Http\Controllers\Controller;
use App\Models\ArticuloInventario;
use App\Models\OrdenReparacion;
use App\Support\Avatar\Papelera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Finanzas\Indicadores;
use App\Support\Inventario\Stock;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Análisis e informes (etapa 14): resumen del período con datos reales de la base en
 * uso (la demo, si la simulación está activa). Solo lee.
 *
 * Las fechas de ventas, órdenes y entregas se guardan en hora de Argentina, así que el
 * período se compara con esa hora.
 */
#[Middleware('auth')]
#[Middleware('verified')]
class AnalisisController extends Controller
{
    public function index(Request $request): Response
    {
        $hoy = Carbon::now(CuentaCorriente::ZONA);
        $desde = $this->fecha($request->query('desde')) ?? $hoy->copy()->startOfMonth();
        $hasta = $this->fecha($request->query('hasta')) ?? $hoy->copy();
        if ($desde->gt($hasta)) {
            [$desde, $hasta] = [$hasta, $desde];
        }
        $ini = $desde->copy()->startOfDay()->format('Y-m-d H:i:s');
        $fin = $hasta->copy()->endOfDay()->format('Y-m-d H:i:s');

        return Inertia::render('Analisis/Index', [
            'filtros' => ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d')],
            'demo' => ModoDemo::activo(),
            'ventas' => $this->ventas($ini, $fin),
            // Etapa 17A: presupuestado, cotizado, aprobado, realizado, facturado y dinero
            // efectivamente cobrado/devuelto/revertido, con definiciones separadas.
            'economia' => Indicadores::periodo($desde, $hasta),
            'ventas_por_dia' => $this->ventasPorDia($desde, $hasta, $ini, $fin),
            'ordenes' => $this->ordenes($ini, $fin),
            'modulos_usados' => $this->modulosUsados($ini, $fin),
            'stock' => $this->stock(),
        ]);
    }

    private function ventas(string $ini, string $fin): array
    {
        $base = DB::table('ventas')->whereBetween('fecha', [$ini, $fin]);
        $validas = (clone $base)->where('estado', '!=', 'anulada');
        $cantidad = (clone $validas)->count();
        $total = Dinero::normalizar((string) ((clone $validas)->sum('total') ?: '0'));
        // Etapa 17A: lo cobrado sale del libro de caja (dinero que entró, neto de sus reversiones).
        // Antes sumaba pagos de ventas anuladas por fecha de creación y contaba saldos a favor.
        // Neto = cobros − devoluciones/reintegros del mismo origen ± sus reversiones.
        $neto = fn (array $tipos) => Dinero::normalizar((string) (DB::table('caja_movimientos as c')->leftJoin('caja_movimientos as o', 'o.id', '=', 'c.revierte_id')
            ->whereBetween('c.fecha', [$ini, $fin])->where(fn ($q) => $q->whereIn('c.tipo', $tipos)->orWhere(fn ($r) => $r->where('c.tipo', 'reversion')->whereIn('o.tipo', $tipos)))
            ->sum(DB::raw('c.importe * c.sentido')) ?: '0'));
        $cobradoVentas = $neto(['cobro_venta', 'reintegro_venta']);
        $cobradoOrdenes = $neto(['cobro_orden', 'devolucion_orden']);
        $unidades = DB::table('venta_detalles')->join('ventas', 'ventas.id', '=', 'venta_detalles.venta_id')
            ->where('ventas.estado', '!=', 'anulada')->whereBetween('ventas.fecha', [$ini, $fin])
            ->selectRaw('venta_detalles.producto_tipo as tipo, SUM(venta_detalles.cantidad - venta_detalles.cantidad_devuelta) as cantidad')
            ->groupBy('venta_detalles.producto_tipo')->pluck('cantidad', 'tipo');

        return [
            'cantidad' => $cantidad,
            'total' => $total,
            'ticket_promedio' => $cantidad > 0 ? Dinero::normalizar(bcdiv($total, (string) $cantidad, 2)) : '0.00',
            'cobrado_ventas' => $cobradoVentas,
            'cobrado_ordenes' => $cobradoOrdenes,
            'anuladas' => (clone $base)->where('estado', 'anulada')->count(),
            'pendientes' => (clone $base)->where('estado', 'pendiente')->count(),
            'modulos_vendidos' => (int) ($unidades['articulo'] ?? 0),
            'equipos_vendidos' => (int) ($unidades['equipo'] ?? 0),
        ];
    }

    /** @return array<int, array{dia: string, total: string, cantidad: int}> */
    private function ventasPorDia(Carbon $desde, Carbon $hasta, string $ini, string $fin): array
    {
        $filas = DB::table('ventas')->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin])->get(['fecha', 'total']);
        $dias = [];
        // Como mucho 62 días en el gráfico; si el período es más largo, los últimos 62.
        $inicio = $desde->copy()->startOfDay()->max($hasta->copy()->startOfDay()->subDays(61));
        for ($d = $inicio->copy(); $d->lte($hasta); $d->addDay()) {
            $dias[$d->format('Y-m-d')] = ['dia' => $d->format('Y-m-d'), 'total' => '0.00', 'cantidad' => 0];
        }
        foreach ($filas as $f) {
            $clave = substr((string) $f->fecha, 0, 10);
            if (isset($dias[$clave])) {
                $dias[$clave]['total'] = Dinero::sumar($dias[$clave]['total'], Dinero::normalizar((string) $f->total));
                $dias[$clave]['cantidad']++;
            }
        }

        return array_values($dias);
    }

    private function ordenes(string $ini, string $fin): array
    {
        // Etapa 17A: la fecha de entrega se guarda en UTC; el ingreso, en hora de Argentina.
        $entregas = DB::table('orden_entregas')->join('ordenes_reparacion', 'ordenes_reparacion.id', '=', 'orden_entregas.orden_id')
            ->whereBetween('orden_entregas.fecha', [$this->utc($ini), $this->utc($fin)])->get(['orden_entregas.fecha', 'ordenes_reparacion.fecha_ingreso']);
        $dias = $entregas->map(fn ($e) => Carbon::parse($e->fecha_ingreso, CuentaCorriente::ZONA)->diffInHours(Carbon::parse($e->fecha, 'UTC')) / 24);

        $abiertas = DB::table('ordenes_reparacion')->tap(Papelera::sin('ordenes_reparacion'))->whereNotIn('estado', ['entregado', 'cancelado', 'abandonada'])
            ->selectRaw('estado, COUNT(*) as cantidad')->groupBy('estado')->pluck('cantidad', 'estado');

        return [
            'ingresadas' => DB::table('ordenes_reparacion')->tap(Papelera::sin('ordenes_reparacion'))->whereBetween('fecha_ingreso', [$ini, $fin])->count(),
            'entregadas' => $entregas->count(),
            'dias_promedio' => $dias->isEmpty() ? null : round($dias->avg(), 1),
            'abiertas' => collect(OrdenReparacion::ESTADOS)
                ->filter(fn ($t, $e) => isset($abiertas[$e]))
                ->map(fn ($t, $e) => ['estado' => $e, 'texto' => $t, 'cantidad' => (int) $abiertas[$e]])->values(),
            'total_abiertas' => (int) $abiertas->sum(),
        ];
    }

    /** Los 10 módulos más usados (reparaciones + ventas) en el período. */
    private function modulosUsados(string $ini, string $fin): array
    {
        $enReparaciones = DB::table('orden_repuestos')->whereNotNull('articulo_inventario_id')->where('estado', 'usado')
            ->whereBetween('created_at', [$this->utc($ini), $this->utc($fin)])
            ->selectRaw('articulo_inventario_id as id, SUM(cantidad) as cantidad')->groupBy('articulo_inventario_id')->pluck('cantidad', 'id');
        $enVentas = DB::table('venta_detalles')->join('ventas', 'ventas.id', '=', 'venta_detalles.venta_id')
            ->where('ventas.estado', '!=', 'anulada')->where('venta_detalles.producto_tipo', 'articulo')->whereBetween('ventas.fecha', [$ini, $fin])
            ->selectRaw('venta_detalles.producto_id as id, SUM(venta_detalles.cantidad - venta_detalles.cantidad_devuelta) as cantidad')
            ->groupBy('venta_detalles.producto_id')->pluck('cantidad', 'id');

        $ids = $enReparaciones->keys()->merge($enVentas->keys())->unique();
        $articulos = ArticuloInventario::query()->whereIn('id', $ids)->get()->keyBy('id');

        return $ids->map(fn ($id) => [
            'id' => (int) $id,
            'nombre' => isset($articulos[$id]) ? Stock::nombre($articulos[$id]) : "Módulo #{$id}",
            'reparaciones' => (int) ($enReparaciones[$id] ?? 0),
            'ventas' => (int) ($enVentas[$id] ?? 0),
            'total' => (int) ($enReparaciones[$id] ?? 0) + (int) ($enVentas[$id] ?? 0),
            'stock' => $articulos[$id]->stock ?? null,
        ])->filter(fn ($m) => $m['total'] > 0)->sortByDesc('total')->take(10)->values()->all();
    }

    private function stock(): array
    {
        $activos = ArticuloInventario::query()->where('activo', true)->whereNotNull('stock');
        $bajo = (clone $activos)->where('stock_minimo', '>', 0)->where('stock', '>', 0)->whereColumn('stock', '<=', 'stock_minimo');

        return [
            'sin_stock' => (clone $activos)->where('stock', 0)->count(),
            'bajo' => (clone $bajo)->count(),
            'unidades' => (int) (clone $activos)->sum('stock'),
            'en_camino' => (int) (clone $activos)->sum('en_camino'),
            'lista_bajo' => (clone $bajo)->orderByRaw('stock * 1.0 / stock_minimo')->orderBy('id')->limit(12)
                ->get()->map(fn (ArticuloInventario $a) => ['id' => $a->id, 'nombre' => Stock::nombre($a), 'stock' => $a->stock, 'stock_minimo' => $a->stock_minimo])->all(),
        ];
    }

    /** created_at se guarda en UTC: convierte un límite en hora de Argentina. */
    private function utc(string $local): string
    {
        return Carbon::parse($local, CuentaCorriente::ZONA)->utc()->format('Y-m-d H:i:s');
    }

    private function fecha(mixed $valor): ?Carbon
    {
        if (! is_string($valor) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', $valor, CuentaCorriente::ZONA);
        } catch (\Throwable) {
            return null;
        }
    }
}
