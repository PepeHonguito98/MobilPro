<?php

namespace App\Support\Estadisticas;

use App\Models\Actividad;
use App\Models\User;
use App\Support\Avatar\Papelera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\PreparadorDemo;
use App\Support\Finanzas\Indicadores;
use App\Support\Finanzas\Rentabilidad;
use App\Support\Ordenes\Tecnicos;
use App\Support\Ordenes\TrabajoTecnico;
use App\Support\Permisos\Permisos;
use App\Support\Ventas\HistorialVentas;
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
        'unidades' => ['Unidades vendidas', 'ventas', false],
        'facturado_ordenes' => ['Órdenes facturadas', 'taller', true],
    ];

    /** Estado actual del taller por técnico (no se compara con el período anterior). clave => [nombre, grupo]. */
    public const ESTADO = [
        'pendientes' => ['Pendientes (todas)', 'taller'],
        'pendientes_periodo' => ['Pendientes del período', 'taller'],
        'listas_hoy' => ['Listas hoy', 'taller'],
    ];

    /** Qué cuenta cada número (se muestra en el detalle para poder auditarlo). */
    public const COMO = [
        'reparadas' => 'Órdenes que la persona cerró como «Reparación finalizada (OK)» en el período (una vez por orden).',
        'no_reparadas' => 'Órdenes que la persona pasó a «Sin reparación» en el período.',
        'cotizadas' => 'Cotizaciones que la persona preparó en el período (una vez por orden).',
        'tomadas' => 'Órdenes que la persona tomó del tablero en el período.',
        'entregadas' => 'Entregas al cliente que la persona registró en el período.',
        'segundos' => 'Tramos del cronómetro de trabajo que la persona empezó en el período.',
        'ventas' => 'Ventas no anuladas que la persona registró en el período.',
        'vendido' => 'Total de las ventas no anuladas que la persona registró en el período.',
        'cobrado' => 'Cobros de caja que la persona registró en el período, menos sus reversiones.',
        'recibidas' => 'Órdenes que la persona recibió en el mostrador en el período.',
        'aceptados' => 'Aprobaciones de presupuesto que la persona registró en el período.',
        'devoluciones' => 'Devoluciones de ventas que la persona registró en el período.',
        'acciones' => 'Acciones de la persona en el registro de actividad, en el período.',
        'unidades' => 'Unidades de las ventas no anuladas que la persona registró en el período, sin las devueltas.',
        'facturado_ordenes' => 'Importe final de las órdenes entregadas en el período, a nombre del técnico que las reparó.',
        'pendientes' => 'Órdenes abiertas hoy a nombre del técnico (sin terminar), sin importar cuándo ingresaron.',
        'pendientes_periodo' => 'Órdenes abiertas hoy a nombre del técnico que ingresaron en el período.',
        'listas_hoy' => 'Órdenes que la persona pasó hoy a «Listo para retirar».',
    ];

    /** Sectores del equipo. */
    public const SECTORES = ['todos' => 'Todos', 'vendedores' => 'Vendedores', 'tecnicos' => 'Técnicos'];

    /** Límite de filas del detalle de un número. */
    public const LIMITE_DETALLE = 500;

    private const IMPORTES = ['vendido', 'cobrado', 'facturado_ordenes'];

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

        $estado = self::estadoTaller($desde, $hasta, $soloIds);
        $conEstado = $estado['pendientes']->pluck('user_id')->merge($estado['listas_hoy']->pluck('user_id'));

        $ids = collect(array_keys($actual))->merge(self::empleados())->merge($conEstado)->map(fn ($i) => (int) $i)->when($soloIds !== null, fn ($c) => $c->intersect($soloIds))->unique()->values();
        $usuarios = User::query()->whereIn('id', $ids)->get()->keyBy('id');
        Permisos::precargar($usuarios);
        $personas = $ids->map(function (int $id) use ($usuarios, $actual, $anterior, $importes, $tipos, $ev, $estado) {
            $fila = self::fila($id, $usuarios[$id] ?? null, $actual[$id] ?? self::vacia($importes)) + [
                'anterior' => $anterior[$id] ?? self::vacia($importes),
                'por_tipo' => $tipos[$id] ?? [],
                'por_modulo' => $ev['acciones']->where('user_id', $id)->countBy('modulo')->all(),
            ];
            foreach (array_keys(self::ESTADO) as $k) {
                $fila[$k] = $estado[$k]->where('user_id', $id)->count();
            }
            $fila['sectores'] = self::sectores($usuarios[$id] ?? null, $fila);

            return $fila;
        })->sortByDesc(fn ($p) => [$p['reparadas'] + $p['ventas'], $p['acciones']])->values()->all();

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
            'margenes' => $importes ? self::margenes($desde, $hasta) : null,
        ];
    }

    /**
     * Sectores de una persona: el técnico, en Técnicos; vendedor y asistente, en Vendedores. Socios y Programador entran
     * en el sector donde tuvieron actividad en el período (o en el que tienen órdenes pendientes).
     *
     * @param  array<string, mixed>  $fila
     * @return list<string>
     */
    private static function sectores(?User $u, array $fila): array
    {
        $rol = $u ? Permisos::rol($u) : null;
        if ($rol === 'tecnico') {
            return ['tecnicos'];
        }
        if (in_array($rol, ['vendedor', 'asistente'], true)) {
            return ['vendedores'];
        }
        $suma = fn (array $claves) => array_sum(array_map(fn ($k) => (int) ($fila[$k] ?? 0), $claves));
        $res = [];
        if ($suma(['reparadas', 'no_reparadas', 'cotizadas', 'tomadas', 'segundos', 'pendientes', 'listas_hoy']) > 0) {
            $res[] = 'tecnicos';
        }
        if ($suma(['ventas', 'recibidas', 'aceptados', 'devoluciones', 'entregadas']) > 0) {
            $res[] = 'vendedores';
        }

        return $res;
    }

    /**
     * Margen de contribución por persona (solo con permiso de importes): las órdenes entregadas, al técnico que las
     * reparó ({@see Rentabilidad::resumen}), y las ventas, a quien las registró ({@see Rentabilidad::ventasPorVendedor}).
     *
     * @return array{ordenes: array<int, array<string, mixed>>, ventas: array<int, array<string, mixed>>, sin_costo: int}
     */
    private static function margenes(Carbon $desde, Carbon $hasta): array
    {
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $ordenes = Rentabilidad::resumen($ini, $fin);
        $ventas = Rentabilidad::ventasPorVendedor($ini, $fin);
        $sinId = fn (array $filas) => collect($filas)->filter(fn ($f) => $f['id'] !== null)->keyBy('id')->map(fn ($f) => [
            'ingreso' => $f['ingreso'], 'costo' => $f['costo'], 'margen' => $f['margen'], 'cantidad' => $f['cantidad'],
        ])->all();

        return [
            'ordenes' => $sinId($ordenes['tecnicos']),
            'ventas' => $sinId($ventas['vendedores']),
            'sin_costo' => $ordenes['sin_costo'] + $ventas['sin_costo'],
        ];
    }

    /**
     * Estado actual del taller como eventos: órdenes abiertas a nombre de cada técnico (todas y las que ingresaron en el
     * período) y las que cada persona pasó hoy a «Listo para retirar».
     *
     * @param  list<int>|null  $ids
     * @return array<string, Collection<int, object>>
     */
    private static function estadoTaller(Carbon $desde, Carbon $hasta, ?array $ids, ?string $solo = null): array
    {
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        [$hoyIni, $hoyFin] = Indicadores::limites(Carbon::now(CuentaCorriente::ZONA), Carbon::now(CuentaCorriente::ZONA));
        $local = fn ($v) => Carbon::parse($v, CuentaCorriente::ZONA);
        $abiertas = fn () => DB::table('ordenes_reparacion')->tap(Papelera::sin('ordenes_reparacion'))->whereIn('estado', Tecnicos::ESTADOS_TOMABLES)
            ->whereNotNull('tecnico_id')->when($ids !== null, fn ($q) => $q->whereIn('tecnico_id', $ids));
        $comoEvento = fn ($o) => (object) ['user_id' => (int) $o->tecnico_id, 'fecha' => $local($o->fecha_ingreso), 'valor' => 1, 'orden_id' => (int) $o->id];

        $fuentes = [
            'pendientes' => fn () => $abiertas()->orderBy('fecha_ingreso')->get(['id', 'tecnico_id', 'fecha_ingreso'])->map($comoEvento),
            'pendientes_periodo' => fn () => $abiertas()->whereBetween('fecha_ingreso', [$ini, $fin])->orderBy('fecha_ingreso')
                ->get(['id', 'tecnico_id', 'fecha_ingreso'])->map($comoEvento),
            'listas_hoy' => fn () => DB::table('orden_estados_historial')->where('estado_nuevo', 'listo_para_retirar')->whereNotNull('user_id')
                ->whereBetween('created_at', [Indicadores::utc($hoyIni), Indicadores::utc($hoyFin)])
                ->when($ids !== null, fn ($q) => $q->whereIn('user_id', $ids))->orderBy('created_at')->get(['orden_id', 'user_id', 'created_at'])
                ->unique(fn ($f) => $f->orden_id.'-'.$f->user_id)
                ->map(fn ($f) => (object) ['user_id' => (int) $f->user_id, 'fecha' => Carbon::parse($f->created_at, 'UTC')->setTimezone(CuentaCorriente::ZONA), 'valor' => 1, 'orden_id' => (int) $f->orden_id])
                ->values(),
        ];

        return array_map(fn (callable $f) => $f(), $solo === null ? $fuentes : array_intersect_key($fuentes, [$solo => true]));
    }

    /**
     * Detalle auditable de un número: los registros que se contaron para un indicador, en el período y de las personas
     * pedidas, con un enlace a la orden o la venta cuando quien mira la puede abrir.
     *
     * @param  list<int>|null  $ids
     * @return array{indicador: string, nombre: string, como: string, importe: bool, total: int, suma: string|int, filas: list<array<string, mixed>>}
     */
    public static function detalle(string $indicador, Carbon $desde, Carbon $hasta, User $quien, bool $importes, ?array $ids): array
    {
        $esEstado = array_key_exists($indicador, self::ESTADO);
        $importe = in_array($indicador, self::IMPORTES, true);
        abort_unless($esEstado || array_key_exists($indicador, self::INDICADORES), 404);
        abort_if($importe && ! $importes, 403, 'No tenés permiso para ver importes.');

        $eventos = ($esEstado ? self::estadoTaller($desde, $hasta, $ids, $indicador) : self::eventos($desde, $hasta, $quien, $ids, $indicador))[$indicador]
            ->sortByDesc(fn ($e) => $e->fecha->getTimestamp())->values();
        $suma = $importe ? $eventos->reduce(fn ($a, $e) => Dinero::sumar($a, $e->valor), '0.00') : (int) $eventos->sum('valor');
        $mostrar = $eventos->take(self::LIMITE_DETALLE);

        $nombres = User::query()->whereIn('id', $mostrar->pluck('user_id')->unique())->pluck('name', 'id');
        $ordenIds = $mostrar->pluck('orden_id')->filter()->unique()->values()->all();
        $ventaIds = $mostrar->pluck('venta_id')->filter()->unique()->values()->all();
        $ordenes = $ordenIds === [] ? collect() : DB::table('ordenes_reparacion')->whereIn('id', $ordenIds)->pluck('numero', 'id');
        $ventas = $ventaIds === [] ? collect() : DB::table('ventas')->whereIn('id', $ventaIds)->pluck('numero', 'id');
        $verOrdenes = $quien->can('ordenes.ver');
        $abribles = $quien->can('ventas.ver') ? HistorialVentas::abribles($ventaIds, $quien) : [];
        $verActividad = $quien->can('actividad.ver');

        $filas = $mostrar->map(function ($e) use ($nombres, $ordenes, $ventas, $verOrdenes, $abribles, $verActividad, $indicador) {
            $ref = null;
            if (! empty($e->venta_id)) {
                $ref = ['texto' => 'Venta '.($ventas[$e->venta_id] ?? "#{$e->venta_id}"), 'url' => isset($abribles[$e->venta_id]) ? route('panel.ventas.show', $e->venta_id) : null];
            } elseif (! empty($e->orden_id)) {
                $ref = ['texto' => 'Orden '.($ordenes[$e->orden_id] ?? "#{$e->orden_id}"), 'url' => $verOrdenes ? route('panel.ordenes.show', $e->orden_id) : null];
            } elseif ($indicador === 'acciones') {
                // El texto de cada acción es del registro de actividad: solo para quien lo puede ver.
                $ref = ['texto' => (Actividad::MODULOS[$e->modulo ?? ''] ?? (string) ($e->modulo ?? '—')).($verActividad && ! empty($e->texto) ? ' · '.$e->texto : ''), 'url' => null];
            } elseif (! empty($e->texto)) {
                $ref = ['texto' => (string) $e->texto, 'url' => null];
            }

            return [
                'fecha' => $e->fecha->format('Y-m-d H:i'),
                'persona' => $nombres[$e->user_id] ?? "Usuario #{$e->user_id}",
                'valor' => $e->valor,
                'referencia' => $ref,
            ];
        })->values()->all();

        $def = self::ESTADO[$indicador] ?? self::INDICADORES[$indicador];

        return [
            'indicador' => $indicador,
            'nombre' => $def[0],
            'como' => self::COMO[$indicador],
            'importe' => $importe,
            'total' => $eventos->count(),
            'suma' => $suma,
            'filas' => $filas,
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
     * Cada indicador como lista de eventos {user_id, fecha (hora argentina), valor, orden_id?, venta_id?, modulo?, texto?}.
     * Con $solo se calcula un único indicador (para el detalle de un número).
     *
     * @param  list<int>|null  $ids
     * @return array<string, Collection<int, object>>
     */
    private static function eventos(Carbon $desde, Carbon $hasta, User $quien, ?array $ids, ?string $solo = null): array
    {
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $utc = [Indicadores::utc($ini), Indicadores::utc($fin)];
        $deUtc = fn ($v) => Carbon::parse($v, 'UTC')->setTimezone(CuentaCorriente::ZONA);
        $local = fn ($v) => Carbon::parse($v, CuentaCorriente::ZONA);
        $filtro = fn ($q, string $col) => $q->whereNotNull($col)->when($ids !== null, fn ($w) => $w->whereIn($col, $ids));
        $ev = fn ($user, $fecha, $valor = 1, array $extra = []) => (object) (['user_id' => (int) $user, 'fecha' => $fecha, 'valor' => $valor] + $extra);
        $porOrden = fn (Collection $filas, string $usuario, string $fecha) => $filas->unique(fn ($f) => $f->orden_id.'-'.$f->{$usuario})
            ->map(fn ($f) => $ev($f->{$usuario}, $deUtc($f->{$fecha}), 1, ['orden_id' => (int) $f->orden_id]))->values();

        $historial = fn (callable $condicion) => $filtro(DB::table('orden_estados_historial')->whereBetween('created_at', $utc), 'user_id')
            ->tap($condicion)->orderBy('created_at')->get(['orden_id', 'user_id', 'created_at']);

        $cacheVentas = null;
        $ventas = function () use (&$cacheVentas, $filtro, $ini, $fin) {
            return $cacheVentas ??= $filtro(DB::table('ventas')->tap(Papelera::sin('ventas'))->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin]), 'user_id')
                ->get(['id', 'user_id', 'fecha', 'total']);
        };

        $fuentes = [
            'reparadas' => fn () => $porOrden($historial(fn ($q) => $q->whereIn('estado_nuevo', ['en_control_calidad', 'listo_para_retirar'])
                ->where('observacion', 'like', TrabajoTecnico::PREFIJO_OK.'%')), 'user_id', 'created_at'),
            'no_reparadas' => fn () => $porOrden($historial(fn ($q) => $q->where('estado_nuevo', 'sin_reparacion')), 'user_id', 'created_at'),
            'cotizadas' => fn () => $porOrden($filtro(DB::table('orden_cotizaciones')->whereBetween('created_at', $utc), 'user_id')->orderBy('created_at')
                ->get(['orden_id', 'user_id', 'created_at']), 'user_id', 'created_at'),
            'tomadas' => fn () => $porOrden($filtro(DB::table('orden_asignaciones')->where('accion', 'tomar')->whereBetween('created_at', $utc), 'tecnico_id')->orderBy('created_at')
                ->get(['orden_id', 'tecnico_id', 'created_at']), 'tecnico_id', 'created_at'),
            'entregadas' => fn () => $porOrden($filtro(DB::table('orden_entregas')->whereBetween('fecha', $utc), 'entregado_por')->orderBy('fecha')
                ->get(['orden_id', 'entregado_por', 'fecha']), 'entregado_por', 'fecha'),
            'segundos' => fn () => $filtro(DB::table('orden_tiempos')->whereBetween('inicio', $utc), 'user_id')->get(['orden_id', 'user_id', 'inicio', 'fin', 'segundos'])
                ->map(fn ($t) => $ev($t->user_id, $deUtc($t->inicio), Rendimiento::segundos($t), ['orden_id' => (int) $t->orden_id])),
            'ventas' => fn () => $ventas()->map(fn ($v) => $ev($v->user_id, $local($v->fecha), 1, ['venta_id' => (int) $v->id])),
            'vendido' => fn () => $ventas()->map(fn ($v) => $ev($v->user_id, $local($v->fecha), Dinero::normalizar((string) $v->total), ['venta_id' => (int) $v->id])),
            'cobrado' => fn () => Rendimiento::movimientosCobro($ini, $fin)->filter(fn ($m) => $m->user_id !== null && ($ids === null || in_array((int) $m->user_id, $ids, true)))
                ->map(fn ($m) => $ev($m->user_id, $local($m->fecha), $m->efecto, ['texto' => $m->concepto ?? null]))->values(),
            'recibidas' => fn () => $filtro(DB::table('ordenes_reparacion')->tap(Papelera::sin('ordenes_reparacion'))->whereBetween('fecha_ingreso', [$ini, $fin]), 'recibido_por')
                ->get(['id', 'recibido_por', 'fecha_ingreso'])->map(fn ($o) => $ev($o->recibido_por, $local($o->fecha_ingreso), 1, ['orden_id' => (int) $o->id])),
            'aceptados' => fn () => $filtro(DB::table('orden_autorizaciones as a')->join('orden_cotizaciones as c', 'c.id', '=', 'a.cotizacion_id')
                ->where('a.decision', 'aprobada')->whereBetween('a.fecha', [$ini, $fin]), 'a.user_id')
                ->get(['c.orden_id', 'a.user_id', 'a.fecha'])->map(fn ($a) => $ev($a->user_id, $local($a->fecha), 1, ['orden_id' => (int) $a->orden_id])),
            'devoluciones' => fn () => $filtro(DB::table('venta_devoluciones')->whereBetween('created_at', $utc), 'user_id')
                ->get(['venta_id', 'user_id', 'created_at'])->map(fn ($d) => $ev($d->user_id, $deUtc($d->created_at), 1, ['venta_id' => (int) $d->venta_id])),
            'acciones' => fn () => $filtro(DB::table('actividades')->where('simulada', false)->whereBetween('created_at', $utc), 'user_id')
                ->when(Permisos::rol($quien) !== 'admin_programador', fn ($q) => $q->where('solo_admin', false))
                ->get(['user_id', 'modulo', 'titulo', 'created_at'])->map(fn ($a) => $ev($a->user_id, $deUtc($a->created_at), 1, ['modulo' => $a->modulo, 'texto' => $a->titulo])),
            'unidades' => function () use ($ventas, $ev, $local) {
                $lista = $ventas();
                $n = $lista->isEmpty() ? collect() : DB::table('venta_detalles')->whereIn('venta_id', $lista->pluck('id')->all())
                    ->selectRaw('venta_id, SUM(cantidad - cantidad_devuelta) AS n')->groupBy('venta_id')->pluck('n', 'venta_id');

                return $lista->filter(fn ($v) => (int) ($n[$v->id] ?? 0) > 0)
                    ->map(fn ($v) => $ev($v->user_id, $local($v->fecha), (int) $n[$v->id], ['venta_id' => (int) $v->id]))->values();
            },
            // Lo facturado por las órdenes, al técnico que las reparó (criterio de Rentabilidad::resumen).
            'facturado_ordenes' => fn () => DB::table('orden_entregas as e')->join('ordenes_reparacion as o', 'o.id', '=', 'e.orden_id')
                ->whereBetween('e.fecha', $utc)->whereRaw('COALESCE(o.reparacion_tecnico_id, o.tecnico_id) IS NOT NULL')
                ->when($ids !== null, fn ($q) => $q->whereIn(DB::raw('COALESCE(o.reparacion_tecnico_id, o.tecnico_id)'), $ids))
                ->orderBy('e.fecha')->get(['e.orden_id', 'e.fecha', 'e.importe_final', DB::raw('COALESCE(o.reparacion_tecnico_id, o.tecnico_id) AS tecnico')])
                ->map(fn ($e) => $ev($e->tecnico, $deUtc($e->fecha), Dinero::normalizar((string) $e->importe_final), ['orden_id' => (int) $e->orden_id])),
        ];

        return array_map(fn (callable $f) => $f(), $solo === null ? $fuentes : array_intersect_key($fuentes, [$solo => true]));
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
