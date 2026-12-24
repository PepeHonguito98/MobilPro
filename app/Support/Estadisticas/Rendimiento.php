<?php

namespace App\Support\Estadisticas;

use App\Models\User;
use App\Support\Avatar\Papelera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Indicadores;
use App\Support\Ordenes\Tecnicos;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Estadísticas de rendimiento (etapa 17E). Todo sale de registros reales de la base en uso:
 *
 * Técnicos
 * - Tomadas: veces que el técnico tomó una orden disponible (orden_asignaciones).
 * - Asignadas: veces que otra persona se la asignó.
 * - Finalizadas: órdenes que pasaron a «Listo para retirar» o «Sin reparación» en el
 *   período y cuyo técnico (el de la reparación o, si no hay, el asignado) es él.
 * - Tiempo efectivo: tramos del cronómetro que empezaron en el período.
 * - Promedio: tiempo efectivo / finalizadas (si hubo finalizadas).
 * - Pendientes: órdenes que hoy tiene a su nombre y siguen en el taller (foto actual).
 *
 * Vendedores (por usuario que registró)
 * - Ventas e importe vendido: ventas no anuladas del período (importe total de la venta).
 * - Importe cobrado: cobros que registró en la caja (ventas, órdenes y cuentas), menos las
 *   reversiones de esos cobros.
 * - Órdenes ingresadas: órdenes que recibió. Presupuestos aceptados: aprobaciones que registró.
 * - Devoluciones: devoluciones de ventas que registró (cantidad e importe).
 * - Ticket promedio: importe vendido / ventas.
 */
final class Rendimiento
{
    public const AGRUPAR = ['dia' => 'Por día', 'semana' => 'Por semana', 'mes' => 'Por mes'];

    /** @return list<array<string, mixed>> */
    public static function tecnicos(Carbon $desde, Carbon $hasta, ?int $soloId = null): array
    {
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        [$iniUtc, $finUtc] = [Indicadores::utc($ini), Indicadores::utc($fin)];

        $ids = Tecnicos::asignables()->pluck('id')->all();
        $asig = DB::table('orden_asignaciones')->whereBetween('created_at', [$iniUtc, $finUtc])->whereIn('accion', ['tomar', 'asignar'])
            ->whereNotNull('tecnico_id')->selectRaw('tecnico_id, accion, COUNT(*) AS n')->groupBy('tecnico_id', 'accion')->get();
        $fin_ = self::finalizadas($iniUtc, $finUtc);
        $tiempos = DB::table('orden_tiempos')->whereBetween('inicio', [$iniUtc, $finUtc])->get(['user_id', 'inicio', 'fin', 'segundos']);
        $pend = DB::table('ordenes_reparacion')->tap(Papelera::sin('ordenes_reparacion'))->whereIn('estado', Tecnicos::ESTADOS_TOMABLES)->whereNotNull('tecnico_id')
            ->selectRaw('tecnico_id, COUNT(*) AS n')->groupBy('tecnico_id')->pluck('n', 'tecnico_id');

        $ids = array_values(array_unique(array_merge($ids, $asig->pluck('tecnico_id')->all(), $fin_->pluck('tecnico')->filter()->all(), $tiempos->pluck('user_id')->all())));
        if ($soloId !== null) {
            $ids = [$soloId];
        }
        $nombres = User::query()->whereIn('id', $ids)->pluck('name', 'id');

        return collect($ids)->map(function ($id) use ($asig, $fin_, $tiempos, $pend, $nombres) {
            $seg = (int) $tiempos->where('user_id', $id)->sum(fn ($t) => self::segundos($t));
            $finalizadas = $fin_->where('tecnico', $id)->count();

            return [
                'id' => (int) $id,
                'nombre' => $nombres[$id] ?? "Usuario #{$id}",
                'tomadas' => (int) ($asig->where('tecnico_id', $id)->firstWhere('accion', 'tomar')->n ?? 0),
                'asignadas' => (int) ($asig->where('tecnico_id', $id)->firstWhere('accion', 'asignar')->n ?? 0),
                'finalizadas' => $finalizadas,
                'segundos' => $seg,
                'promedio_segundos' => $finalizadas > 0 ? intdiv($seg, $finalizadas) : null,
                'pendientes' => (int) ($pend[$id] ?? 0),
            ];
        })->sortByDesc('finalizadas')->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public static function vendedores(Carbon $desde, Carbon $hasta, ?int $soloId = null): array
    {
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        [$iniUtc, $finUtc] = [Indicadores::utc($ini), Indicadores::utc($fin)];
        $solo = fn ($q, string $col) => $q->when($soloId !== null, fn ($w) => $w->where($col, $soloId));

        $ventas = $solo(DB::table('ventas')->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin]), 'user_id')
            ->selectRaw('user_id, COUNT(*) AS n, SUM(total) AS total')->groupBy('user_id')->get()->keyBy('user_id');
        $cobros = self::cobradoPorUsuario($ini, $fin, $soloId);
        $ordenes = $solo(DB::table('ordenes_reparacion')->tap(Papelera::sin('ordenes_reparacion'))->whereBetween('fecha_ingreso', [$ini, $fin]), 'recibido_por')
            ->selectRaw('recibido_por AS user_id, COUNT(*) AS n')->groupBy('recibido_por')->pluck('n', 'user_id');
        $aceptados = $solo(DB::table('orden_autorizaciones')->where('decision', 'aprobada')->whereBetween('fecha', [$ini, $fin]), 'user_id')
            ->selectRaw('user_id, COUNT(*) AS n')->groupBy('user_id')->pluck('n', 'user_id');
        $devol = $solo(DB::table('venta_devoluciones')->whereBetween('created_at', [$iniUtc, $finUtc]), 'user_id')
            ->selectRaw('user_id, COUNT(*) AS n, SUM(importe) AS total')->groupBy('user_id')->get()->keyBy('user_id');

