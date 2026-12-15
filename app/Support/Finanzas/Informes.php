<?php

namespace App\Support\Finanzas;

use App\Models\MedioPago;
use App\Models\Proveedor;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\DivisasDinero;
use App\Support\Estadisticas\Rendimiento;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Informes financieros (etapa 19F). El RESULTADO (lo que se ganó o perdió: ingresos
 * reconocidos menos costos y gastos, desde la contabilidad) se informa separado del FLUJO DE
 * EFECTIVO (dinero que entró y salió de la caja). No son la misma cifra: una venta a cuenta
 * es resultado sin flujo, y un cobro de una deuda vieja es flujo sin resultado.
 */
final class Informes
{
    /**
     * @param  array{ids: list<int>, sin_cuenta: bool}|null  $filtro  cuentas marcadas para el flujo (SeleccionCuentas)
     * @return array<string, mixed>
     */
    public static function periodo(Carbon $desde, Carbon $hasta, ?array $filtro = null): array
    {
        [$ini, $fin] = Indicadores::limites($desde, $hasta);
        $d = $desde->format('Y-m-d');
        $h = $hasta->format('Y-m-d');

        return [
            'resultado' => Contabilidad::resultado($d, $h),
            'flujo' => self::flujo($ini, $fin, $filtro),
            'caja_por_medio' => self::saldosPorMedio($fin),
            'deudas' => self::deudas(),
            'margenes' => self::margenes($ini, $fin),
        ];
    }

    /** Entradas y salidas de dinero por tipo (las transferencias entre medios no son flujo). */
    public static function flujo(string $ini, string $fin, ?array $filtro = null): array
    {
        $q = DB::table('caja_movimientos as c')->leftJoin('caja_movimientos as o', 'o.id', '=', 'c.revierte_id')
            ->whereBetween('c.fecha', [$ini, $fin])->whereNotIn('c.tipo', ['transferencia', 'acreditacion', 'apertura'])
            ->where(fn ($q) => $q->where('c.tipo', '!=', 'reversion')->orWhereNotIn('o.tipo', ['transferencia', 'acreditacion']));
        // Cuentas marcadas para los gráficos (SeleccionCuentas); null = todas.
        // Lo pagado o cobrado en divisa entra por «importe»: su equivalente en pesos a la cotización de ese movimiento.
        $filas = SeleccionCuentas::aplicar($q, $filtro, 'c.cuenta_financiera_id')->get(['c.tipo', 'c.sentido', 'c.importe', 'o.tipo AS tipo_original']);
        $entradas = $salidas = '0.00';
        $porTipo = [];
        foreach ($filas as $f) {
            $imp = Dinero::normalizar((string) $f->importe);
            $tipo = $f->tipo === 'reversion' ? ($f->tipo_original ?? 'reversion') : $f->tipo;
            $efecto = $f->sentido > 0 ? $imp : Dinero::negar($imp);
            $porTipo[$tipo] = Dinero::sumar($porTipo[$tipo] ?? '0.00', $efecto);
            $f->sentido > 0 ? $entradas = Dinero::sumar($entradas, $imp) : $salidas = Dinero::sumar($salidas, $imp);
        }

        return [
            'entradas' => $entradas, 'salidas' => $salidas, 'neto' => Dinero::restar($entradas, $salidas),
            'por_tipo' => collect($porTipo)->map(fn ($v, $t) => ['tipo' => $t, 'texto' => Caja::TIPOS[$t]['texto'] ?? $t, 'neto' => $v])
                ->sortBy(fn ($x) => (float) $x['neto'])->values()->all(),
        ];
    }

    /** Saldo acumulado de cada medio hasta una fecha (incluye transferencias). */
    public static function saldosPorMedio(string $hasta): array
    {
        // En pesos: el dinero en divisa se informa aparte, en su moneda.
        return DivisasDinero::soloPesos(DB::table('caja_movimientos'))->where('fecha', '<=', $hasta)->selectRaw('medio, SUM(importe * sentido) AS saldo')->groupBy('medio')->get()
            ->map(fn ($r) => ['medio' => (string) ($r->medio ?? ''), 'nombre' => MedioPago::nombre($r->medio), 'saldo' => Dinero::normalizar((string) $r->saldo)])
            ->sortByDesc(fn ($x) => (float) $x['saldo'])->values()->all();
    }

