<?php

namespace App\Support\Estadisticas;

use App\Models\Actividad;
use App\Models\User;
use App\Support\Avatar\Papelera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\PreparadorDemo;
use App\Support\Finanzas\Indicadores;
use App\Support\Ordenes\TrabajoTecnico;
use App\Support\Permisos\Permisos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Estadísticas de cada persona (Inicio) y del equipo (Análisis → Estadísticas del equipo). Todo sale de registros que ya
 * existen y no se modifican; cada indicador se cuenta para quien hizo la acción:
 *
 * Taller
 * - Reparadas: cierres «Reparación finalizada (OK)» del historial (una vez por orden y persona). Por tipo de trabajo,
 *   cada orden reparada suma 1 a cada tipo que tiene (una orden con módulo e ISP cuenta en los dos).
 * - No reparadas: pasos a «Sin reparación». Cotizadas: cotizaciones preparadas. Tomadas: órdenes tomadas del tablero.
 * - Entregadas: entregas registradas. Horas: tramos del cronómetro que empezaron en el período.
 *
 * Ventas
 * - Ventas e importe vendido: ventas no anuladas que registró. Cobrado: cobros de caja menos sus reversiones.
 * - Recibidas: órdenes que recibió. Aceptados: aprobaciones de presupuesto que registró. Devoluciones: las que registró.
 *
 * Acciones: registros de la actividad (sin los del simulador; los «solo Programador», solo para el Programador).
 *
 * Los importes (vendido, cobrado, ticket) se quitan acá (sin la clave) cuando quien mira no los puede ver.
 */
final class EstadisticasPersonas
{
    /** clave => [nombre, grupo, es importe]. */
    public const INDICADORES = [
        'reparadas' => ['Reparadas', 'taller', false],
        'no_reparadas' => ['No reparadas', 'taller', false],
        'cotizadas' => ['Cotizadas', 'taller', false],
        'tomadas' => ['Tomadas', 'taller', false],
        'entregadas' => ['Entregadas', 'ventas', false],
        'segundos' => ['Horas trabajadas', 'taller', false],
        'ventas' => ['Ventas', 'ventas', false],
        'vendido' => ['Importe vendido', 'ventas', true],
        'cobrado' => ['Importe cobrado', 'ventas', true],
        'recibidas' => ['Órdenes recibidas', 'ventas', false],
        'aceptados' => ['Presupuestos aceptados', 'ventas', false],
        'devoluciones' => ['Devoluciones', 'ventas', false],
        'acciones' => ['Acciones registradas', 'acciones', false],
    ];

    private const IMPORTES = ['vendido', 'cobrado'];

    /**
     * Comparación del equipo en un período.
     *
     * @param  list<int>|null  $soloIds  personas elegidas (null: todas)
     * @return array<string, mixed>
     */
    public static function equipo(Carbon $desde, Carbon $hasta, string $agrupar, User $quien, bool $importes, ?array $soloIds = null): array
    {
        $ev = self::eventos($desde, $hasta, $quien, $soloIds);
        [$antD, $antH] = Rendimiento::anterior($desde, $hasta);
        $anterior = self::totales(self::eventos($antD, $antH, $quien, $soloIds), $importes);
        $actual = self::totales($ev, $importes);
        $tipos = self::porTipo($ev['reparadas']);

        $ids = collect(array_keys($actual))->merge(self::empleados())->map(fn ($i) => (int) $i)->when($soloIds !== null, fn ($c) => $c->intersect($soloIds))->unique()->values();
        $usuarios = User::query()->whereIn('id', $ids)->get()->keyBy('id');
        Permisos::precargar($usuarios);
        $personas = $ids->map(fn (int $id) => self::fila($id, $usuarios[$id] ?? null, $actual[$id] ?? self::vacia($importes)) + [
            'anterior' => $anterior[$id] ?? self::vacia($importes),
            'por_tipo' => $tipos[$id] ?? [],
            'por_modulo' => $ev['acciones']->where('user_id', $id)->countBy('modulo')->all(),
        ])->sortByDesc(fn ($p) => [$p['reparadas'] + $p['ventas'], $p['acciones']])->values()->all();

        $totalTipos = [];
        foreach ($tipos as $porTipo) {
            foreach ($porTipo as $t => $n) {
                $totalTipos[$t] = ($totalTipos[$t] ?? 0) + $n;
            }
        }
        arsort($totalTipos);

        return [
            'personas' => $personas,
            'serie' => self::serie($ev, $desde, $hasta, $agrupar, $importes),
            'tipos' => $totalTipos,
            'calor' => self::calor($ev['acciones']),
            'modulos' => Actividad::MODULOS,
        ];
    }

