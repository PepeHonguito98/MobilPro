<?php

namespace App\Support\Finanzas;

use App\Models\ArticuloInventario;
use App\Support\Clientes\Dinero;
use App\Support\Estadisticas\Rendimiento;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Libro de ingresos y egresos por categoría y tabla de flujo de efectivo (Informes), desde la caja con el mismo
 * criterio que Informes::flujo(): sin transferencias, acreditaciones entre cuentas ni saldos iniciales; cada reversión
 * se netea en la categoría del movimiento que revierte.
 *
 * - Gastos: la categoría del gasto (Alquiler, Servicios, Sueldos…).
 * - Cobros de ventas: se reparten entre equipos, módulos y repuestos, y otros productos según el peso de cada línea en
 *   la venta (subtotal menos lo devuelto).
 * - Cobros de órdenes: Reparaciones.
 */
final class LibroFinanciero
{
    /** Categorías fijas: clave => [texto, grupo]. Los gastos usan «gasto:<id de categoría>». */
    public const CATEGORIAS = [
        'reparaciones' => ['Reparaciones', 'ingreso'],
        'venta_equipos' => ['Ventas de equipos', 'ingreso'],
        'venta_repuestos' => ['Ventas de módulos y repuestos', 'ingreso'],
        'venta_otros' => ['Ventas de otros productos', 'ingreso'],
        'cobro_cuenta' => ['Cobros de cuenta corriente', 'ingreso'],
        'otros_ingresos' => ['Otros ingresos', 'ingreso'],
        'aportes' => ['Aportes de socios', 'ingreso'],
        'reintegros_proveedor' => ['Reintegros de proveedores', 'ingreso'],
        'rendiciones' => ['Devolución de retiros del personal', 'ingreso'],
        'pago_proveedor' => ['Pagos a proveedores', 'egreso'],
        'devoluciones' => ['Devoluciones a clientes', 'egreso'],
        'retiros_socios' => ['Retiros de socios', 'egreso'],
        'retiros_personal' => ['Retiros de caja del personal', 'egreso'],
        'gastos_sin_categoria' => ['Otros gastos', 'egreso'],
        'ajuste_entrada' => ['Ajustes de caja (entradas)', 'ingreso'],
        'ajuste_salida' => ['Ajustes de caja (salidas)', 'egreso'],
    ];

    private const POR_TIPO = [
        'cobro_orden' => 'reparaciones', 'cobro_cuenta' => 'cobro_cuenta', 'ingreso' => 'otros_ingresos', 'aporte' => 'aportes',
        'cobro_proveedor' => 'reintegros_proveedor', 'rendicion_fondos' => 'rendiciones', 'pago_proveedor' => 'pago_proveedor',
        'devolucion_orden' => 'devoluciones', 'devolucion_cuenta' => 'devoluciones', 'reintegro_venta' => 'devoluciones',
        'retiro' => 'retiros_socios', 'retiro_personal' => 'retiros_personal',
    ];