    /** Deudas a hoy: clientes que deben (cuentas corrientes) y deuda con proveedores. */
    public static function deudas(): array
    {
        $clientes = DB::table('cliente_movimientos')->selectRaw('cliente_id, SUM(importe * signo) AS saldo')->groupBy('cliente_id')->get();
        // En cuenta corriente, saldo negativo = deuda del cliente; positivo = dinero a su favor.
        $deben = $clientes->filter(fn ($c) => (float) $c->saldo < 0);
        $aFavor = $clientes->filter(fn ($c) => (float) $c->saldo > 0);
        $saldos = Tesoreria::saldosProveedores();
        $proveedores = Proveedor::query()->whereIn('id', array_keys($saldos))->orderBy('nombre')->get(['id', 'nombre'])->map(fn ($p) => ['id' => $p->id, 'nombre' => $p->nombre] + $saldos[$p->id])
            ->filter(fn ($p) => Dinero::esPositivo($p['deuda']) || Dinero::comparar($p['deuda'], '0') < 0)->values();

        return [
            'clientes_deben' => $deben->reduce(fn ($a, $c) => Dinero::restar($a, Dinero::normalizar((string) $c->saldo)), '0.00'),
            'clientes_cantidad' => $deben->count(),
            'clientes_a_favor' => $aFavor->reduce(fn ($a, $c) => Dinero::sumar($a, Dinero::normalizar((string) $c->saldo)), '0.00'),
            'proveedores' => $proveedores->all(),
            'proveedores_total' => $proveedores->reduce(fn ($a, $p) => Dinero::sumar($a, $p['deuda']), '0.00'),
            'proveedores_vencido' => $proveedores->reduce(fn ($a, $p) => Dinero::sumar($a, $p['vencido']), '0.00'),
        ];
    }