        $ids = collect([$ventas->keys(), array_keys($cobros), $ordenes->keys(), $aceptados->keys(), $devol->keys()])->flatten()->map(fn ($i) => (int) $i)->unique()->values();
        $nombres = User::query()->whereIn('id', $ids)->pluck('name', 'id');

        return $ids->map(function ($id) use ($ventas, $cobros, $ordenes, $aceptados, $devol, $nombres) {
            $n = (int) ($ventas[$id]->n ?? 0);
            $total = Dinero::normalizar((string) ($ventas[$id]->total ?? '0'));

            return [
                'id' => $id,
                'nombre' => $nombres[$id] ?? "Usuario #{$id}",
                'ventas' => $n,
                'vendido' => $total,
                'cobrado' => $cobros[$id] ?? '0.00',
                'ordenes' => (int) ($ordenes[$id] ?? 0),
                'aceptados' => (int) ($aceptados[$id] ?? 0),
                'devoluciones' => (int) ($devol[$id]->n ?? 0),
                'devuelto' => Dinero::normalizar((string) ($devol[$id]->total ?? '0')),
                'ticket' => $n > 0 ? Dinero::normalizar(bcdiv($total, (string) $n, 2)) : '0.00',
            ];
        })->sortByDesc(fn ($v) => (float) $v['vendido'])->values()->all();
    }

    /**
     * Serie del negocio agrupada (día, semana o mes) y totales, para comparar períodos.
     *
     * @return array{serie: list<array<string, mixed>>, totales: array<string, mixed>}
     */
    public static function general(Carbon $desde, Carbon $hasta, string $agrupar = 'dia'): array
    {
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        [$iniUtc, $finUtc] = [Indicadores::utc($ini), Indicadores::utc($fin)];
        $clave = fn (Carbon $d) => match ($agrupar) {
            'mes' => $d->format('Y-m'),
            'semana' => $d->copy()->startOfWeek()->format('Y-m-d'),
            default => $d->format('Y-m-d'),
        };

        $serie = [];
        for ($d = $desde->copy()->startOfDay(); $d->lte($hasta); $d = $d->addDay()) {
            $k = $clave($d);
            $serie[$k] ??= ['clave' => $k, 'ventas' => '0.00', 'cantidad_ventas' => 0, 'cobrado' => '0.00', 'ingresadas' => 0, 'finalizadas' => 0, 'segundos' => 0];
        }
        $local = fn ($v) => Carbon::parse($v);
        $deUtc = fn ($v) => Carbon::parse($v, 'UTC')->setTimezone(CuentaCorriente::ZONA);

        foreach (DB::table('ventas')->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin])->get(['fecha', 'total']) as $v) {
            $k = $clave($local($v->fecha));
            $serie[$k]['ventas'] = Dinero::sumar($serie[$k]['ventas'], Dinero::normalizar((string) $v->total));
            $serie[$k]['cantidad_ventas']++;
        }
        foreach (self::movimientosCobro($ini, $fin) as $m) {
            $k = $clave($local($m->fecha));
            $serie[$k]['cobrado'] = Dinero::sumar($serie[$k]['cobrado'], $m->efecto);
        }
        foreach (DB::table('ordenes_reparacion')->tap(Papelera::sin('ordenes_reparacion'))->whereBetween('fecha_ingreso', [$ini, $fin])->pluck('fecha_ingreso') as $f) {
            $serie[$clave($local($f))]['ingresadas']++;
        }
        foreach (self::finalizadas($iniUtc, $finUtc) as $f) {
            $serie[$clave($deUtc($f->fecha))]['finalizadas']++;
        }
        foreach (DB::table('orden_tiempos')->whereBetween('inicio', [$iniUtc, $finUtc])->get(['inicio', 'fin', 'segundos']) as $t) {
            $serie[$clave($deUtc($t->inicio))]['segundos'] += self::segundos($t);
        }
        $serie = array_values($serie);

        $totales = [
            'ventas' => array_reduce($serie, fn ($a, $s) => Dinero::sumar($a, $s['ventas']), '0.00'),
            'cantidad_ventas' => array_sum(array_column($serie, 'cantidad_ventas')),
            'cobrado' => array_reduce($serie, fn ($a, $s) => Dinero::sumar($a, $s['cobrado']), '0.00'),
            'ingresadas' => array_sum(array_column($serie, 'ingresadas')),
            'finalizadas' => array_sum(array_column($serie, 'finalizadas')),
            'segundos' => array_sum(array_column($serie, 'segundos')),
        ];
        $totales['ticket'] = $totales['cantidad_ventas'] > 0 ? Dinero::normalizar(bcdiv($totales['ventas'], (string) $totales['cantidad_ventas'], 2)) : '0.00';

        return ['serie' => $serie, 'totales' => $totales];
    }

    /** Período anterior de la misma duración (termina el día antes de $desde). */
    public static function anterior(Carbon $desde, Carbon $hasta): array
    {
        $dias = (int) $desde->copy()->startOfDay()->diffInDays($hasta->copy()->startOfDay()) + 1;
        $hastaAnt = $desde->copy()->subDay();

        return [$hastaAnt->copy()->subDays($dias - 1), $hastaAnt];
    }

    /** Órdenes que pasaron a terminadas en el período (fecha UTC) con su técnico. */
    private static function finalizadas(string $iniUtc, string $finUtc)
    {
        return DB::table('orden_estados_historial as h')->join('ordenes_reparacion as o', 'o.id', '=', 'h.orden_id')
            ->whereIn('h.estado_nuevo', ['listo_para_retirar', 'sin_reparacion'])->whereBetween('h.created_at', [$iniUtc, $finUtc])
            ->selectRaw('h.orden_id, h.created_at AS fecha, COALESCE(o.reparacion_tecnico_id, o.tecnico_id) AS tecnico')
            ->get()->unique('orden_id')->values();
    }

    /** @return array<int, string> user_id => cobrado neto */
    private static function cobradoPorUsuario(string $ini, string $fin, ?int $soloId): array
    {
        $res = [];
        foreach (self::movimientosCobro($ini, $fin, $soloId) as $m) {
            $res[(int) $m->user_id] = Dinero::sumar($res[(int) $m->user_id] ?? '0.00', $m->efecto);
        }

        return $res;
    }

    /** Cobros (y sus reversiones) de la caja, con el efecto firmado. */
    public static function movimientosCobro(string $ini, string $fin, ?int $soloId = null)
    {
        return DB::table('caja_movimientos as c')->leftJoin('caja_movimientos as o', 'o.id', '=', 'c.revierte_id')
            ->whereBetween('c.fecha', [$ini, $fin])
            ->where(fn ($q) => $q->whereIn('c.tipo', Caja::COBROS)->orWhere(fn ($r) => $r->where('c.tipo', 'reversion')->whereIn('o.tipo', Caja::COBROS)))
            ->when($soloId !== null, fn ($q) => $q->where('c.user_id', $soloId))
            ->get(['c.id', 'c.fecha', 'c.user_id', 'c.importe', 'c.sentido', 'c.concepto'])
            ->map(function ($m) {
                $imp = Dinero::normalizar((string) $m->importe);
                $m->efecto = $m->sentido > 0 ? $imp : Dinero::negar($imp);

                return $m;
            });
    }

    public static function segundos(object $t): int
    {
        if ($t->segundos !== null) {
            return (int) $t->segundos;
        }

        return max(0, (int) Carbon::parse($t->inicio, 'UTC')->diffInSeconds($t->fin ? Carbon::parse($t->fin, 'UTC') : RelojNegocio::operativo(), true));
    }
}
