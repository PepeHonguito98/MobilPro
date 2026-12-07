<?php

namespace App\Support\Finanzas;

use App\Models\MedioPago;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Indicadores económicos de un período (etapa 17A), con definiciones fijas y separadas:
 *
 * - Presupuestado: precio informado al recibir la orden (estimación: mínimo y máximo).
 * - Cotizado: total de las cotizaciones vigentes enviadas al cliente (sin borradores ni
 *   versiones reemplazadas, para no contar dos veces la misma orden).
 * - Aprobado: importe que el cliente autorizó en cotizaciones vigentes.
 * - Realizado: valor de los trabajos terminados y entregados (importe final de la entrega).
 * - Facturado: ventas confirmadas netas de devoluciones + trabajos entregados. Es lo que
 *   corresponde cobrar; NO es dinero cobrado.
 * - Cobrado: dinero que efectivamente entró a la caja por ventas, órdenes y cuentas.
 * - Devuelto: dinero que salió hacia clientes (devoluciones y reintegros).
 * - Revertido: correcciones de caja (reversiones) sobre cobros y devoluciones.
 * - Neto: cobrado − devuelto ± revertido.
 *
 * Un saldo a favor de un cliente no es un ingreso: entra a la caja solo si se registró como
 * cobro. Todo lee la base en uso (la demo, si la simulación está activa).
 */
final class Indicadores
{
    /**
     * @param  Carbon  $desde  día inicial (hora de Argentina)
     * @param  Carbon  $hasta  día final (hora de Argentina)
     * @param  ?int  $usuarioId  solo lo que registró ese usuario (ventas, cobros, entregas)
     */
    public static function periodo(Carbon $desde, Carbon $hasta, ?int $usuarioId = null): array
    {
        [$ini, $fin] = self::limites($desde, $hasta);
        [$iniUtc, $finUtc] = [self::utc($ini), self::utc($fin)];

        // Presupuestado: precio informado al recibir (fijo = desde; rango = desde–hasta; máximo = hasta).
        $ordenes = DB::table('ordenes_reparacion')->whereBetween('fecha_ingreso', [$ini, $fin])->whereNotNull('precio_modalidad')
            ->when($usuarioId, fn ($q) => $q->where('user_id', $usuarioId))
            ->get(['precio_modalidad', 'precio_desde', 'precio_hasta']);
        $presMin = '0.00';
        $presMax = '0.00';
        foreach ($ordenes as $o) {
            $min = $o->precio_modalidad === 'maximo' ? '0.00' : Dinero::normalizar((string) ($o->precio_desde ?? '0'));
            $max = $o->precio_modalidad === 'fijo' ? $min : Dinero::normalizar((string) ($o->precio_hasta ?? $o->precio_desde ?? '0'));
            $presMin = Dinero::sumar($presMin, $min);
            $presMax = Dinero::sumar($presMax, $max);
        }

        $cotizadas = DB::table('orden_cotizaciones')->whereIn('estado', ['enviada', 'pendiente', 'aprobada', 'rechazada'])
            ->whereDate('fecha', '>=', substr($ini, 0, 10))->whereDate('fecha', '<=', substr($fin, 0, 10))
            ->when($usuarioId, fn ($q) => $q->where('user_id', $usuarioId));
        $aprobadas = DB::table('orden_autorizaciones')->join('orden_cotizaciones', 'orden_cotizaciones.id', '=', 'orden_autorizaciones.cotizacion_id')
            ->where('orden_autorizaciones.decision', 'aprobada')->where('orden_cotizaciones.estado', 'aprobada')
            ->whereBetween('orden_autorizaciones.fecha', [$ini, $fin])
            ->when($usuarioId, fn ($q) => $q->where('orden_autorizaciones.user_id', $usuarioId));

        $ventas = DB::table('ventas')->where('estado', '!=', 'anulada')->whereBetween('fecha', [$ini, $fin])
            ->when($usuarioId, fn ($q) => $q->where('user_id', $usuarioId));
        $ventasTotal = self::suma((clone $ventas), 'total');
        $devVentas = self::suma(DB::table('venta_devoluciones')->join('ventas', 'ventas.id', '=', 'venta_devoluciones.venta_id')
            ->where('ventas.estado', '!=', 'anulada')->whereBetween('venta_devoluciones.created_at', [$iniUtc, $finUtc])
            ->when($usuarioId, fn ($q) => $q->where('venta_devoluciones.user_id', $usuarioId)), 'venta_devoluciones.importe');
        $ventasNetas = Dinero::restar($ventasTotal, $devVentas);

        // Las entregas guardan la fecha en UTC (now()).
        $entregas = DB::table('orden_entregas')->whereBetween('fecha', [$iniUtc, $finUtc])
            ->when($usuarioId, fn ($q) => $q->where('entregado_por', $usuarioId));
        $realizado = self::suma((clone $entregas), 'importe_final');

        $caja = self::caja($ini, $fin, $usuarioId);

        return [
            'presupuestado' => ['minimo' => $presMin, 'maximo' => $presMax, 'ordenes' => $ordenes->count()],
            'cotizado' => ['total' => self::suma((clone $cotizadas), 'total'), 'cantidad' => (clone $cotizadas)->count()],
            'aprobado' => ['total' => self::suma((clone $aprobadas), 'orden_autorizaciones.importe_autorizado'), 'cantidad' => (clone $aprobadas)->count()],
            'realizado' => ['total' => $realizado, 'cantidad' => (clone $entregas)->count()],
            'facturado' => ['total' => Dinero::sumar($ventasNetas, $realizado), 'ventas' => $ventasNetas, 'ventas_brutas' => $ventasTotal,
                'devoluciones_ventas' => $devVentas, 'ordenes' => $realizado, 'cantidad_ventas' => (clone $ventas)->count()],
        ] + $caja;
    }