    /**
     * Márgenes de ventas y reparaciones del período; avisa cuántas operaciones quedaron sin
     * costo registrado. Mismo criterio que Costos::margenVenta / margenOrden, con consultas
     * agrupadas (una cantidad fija de consultas, sin importar cuántas operaciones haya).
     */
    public static function margenes(string $ini, string $fin): array
    {
        $acum = fn () => ['ingreso' => '0.00', 'costo' => '0.00', 'margen' => '0.00', 'cantidad' => 0, 'sin_costo' => 0];

        $ventas = DB::table('ventas')->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin]);
        $ids = (clone $ventas)->select('id');
        $total = Dinero::normalizar((string) ((clone $ventas)->sum('total') ?: '0'));
        $devuelto = Dinero::normalizar((string) (DB::table('venta_devoluciones')->whereIn('venta_id', $ids)->sum('importe') ?: '0'));
        $lineas = DB::table('venta_detalles')->whereIn('venta_id', $ids)->whereRaw('cantidad - cantidad_devuelta > 0')
            ->selectRaw('COALESCE(SUM(CASE WHEN costo_unitario IS NOT NULL THEN costo_unitario * (cantidad - cantidad_devuelta) ELSE 0 END), 0) AS costo')
            ->selectRaw('COUNT(DISTINCT CASE WHEN costo_unitario IS NULL THEN venta_id END) AS sin_costo')->first();
        $v = $acum();
        $v['cantidad'] = (clone $ventas)->count();
        $v['ingreso'] = Dinero::restar($total, $devuelto);
        $v['costo'] = Dinero::normalizar((string) $lineas->costo);
        $v['margen'] = Dinero::restar($v['ingreso'], $v['costo']);
        $v['sin_costo'] = (int) $lineas->sin_costo;

        $entregas = DB::table('orden_entregas')->whereBetween('fecha', [Indicadores::utc($ini), Indicadores::utc($fin)]);
        $ordenes = (clone $entregas)->select('orden_id');
        $rep = DB::table('orden_repuestos')->whereIn('orden_id', $ordenes)->where('estado', 'usado')->where('cantidad', '>', 0)
            ->selectRaw('COALESCE(SUM(CASE WHEN costo_unitario IS NOT NULL THEN costo_unitario * cantidad ELSE 0 END), 0) AS costo')
            ->selectRaw('COUNT(DISTINCT CASE WHEN costo_unitario IS NULL THEN orden_id END) AS sin_costo')->first();
        $otros = Dinero::normalizar((string) (DB::table('orden_costos')->whereIn('orden_id', $ordenes)->sum('importe') ?: '0'));
        $o = $acum();
        $o['cantidad'] = (clone $entregas)->count();
        $o['ingreso'] = Dinero::normalizar((string) ((clone $entregas)->sum('importe_final') ?: '0'));
        $o['costo'] = Dinero::sumar(Dinero::normalizar((string) $rep->costo), $otros);
        $o['margen'] = Dinero::restar($o['ingreso'], $o['costo']);
        $o['sin_costo'] = (int) $rep->sin_costo;

        return ['ventas' => $v, 'reparaciones' => $o];
    }

    /** Evolución mensual (últimos N meses hasta $hasta): resultado neto y flujo neto. */
    public static function evolucion(Carbon $hasta, int $meses = 12): array
    {
        $res = [];
        for ($i = $meses - 1; $i >= 0; $i--) {
            $m = $hasta->copy()->startOfMonth()->subMonths($i);
            $fin = $m->copy()->endOfMonth();
            $r = Contabilidad::resultado($m->format('Y-m-d'), $fin->format('Y-m-d'));
            [$ini, $finS] = Indicadores::limites($m, $fin);
            $f = self::flujo($ini, $finS);
            $res[] = ['clave' => $m->format('Y-m'), 'ingresos' => Dinero::sumar($r['ingresos_operativos'], $r['otros_ingresos']),
                'egresos' => Dinero::sumar($r['costos'], $r['gastos']), 'resultado' => $r['resultado_neto'], 'flujo' => $f['neto']];
        }

        return $res;
    }

    /** Períodos de la tarjeta «Flujo de efectivo» de Cuentas. */
    public const PERIODOS_FLUJO = ['mes' => 'Este mes', 'mes_anterior' => 'Mes pasado', 'anio' => 'Este año'];

    /**
     * Flujo del período contra el mismo tramo del período anterior (1–14 de diciembre contra 1–14 de noviembre; un mes
     * cerrado contra el mes previo completo). Variación en % sobre el valor absoluto del neto anterior (null sin neto
     * anterior).
     *
     * @return array{periodo: string, desde: string, hasta: string, actual: array<string, mixed>, anterior: array{desde: string, hasta: string, neto: string}, variacion: ?string}
     */
    public static function flujoComparado(string $periodo, CarbonInterface $hoy, ?array $filtro = null): array
    {
        $hoy = Carbon::instance($hoy)->startOfDay();
        [$desde, $hasta, $desdeAnt, $hastaAnt] = match ($periodo) {
            'mes_anterior' => [
                $hoy->copy()->startOfMonth()->subMonthNoOverflow(), $hoy->copy()->startOfMonth()->subDay(),
                $hoy->copy()->startOfMonth()->subMonthsNoOverflow(2), $hoy->copy()->startOfMonth()->subMonthNoOverflow()->subDay(),
            ],
            'anio' => [$hoy->copy()->startOfYear(), $hoy, $hoy->copy()->startOfYear()->subYear(), $hoy->copy()->subYearNoOverflow()],
            default => [$hoy->copy()->startOfMonth(), $hoy, $hoy->copy()->startOfMonth()->subMonthNoOverflow(), $hoy->copy()->subMonthNoOverflow()],
        };
        $actual = self::flujo(...[...Indicadores::limites($desde, $hasta), $filtro]);
        // En la tarjeta, una reversión anula su movimiento: ingresos y egresos salen del neto de cada tipo (un gasto
        // revertido no aparece como ingreso). El neto es el mismo que en Informes.
        $actual['entradas'] = collect($actual['por_tipo'])->filter(fn ($t) => Dinero::esPositivo($t['neto']))->reduce(fn ($a, $t) => Dinero::sumar($a, $t['neto']), '0.00');
        $actual['salidas'] = Dinero::restar($actual['entradas'], $actual['neto']);
        $anterior = self::flujo(...[...Indicadores::limites($desdeAnt, $hastaAnt), $filtro]);
        $base = ltrim($anterior['neto'], '-');
        $variacion = bccomp($base, '0', 2) === 0 ? null
            : bcdiv(bcmul(Dinero::restar($actual['neto'], $anterior['neto']), '100', 4), $base, 0);

        return [
            'periodo' => array_key_exists($periodo, self::PERIODOS_FLUJO) ? $periodo : 'mes',
            'desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d'),
            'actual' => $actual,
            'anterior' => ['desde' => $desdeAnt->format('Y-m-d'), 'hasta' => $hastaAnt->format('Y-m-d'), 'neto' => $anterior['neto']],
            'variacion' => $variacion,
        ];
    }

    /** Comparación con el período anterior de igual duración (resultado y flujo). */
    public static function comparacion(Carbon $desde, Carbon $hasta, ?array $filtro = null): array
    {
        [$d, $h] = Rendimiento::anterior($desde, $hasta);
        [$ini, $fin] = Indicadores::limites($d, $h);

        return ['desde' => $d->format('Y-m-d'), 'hasta' => $h->format('Y-m-d'),
            'resultado' => Contabilidad::resultado($d->format('Y-m-d'), $h->format('Y-m-d')), 'flujo' => self::flujo($ini, $fin, $filtro)];
    }
}