    /**
     * Lo de una persona para su Inicio: hoy, semana y mes, los tipos que más reparó en el mes y los últimos 30 días.
     *
     * @return array<string, mixed>
     */
    public static function persona(User $u, Carbon $hoy, bool $importes): array
    {
        $hoy = $hoy->copy()->startOfDay();
        $semana = $hoy->copy()->startOfWeek();
        $mes = $hoy->copy()->startOfMonth();
        $treinta = $hoy->copy()->subDays(29);
        $ev = self::eventos($semana->copy()->min($mes)->min($treinta), $hoy, $u, [$u->id]);
        $desde = fn (Carbon $d) => array_map(fn (Collection $c) => $c->filter(fn ($e) => $e->fecha->gte($d))->values(), $ev);

        $mesEv = $desde($mes);

        return [
            'hoy' => self::totales($desde($hoy), $importes)[$u->id] ?? self::vacia($importes),
            'semana' => self::totales($desde($semana), $importes)[$u->id] ?? self::vacia($importes),
            'mes' => self::totales($mesEv, $importes)[$u->id] ?? self::vacia($importes),
            'tipos_mes' => array_slice(self::porTipo($mesEv['reparadas'])[$u->id] ?? [], 0, 6, true),
            'serie' => self::serie($desde($treinta), $treinta, $hoy, 'dia', $importes),
        ];
    }

