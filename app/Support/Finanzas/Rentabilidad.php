<?php

namespace App\Support\Finanzas;

use App\Support\Clientes\Dinero;
use Illuminate\Support\Facades\DB;

/**
 * Rentabilidad (plan maestro económico, etapa 6), solo lectura: margen de las reparaciones entregadas por
 * orden, técnico y cliente, y de las ventas por cliente. Mismo criterio que {@see Informes::margenes}:
 * ingreso menos los repuestos usados (por su precio de venta, Costos::deRepuesto) y los costos de la orden. Lo que no tiene costo registrado se
 * informa y no se estima. No incluye gastos generales ni costo laboral: son del resultado de gestión.
 */
final class Rentabilidad
{
    /**
     * @return array{ordenes: list<array<string, mixed>>, tecnicos: list<array<string, mixed>>, clientes: list<array<string, mixed>>, sin_costo: int}
     */
    public static function resumen(string $ini, string $fin, int $limite = 15): array
    {
        $entregas = DB::table('orden_entregas as e')->join('ordenes_reparacion as o', 'o.id', '=', 'e.orden_id')
            ->whereBetween('e.fecha', [Indicadores::utc($ini), Indicadores::utc($fin)])
            ->get(['e.orden_id', 'e.importe_final', 'o.numero', 'o.cliente_id', DB::raw('COALESCE(o.reparacion_tecnico_id, o.tecnico_id) as tecnico_id')]);
        $ids = $entregas->pluck('orden_id')->all();
        $repuestos = DB::table('orden_repuestos')->whereIn('orden_id', $ids)->where('estado', 'usado')->where('cantidad', '>', 0)
            ->selectRaw('orden_id, SUM(COALESCE('.Costos::SQL_REPUESTO.', 0) * cantidad) AS costo, SUM(CASE WHEN '.Costos::SQL_REPUESTO.' IS NULL THEN 1 ELSE 0 END) AS sin')
            ->groupBy('orden_id')->get()->keyBy('orden_id');
        $otros = DB::table('orden_costos')->whereIn('orden_id', $ids)->selectRaw('orden_id, SUM(importe) AS costo')->groupBy('orden_id')->pluck('costo', 'orden_id');
        $clientes = DB::table('clientes')->pluck('nombre', 'id');
        $tecnicos = DB::table('users')->pluck('name', 'id');

        $ordenes = [];
        $porTecnico = [];
        $porCliente = [];
        $sinCosto = 0;
        foreach ($entregas as $e) {
            $ingreso = Dinero::normalizar((string) $e->importe_final);
            $costo = Dinero::sumar(Dinero::normalizar((string) ($repuestos[$e->orden_id]->costo ?? '0')), Dinero::normalizar((string) ($otros[$e->orden_id] ?? '0')));
            $margen = Dinero::restar($ingreso, $costo);
            $sin = (int) ($repuestos[$e->orden_id]->sin ?? 0) > 0;
            $sinCosto += $sin ? 1 : 0;
            $ordenes[] = ['orden_id' => (int) $e->orden_id, 'numero' => $e->numero, 'cliente' => $clientes[$e->cliente_id] ?? '—', 'ingreso' => $ingreso, 'costo' => $costo, 'margen' => $margen, 'sin_costo' => $sin];
            $acumular = function (array &$grupo, ?int $id, string $nombre) use ($ingreso, $costo, $margen): void {
                $k = $id ?? 0;
                $grupo[$k] ??= ['id' => $id, 'nombre' => $nombre, 'ingreso' => '0.00', 'costo' => '0.00', 'margen' => '0.00', 'cantidad' => 0];
                $grupo[$k]['ingreso'] = Dinero::sumar($grupo[$k]['ingreso'], $ingreso);
                $grupo[$k]['costo'] = Dinero::sumar($grupo[$k]['costo'], $costo);
                $grupo[$k]['margen'] = Dinero::sumar($grupo[$k]['margen'], $margen);
                $grupo[$k]['cantidad']++;
            };
            $acumular($porTecnico, $e->tecnico_id === null ? null : (int) $e->tecnico_id, $tecnicos[$e->tecnico_id] ?? 'Sin técnico');
            $acumular($porCliente, $e->cliente_id === null ? null : (int) $e->cliente_id, $clientes[$e->cliente_id] ?? '—');
        }
        $orden = fn (array $filas) => collect($filas)->sortByDesc(fn ($f) => (float) $f['margen'])->values();

        return [
            'ordenes' => $orden($ordenes)->take($limite)->all(),
            'tecnicos' => $orden($porTecnico)->all(),
            'clientes' => $orden($porCliente)->take($limite)->all(),
            'sin_costo' => $sinCosto,
        ];
    }