    /**
     * Libro del período con la variación contra el período anterior de igual duración.
     *
     * @param  array{ids: list<int>, sin_cuenta: bool}|null  $filtro
     * @return array{ingresos: array<string, mixed>, egresos: array<string, mixed>, neto: string, neto_anterior: string, variacion: ?string}
     */
    public static function libro(CarbonInterface $desde, CarbonInterface $hasta, ?array $filtro = null): array
    {
        [$desde, $hasta] = [Carbon::instance($desde), Carbon::instance($hasta)];
        $actual = self::porCategoria(self::movimientos($desde, $hasta, $filtro));
        [$d, $h] = Rendimiento::anterior($desde, $hasta);
        $anterior = self::porCategoria(self::movimientos($d, $h, $filtro));
        $nombres = self::nombresGastos();

        // En egresos la variación es del monto gastado (gastar menos = negativo, como en la app de referencia).
        $abs = fn (string $v) => ltrim($v, '-');
        $grupo = function (string $g) use ($actual, $anterior, $nombres, $abs) {
            $var = fn (string $a, string $b) => $g === 'egreso' ? self::variacion($abs($a), $abs($b)) : self::variacion($a, $b);
            $claves = collect(self::CATEGORIAS)->filter(fn ($c) => $c[1] === $g)->keys()
                ->merge($g === 'egreso' ? collect($nombres)->keys()->map(fn ($id) => "gasto:{$id}") : [])
                ->merge(collect($actual)->keys()->merge(collect($anterior)->keys())->filter(fn ($k) => self::grupoDe($k) === $g))
                ->unique();
            $filas = $claves->map(fn ($k) => [
                'clave' => $k, 'texto' => self::texto($k, $nombres),
                'importe' => $actual[$k] ?? '0.00', 'anterior' => $anterior[$k] ?? '0.00',
                'variacion' => $var($actual[$k] ?? '0.00', $anterior[$k] ?? '0.00'),
            ])->filter(fn ($f) => Dinero::comparar($f['importe'], '0') !== 0 || Dinero::comparar($f['anterior'], '0') !== 0
                || str_starts_with($f['clave'], 'gasto:') || in_array($f['clave'], ['reparaciones', 'venta_equipos', 'venta_repuestos', 'venta_otros'], true))
                ->sortBy(fn ($f) => $g === 'ingreso' ? -(float) $f['importe'] : (float) $f['importe'])->values();
            $total = $filas->reduce(fn ($a, $f) => Dinero::sumar($a, $f['importe']), '0.00');
            $totalAnterior = $filas->reduce(fn ($a, $f) => Dinero::sumar($a, $f['anterior']), '0.00');

            return ['total' => $total, 'anterior' => $totalAnterior, 'variacion' => $var($total, $totalAnterior), 'categorias' => $filas->all()];
        };
        $ingresos = $grupo('ingreso');
        $egresos = $grupo('egreso');
        $neto = Dinero::sumar($ingresos['total'], $egresos['total']);
        $netoAnterior = Dinero::sumar($ingresos['anterior'], $egresos['anterior']);

        return ['ingresos' => $ingresos, 'egresos' => $egresos, 'neto' => $neto, 'neto_anterior' => $netoAnterior, 'variacion' => self::variacion($neto, $netoAnterior)];
    }

    /**
     * Tabla de flujo: cantidad de movimientos (sin contar los revertidos ni las reversiones), promedio por día, promedio
     * por movimiento y total, para ingresos y egresos. Los días van hasta hoy si el período no terminó.
     *
     * @param  array{ids: list<int>, sin_cuenta: bool}|null  $filtro
     * @return array{dias: int, ingresos: array{cantidad: int, por_dia: string, por_movimiento: string, total: string}, egresos: array{cantidad: int, por_dia: string, por_movimiento: string, total: string}, neto: string}
     */
    public static function tablaFlujo(CarbonInterface $desde, CarbonInterface $hasta, ?array $filtro = null, ?CarbonInterface $hoy = null): array
    {
        [$desde, $hasta, $hoy] = [Carbon::instance($desde), Carbon::instance($hasta), $hoy ? Carbon::instance($hoy) : null];
        $movs = self::movimientos($desde, $hasta, $filtro);
        $porCategoria = self::porCategoria($movs);
        $fin = $hoy !== null && $hoy->lt($hasta) ? $hoy : $hasta;
        $dias = max(1, (int) $desde->copy()->startOfDay()->diffInDays($fin->copy()->startOfDay()) + 1);
        $revertidos = $movs->whereNotNull('revierte_id')->pluck('revierte_id')->flip();
        $efectivos = $movs->whereNull('revierte_id')->reject(fn ($m) => isset($revertidos[$m->id]));

        $fila = function (string $g) use ($porCategoria, $efectivos, $dias) {
            $total = collect($porCategoria)->filter(fn ($v, $k) => self::grupoDe($k) === $g)->reduce(fn ($a, $v) => Dinero::sumar($a, $v), '0.00');
            $cantidad = $efectivos->filter(fn ($m) => ($m->sentido > 0) === ($g === 'ingreso'))->count();

            return ['cantidad' => $cantidad, 'por_dia' => Dinero::prorratear($total, '1', (string) $dias),
                'por_movimiento' => $cantidad > 0 ? Dinero::prorratear($total, '1', (string) $cantidad) : '0.00', 'total' => $total];
        };
        $ingresos = $fila('ingreso');
        $egresos = $fila('egreso');

        return ['dias' => $dias, 'ingresos' => $ingresos, 'egresos' => $egresos, 'neto' => Dinero::sumar($ingresos['total'], $egresos['total'])];
    }