    /**
     * Dinero del período según el libro de caja.
     *
     * @return array{cobrado: string, devuelto: string, revertido: string, neto: string, por_medio: list<array{medio: string, nombre: string, neto: string}>, sin_medio: int}
     */
    public static function caja(string $ini, string $fin, ?int $usuarioId = null): array
    {
        $tipos = array_merge(Caja::COBROS, Caja::DEVOLUCIONES);
        $filas = DB::table('caja_movimientos as c')
            ->leftJoin('caja_movimientos as o', 'o.id', '=', 'c.revierte_id')
            ->whereBetween('c.fecha', [$ini, $fin])
            ->where(fn ($q) => $q->whereIn('c.tipo', $tipos)->orWhere(fn ($r) => $r->where('c.tipo', 'reversion')->whereIn('o.tipo', $tipos)))
            ->when($usuarioId, fn ($q) => $q->where('c.user_id', $usuarioId))
            ->get(['c.tipo', 'c.sentido', 'c.importe', 'c.medio']);

        $cobrado = $devuelto = $revertido = '0.00';
        $porMedio = [];
        $sinMedio = 0;
        foreach ($filas as $f) {
            $importe = Dinero::normalizar((string) $f->importe);
            $efecto = $f->sentido > 0 ? $importe : Dinero::negar($importe);
            match (true) {
                in_array($f->tipo, Caja::COBROS, true) => $cobrado = Dinero::sumar($cobrado, $importe),
                in_array($f->tipo, Caja::DEVOLUCIONES, true) => $devuelto = Dinero::sumar($devuelto, $importe),
                default => $revertido = Dinero::sumar($revertido, $efecto), // + si se revirtió una devolución, − si un cobro
            };
            $clave = $f->medio ?? '';
            $porMedio[$clave] = Dinero::sumar($porMedio[$clave] ?? '0.00', $efecto);
            $sinMedio += $f->medio === null ? 1 : 0;
        }
        $neto = Dinero::sumar(Dinero::restar($cobrado, $devuelto), $revertido);

        return [
            'cobrado' => $cobrado,
            'devuelto' => $devuelto,
            'revertido' => $revertido,
            'neto' => $neto,
            'por_medio' => collect($porMedio)->map(fn ($v, $m) => ['medio' => (string) $m, 'nombre' => MedioPago::nombre($m === '' ? null : (string) $m), 'neto' => $v])
                ->sortByDesc(fn ($x) => (float) $x['neto'])->values()->all(),
            'sin_medio' => $sinMedio,
        ];
    }

    /** @return array{0: string, 1: string} límites del período en hora de Argentina */
    public static function limites(Carbon $desde, Carbon $hasta): array
    {
        return [$desde->copy()->startOfDay()->format('Y-m-d H:i:s'), $hasta->copy()->endOfDay()->format('Y-m-d H:i:s')];
    }

    /** Hora de Argentina → UTC (created_at y las fechas guardadas con now()). */
    public static function utc(string $local): string
    {
        return Carbon::parse($local, CuentaCorriente::ZONA)->utc()->format('Y-m-d H:i:s');
    }

    private static function suma($query, string $columna): string
    {
        return Dinero::normalizar((string) ($query->sum($columna) ?: '0'));
    }
}