    /**
     * Cada indicador como lista de eventos {user_id, fecha (hora argentina), valor, orden_id?, modulo?}.
     *
     * @param  list<int>|null  $ids
     * @return array<string, Collection<int, object>>
     */
    private static function eventos(Carbon $desde, Carbon $hasta, User $quien, ?array $ids): array
    {
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $utc = [Indicadores::utc($ini), Indicadores::utc($fin)];
        $deUtc = fn ($v) => Carbon::parse($v, 'UTC')->setTimezone(CuentaCorriente::ZONA);
        $local = fn ($v) => Carbon::parse($v, CuentaCorriente::ZONA);
        $solo = fn ($q, string $col) => $q->whereNotNull($col)->when($ids !== null, fn ($w) => $w->whereIn($col, $ids));
        $ev = fn ($user, $fecha, $valor = 1, array $extra = []) => (object) (['user_id' => (int) $user, 'fecha' => $fecha, 'valor' => $valor] + $extra);
        $porOrden = fn (Collection $filas, string $usuario, string $fecha) => $filas->unique(fn ($f) => $f->orden_id.'-'.$f->{$usuario})
            ->map(fn ($f) => $ev($f->{$usuario}, $deUtc($f->{$fecha}), 1, ['orden_id' => (int) $f->orden_id]))->values();

        $historial = fn (callable $filtro) => $solo(DB::table('orden_estados_historial')->whereBetween('created_at', $utc), 'user_id')
            ->tap($filtro)->orderBy('created_at')->get(['orden_id', 'user_id', 'created_at']);

        $ventas = $solo(DB::table('ventas')->tap(Papelera::sin('ventas'))->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin]), 'user_id')
            ->get(['user_id', 'fecha', 'total']);

        return [
            'reparadas' => $porOrden($historial(fn ($q) => $q->whereIn('estado_nuevo', ['en_control_calidad', 'listo_para_retirar'])
                ->where('observacion', 'like', TrabajoTecnico::PREFIJO_OK.'%')), 'user_id', 'created_at'),
            'no_reparadas' => $porOrden($historial(fn ($q) => $q->where('estado_nuevo', 'sin_reparacion')), 'user_id', 'created_at'),
            'cotizadas' => $porOrden($solo(DB::table('orden_cotizaciones')->whereBetween('created_at', $utc), 'user_id')->orderBy('created_at')
                ->get(['orden_id', 'user_id', 'created_at']), 'user_id', 'created_at'),
            'tomadas' => $porOrden($solo(DB::table('orden_asignaciones')->where('accion', 'tomar')->whereBetween('created_at', $utc), 'tecnico_id')->orderBy('created_at')
                ->get(['orden_id', 'tecnico_id', 'created_at']), 'tecnico_id', 'created_at'),
            'entregadas' => $porOrden($solo(DB::table('orden_entregas')->whereBetween('fecha', $utc), 'entregado_por')->orderBy('fecha')
                ->get(['orden_id', 'entregado_por', 'fecha']), 'entregado_por', 'fecha'),
            'segundos' => $solo(DB::table('orden_tiempos')->whereBetween('inicio', $utc), 'user_id')->get(['user_id', 'inicio', 'fin', 'segundos'])
                ->map(fn ($t) => $ev($t->user_id, $deUtc($t->inicio), Rendimiento::segundos($t))),
            'ventas' => $ventas->map(fn ($v) => $ev($v->user_id, $local($v->fecha))),
            'vendido' => $ventas->map(fn ($v) => $ev($v->user_id, $local($v->fecha), Dinero::normalizar((string) $v->total))),
            'cobrado' => Rendimiento::movimientosCobro($ini, $fin)->filter(fn ($m) => $m->user_id !== null && ($ids === null || in_array((int) $m->user_id, $ids, true)))
                ->map(fn ($m) => $ev($m->user_id, $local($m->fecha), $m->efecto))->values(),
            'recibidas' => $solo(DB::table('ordenes_reparacion')->tap(Papelera::sin('ordenes_reparacion'))->whereBetween('fecha_ingreso', [$ini, $fin]), 'recibido_por')
                ->get(['recibido_por', 'fecha_ingreso'])->map(fn ($o) => $ev($o->recibido_por, $local($o->fecha_ingreso))),
            'aceptados' => $solo(DB::table('orden_autorizaciones')->where('decision', 'aprobada')->whereBetween('fecha', [$ini, $fin]), 'user_id')
                ->get(['user_id', 'fecha'])->map(fn ($a) => $ev($a->user_id, $local($a->fecha))),
            'devoluciones' => $solo(DB::table('venta_devoluciones')->whereBetween('created_at', $utc), 'user_id')
                ->get(['user_id', 'created_at'])->map(fn ($d) => $ev($d->user_id, $deUtc($d->created_at))),
            'acciones' => $solo(DB::table('actividades')->where('simulada', false)->whereBetween('created_at', $utc), 'user_id')
                ->when(Permisos::rol($quien) !== 'admin_programador', fn ($q) => $q->where('solo_admin', false))
                ->get(['user_id', 'modulo', 'created_at'])->map(fn ($a) => $ev($a->user_id, $deUtc($a->created_at), 1, ['modulo' => $a->modulo])),
        ];
    }

    /**
     * @param  array<string, Collection<int, object>>  $ev
     * @return array<int, array<string, int|string|null>>
     */
    private static function totales(array $ev, bool $importes): array
    {
        $res = [];
        foreach ($ev as $k => $eventos) {
            foreach ($eventos as $e) {
                $res[$e->user_id] ??= self::vacia(true);
                $res[$e->user_id][$k] = in_array($k, self::IMPORTES, true) ? Dinero::sumar($res[$e->user_id][$k], $e->valor) : $res[$e->user_id][$k] + $e->valor;
            }
        }

        return array_map(fn (array $t) => self::conTicket($t, $importes), $res);
    }

    /** @return array<string, int|string|null> */
    private static function vacia(bool $importes): array
    {
        $t = [];
        foreach (array_keys(self::INDICADORES) as $k) {
            $t[$k] = in_array($k, self::IMPORTES, true) ? '0.00' : 0;
        }

        return self::conTicket($t, $importes);
    }

    /** @param array<string, int|string|null> $t */
    private static function conTicket(array $t, bool $importes): array
    {
        $t['ticket'] = $t['ventas'] > 0 ? Dinero::normalizar(bcdiv((string) $t['vendido'], (string) $t['ventas'], 2)) : '0.00';
        if (! $importes) {
            foreach ([...self::IMPORTES, 'ticket'] as $k) {
                unset($t[$k]);
            }
        }

        return $t;
    }

    /**
     * Tipos de trabajo de las órdenes reparadas, por persona, de mayor a menor.
     *
     * @param  Collection<int, object>  $reparadas
     * @return array<int, array<string, int>>
     */
    private static function porTipo(Collection $reparadas): array
    {
        $tipos = $reparadas->isEmpty() ? collect() : DB::table('orden_tipo_trabajo as ot')->join('tipos_trabajo as t', 't.id', '=', 'ot.tipo_trabajo_id')
            ->whereIn('ot.orden_id', $reparadas->pluck('orden_id')->unique()->all())->get(['ot.orden_id', 't.nombre'])->groupBy('orden_id');
        $res = [];
        foreach ($reparadas as $r) {
            foreach ($tipos[$r->orden_id] ?? [] as $t) {
                $res[$r->user_id][$t->nombre] = ($res[$r->user_id][$t->nombre] ?? 0) + 1;
            }
        }
        foreach ($res as &$porTipo) {
            arsort($porTipo);
        }

        return $res;
    }

    /**
     * Serie por día, semana o mes: por cada indicador, por cada período, lo de cada persona.
     *
     * @param  array<string, Collection<int, object>>  $ev
     * @return list<array{clave: string, etiqueta: string, valores: array<string, array<int, int|string>>}>
     */
    private static function serie(array $ev, Carbon $desde, Carbon $hasta, string $agrupar, bool $importes): array
    {
        $clave = fn (Carbon $d) => match ($agrupar) {
            'mes' => $d->format('Y-m'),
            'semana' => $d->copy()->startOfWeek()->format('Y-m-d'),
            default => $d->format('Y-m-d'),
        };
        $etiqueta = fn (string $k) => match ($agrupar) {
            'mes' => substr($k, 5, 2).'/'.substr($k, 2, 2),
            default => ((int) substr($k, 8, 2)).'/'.((int) substr($k, 5, 2)),
        };
        $serie = [];
        for ($d = $desde->copy()->startOfDay(); $d->lte($hasta); $d = $d->addDay()) {
            $k = $clave($d);
            $serie[$k] ??= ['clave' => $k, 'etiqueta' => $etiqueta($k), 'valores' => []];
        }
        foreach ($ev as $ind => $eventos) {
            if (! $importes && in_array($ind, self::IMPORTES, true)) {
                continue;
            }
            foreach ($eventos as $e) {
                $k = $clave($e->fecha);
                if (! isset($serie[$k])) {
                    continue;
                }
                $actual = $serie[$k]['valores'][$ind][$e->user_id] ?? (in_array($ind, self::IMPORTES, true) ? '0.00' : 0);
                $serie[$k]['valores'][$ind][$e->user_id] = in_array($ind, self::IMPORTES, true) ? Dinero::sumar($actual, $e->valor) : $actual + $e->valor;
            }
        }

        return array_values($serie);
    }

    /**
     * Acciones por día de la semana (1 = lunes) y hora, en hora argentina.
     *
     * @param  Collection<int, object>  $acciones
     * @return list<array{dia: int, hora: int, n: int}>
     */
    private static function calor(Collection $acciones): array
    {
        $m = [];
        foreach ($acciones as $a) {
            $k = $a->fecha->dayOfWeekIso.'-'.$a->fecha->hour;
            $m[$k] = ($m[$k] ?? 0) + 1;
        }

        return collect($m)->map(fn ($n, $k) => ['dia' => (int) explode('-', $k)[0], 'hora' => (int) explode('-', $k)[1], 'n' => $n])->values()->all();
    }

    /** Usuarios activos con un rol (los empleados), aunque no hayan hecho nada en el período. @return list<int> */
    private static function empleados(): array
    {
        $usuarios = User::query()->where('activo', true)->where('id', '<=', PreparadorDemo::ID_ACTORES)->get();
        Permisos::precargar($usuarios);

        return $usuarios->filter(fn (User $u) => Permisos::rol($u) !== null)->pluck('id')->map(fn ($i) => (int) $i)->values()->all();
    }

    /** @param array<string, int|string|null> $totales */
    private static function fila(int $id, ?User $u, array $totales): array
    {
        $rol = $u ? Permisos::rol($u) : null;

        return ['id' => $id, 'nombre' => $u->name ?? "Usuario #{$id}", 'rol' => $rol ? (Permisos::ROLES[$rol][0] ?? $rol) : null] + $totales;
    }
}