    /**
     * Movimientos de dinero del período (sin transferencias, acreditaciones ni saldos iniciales), con el movimiento que
     * revierte cada reversión.
     *
     * @param  array{ids: list<int>, sin_cuenta: bool}|null  $filtro
     */
    private static function movimientos(Carbon $desde, Carbon $hasta, ?array $filtro): Collection
    {
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $q = DB::table('caja_movimientos as c')->leftJoin('caja_movimientos as o', 'o.id', '=', 'c.revierte_id')
            ->whereBetween('c.fecha', [$ini, $fin])->whereNotIn('c.tipo', ['transferencia', 'acreditacion', 'apertura'])
            ->where(fn ($q) => $q->where('c.tipo', '!=', 'reversion')->orWhereNotIn('o.tipo', ['transferencia', 'acreditacion', 'apertura']));
        SeleccionCuentas::aplicar($q, $filtro, 'c.cuenta_financiera_id');

        return $q->get(['c.id', 'c.tipo', 'c.sentido', 'c.importe', 'c.revierte_id', 'c.origen_type', 'c.origen_id',
            'o.tipo as tipo_original', 'o.sentido as sentido_original', 'o.origen_type as origen_original_type', 'o.origen_id as origen_original_id']);
    }

    /** Neto por categoría (ingresos positivos, egresos negativos). @return array<string, string> */
    private static function porCategoria(Collection $movs): array
    {
        $base = fn ($m) => $m->tipo === 'reversion' ? (int) $m->revierte_id : (int) $m->id;
        $gastos = DB::table('gastos')->whereIn('caja_movimiento_id', $movs->map($base)->unique()->values())->pluck('categoria_id', 'caja_movimiento_id');
        $ventas = $movs->map(fn ($m) => $m->tipo === 'reversion' ? [$m->tipo_original, $m->origen_original_type, $m->origen_original_id] : [$m->tipo, $m->origen_type, $m->origen_id])
            ->filter(fn ($x) => $x[0] === 'cobro_venta' && $x[1] === 'venta')->map(fn ($x) => (int) $x[2])->unique()->values()->all();
        $pesos = self::pesosVentas($ventas);

        $res = [];
        $sumar = function (string $k, string $v) use (&$res) {
            $res[$k] = Dinero::sumar($res[$k] ?? '0.00', $v);
        };
        foreach ($movs as $m) {
            $tipo = $m->tipo === 'reversion' ? (string) $m->tipo_original : (string) $m->tipo;
            $importe = Dinero::normalizar((string) $m->importe);
            $efecto = $m->sentido > 0 ? $importe : Dinero::negar($importe);
            $origenTipo = $m->tipo === 'reversion' ? $m->origen_original_type : $m->origen_type;
            $origenId = (int) ($m->tipo === 'reversion' ? $m->origen_original_id : $m->origen_id);

            if ($tipo === 'gasto') {
                $cat = $gastos[$base($m)] ?? null;
                $sumar($cat !== null ? "gasto:{$cat}" : 'gastos_sin_categoria', $efecto);
            } elseif ($tipo === 'cobro_venta') {
                $reparto = $origenTipo === 'venta' ? ($pesos[$origenId] ?? null) : null;
                if ($reparto === null) {
                    $sumar('venta_otros', $efecto);

                    continue;
                }
                // Reparto proporcional; el último se lleva el redondeo para que la suma sea exacta.
                $resto = $efecto;
                $claves = array_keys($reparto['partes']);
                foreach ($claves as $i => $k) {
                    $parte = $i === count($claves) - 1 ? $resto : Dinero::prorratear($efecto, $reparto['partes'][$k], $reparto['total']);
                    $resto = Dinero::restar($resto, $parte);
                    $sumar($k, $parte);
                }
            } elseif ($tipo === 'ajuste') {
                $original = $m->tipo === 'reversion' ? (int) $m->sentido_original : (int) $m->sentido;
                $sumar($original > 0 ? 'ajuste_entrada' : 'ajuste_salida', $efecto);
            } else {
                $sumar(self::POR_TIPO[$tipo] ?? ($m->sentido > 0 ? 'otros_ingresos' : 'gastos_sin_categoria'), $efecto);
            }
        }

        return $res;
    }