    /**
     * Margen de las ventas por quien las registró, con el criterio de {@see Informes::margenes}: total menos lo devuelto,
     * menos el costo unitario de las líneas que siguen vendidas. Las ventas con alguna línea sin costo se informan.
     *
     * @return array{vendedores: list<array{id: int, nombre: string, ingreso: string, costo: string, margen: string, cantidad: int}>, sin_costo: int}
     */
    public static function ventasPorVendedor(string $ini, string $fin): array
    {
        $ventas = DB::table('ventas')->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin])->whereNotNull('user_id');
        $ids = (clone $ventas)->select('id');
        $totales = (clone $ventas)->selectRaw('user_id, COUNT(*) AS n, SUM(total) AS total')->groupBy('user_id')->get()->keyBy('user_id');
        $devuelto = DB::table('venta_devoluciones as d')->join('ventas as v', 'v.id', '=', 'd.venta_id')->whereIn('d.venta_id', $ids)
            ->selectRaw('v.user_id, SUM(d.importe) AS total')->groupBy('v.user_id')->pluck('total', 'user_id');
        $lineas = DB::table('venta_detalles as l')->join('ventas as v', 'v.id', '=', 'l.venta_id')->whereIn('l.venta_id', $ids)
            ->whereRaw('l.cantidad - l.cantidad_devuelta > 0')
            ->selectRaw('v.user_id, COALESCE(SUM(CASE WHEN l.costo_unitario IS NOT NULL THEN l.costo_unitario * (l.cantidad - l.cantidad_devuelta) ELSE 0 END), 0) AS costo')
            ->selectRaw('COUNT(DISTINCT CASE WHEN l.costo_unitario IS NULL THEN l.venta_id END) AS sin_costo')
            ->groupBy('v.user_id')->get()->keyBy('user_id');
        $nombres = DB::table('users')->whereIn('id', $totales->keys()->all())->pluck('name', 'id');

        $filas = $totales->map(function ($t, $id) use ($devuelto, $lineas, $nombres) {
            $ingreso = Dinero::restar(Dinero::normalizar((string) $t->total), Dinero::normalizar((string) ($devuelto[$id] ?? '0')));
            $costo = Dinero::normalizar((string) ($lineas[$id]->costo ?? '0'));

            return ['id' => (int) $id, 'nombre' => $nombres[$id] ?? "Usuario #{$id}", 'ingreso' => $ingreso, 'costo' => $costo,
                'margen' => Dinero::restar($ingreso, $costo), 'cantidad' => (int) $t->n];
        })->sortByDesc(fn ($f) => (float) $f['margen'])->values()->all();

        return ['vendedores' => $filas, 'sin_costo' => (int) $lineas->sum('sin_costo')];
    }

    /**
     * Panel de situación económica: lo que el negocio tiene, debe y gana, con las alertas de control.
     *
     * @return array<string, mixed>
     */
    public static function panel(string $desde, string $hasta): array
    {
        $deudas = Informes::deudas();
        $r = Contabilidad::resultado($desde, $hasta);
        $flujo = Balances::flujoProyectado();
        $alertas = [];
        foreach (Invariantes::revisar() as $c) {
            if ($c['estado'] === 'error') {
                $alertas[] = "Control «{$c['titulo']}»: {$c['detalle']}";
            }
        }
        if (Contabilidad::fechaInicio() === null) {
            $alertas[] = 'La contabilidad todavía no tiene fecha de inicio (Puesta en marcha).';
        }
        if (($n = Contabilidad::pendientesDeSincronizar()) > 0) {
            $alertas[] = "{$n} operación(es) sin asentar en la contabilidad.";
        }
        if (Dinero::esPositivo($deudas['proveedores_vencido'])) {
            $alertas[] = 'Hay deuda vencida con proveedores: '.Dinero::formatear($deudas['proveedores_vencido']).'.';
        }
        if (($n = GastosRecurrentes::pendientes()->count()) > 0) {
            $alertas[] = "{$n} gasto(s) recurrente(s) para registrar.";
        }
        $ingresos = Dinero::sumar($r['ingresos_operativos'], $r['otros_ingresos']);

        return [
            'desde' => $desde, 'hasta' => $hasta, 'dinero' => $flujo['saldo_actual'], 'por_cobrar' => $deudas['clientes_deben'], 'por_pagar' => $deudas['proveedores_total'],
            'vencido' => $deudas['proveedores_vencido'], 'ingresos' => $ingresos, 'resultado' => $r['resultado_neto'], 'resultado_bruto' => $r['resultado_bruto'],
            'margen_bruto_pct' => Dinero::esPositivo($r['ingresos_operativos']) ? number_format((float) $r['resultado_bruto'] * 100 / (float) $r['ingresos_operativos'], 1, ',', '.') : null,
            'flujo' => $flujo['horizontes'], 'alertas' => $alertas,
        ];
    }
}