    /**
     * Peso de equipos, módulos y repuestos, y otros productos en cada venta (subtotal menos lo devuelto).
     *
     * @param  list<int>  $ventas
     * @return array<int, array{total: string, partes: array<string, string>}>
     */
    private static function pesosVentas(array $ventas): array
    {
        if ($ventas === []) {
            return [];
        }
        $repuestos = ArticuloInventario::CLASIFICACIONES['repuestos']['categorias'];
        $categorias = DB::table('venta_detalles as d')->join('articulos_inventario as a', 'a.id', '=', 'd.producto_id')
            ->where('d.producto_tipo', 'articulo')->whereIn('d.venta_id', $ventas)->pluck('a.categoria', 'd.id');
        $res = [];
        foreach (DB::table('venta_detalles')->whereIn('venta_id', $ventas)->orderBy('id')->get(['id', 'venta_id', 'producto_tipo', 'cantidad', 'cantidad_devuelta', 'precio_unitario', 'subtotal']) as $l) {
            $neto = Dinero::restar(Dinero::normalizar((string) $l->subtotal), Dinero::multiplicar(Dinero::normalizar((string) $l->precio_unitario), (string) $l->cantidad_devuelta));
            if (! Dinero::esPositivo($neto)) {
                continue;
            }
            $k = $l->producto_tipo === 'equipo' ? 'venta_equipos'
                : (in_array($categorias[$l->id] ?? 'modulo', $repuestos, true) ? 'venta_repuestos' : 'venta_otros');
            $v = (int) $l->venta_id;
            $res[$v]['partes'][$k] = Dinero::sumar($res[$v]['partes'][$k] ?? '0.00', $neto);
            $res[$v]['total'] = Dinero::sumar($res[$v]['total'] ?? '0.00', $neto);
        }

        return $res;
    }

    /** @return array<int, string> */
    private static function nombresGastos(): array
    {
        return DB::table('gasto_categorias')->orderBy('orden')->orderBy('id')->pluck('nombre', 'id')->all();
    }

    private static function grupoDe(string $clave): string
    {
        return str_starts_with($clave, 'gasto:') ? 'egreso' : (self::CATEGORIAS[$clave][1] ?? 'egreso');
    }

    /** @param array<int, string> $nombres */
    private static function texto(string $clave, array $nombres): string
    {
        return str_starts_with($clave, 'gasto:') ? ($nombres[(int) substr($clave, 6)] ?? 'Gasto') : (self::CATEGORIAS[$clave][0] ?? $clave);
    }

    /** % de cambio sobre el valor absoluto del anterior (null si el anterior es 0). */
    private static function variacion(string $actual, string $anterior): ?string
    {
        $base = ltrim($anterior, '-');

        return bccomp($base, '0', 2) === 0 ? null : bcdiv(bcmul(Dinero::restar($actual, $anterior), '100', 4), $base, 0);
    }
}
