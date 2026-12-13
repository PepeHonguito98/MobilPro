<?php

namespace App\Support\Impuestos;

use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa3A;
use Illuminate\Support\Facades\DB;

/**
 * Libro de impuestos de gestión (plan maestro económico, etapa 3B): lo discriminado en cada
 * comprobante (neto, impuesto y total por alícuota), separado en ventas y compras/gastos, sin
 * anulados ni revertidos. Es información de gestión armada con las alícuotas que se eligieron a
 * mano: NO es una declaración ni un libro fiscal, ni decide qué impuesto corresponde. Los
 * comprobantes sin discriminar se informan aparte, por cantidad e importe.
 */
final class LibroImpuestos
{
    /**
     * @return array{disponible: bool, ventas: array<string, mixed>, compras: array<string, mixed>}
     */
    public static function resumen(string $desde, string $hasta): array
    {
        if (! Etapa3A::migrada()) {
            return ['disponible' => false, 'ventas' => self::vacio(), 'compras' => self::vacio()];
        }
        $d = $desde.' 00:00:00';
        $h = $hasta.' 23:59:59';

        $ventas = self::base()->join('ventas as v', fn ($j) => $j->on('v.id', '=', 'cd.origen_id')->where('cd.origen_type', 'venta'))
            ->where('v.estado', '!=', 'anulada')->whereBetween('v.fecha', [$d, $h]);
        $gastos = self::base()->join('gastos as g', fn ($j) => $j->on('g.id', '=', 'cd.origen_id')->where('cd.origen_type', 'gasto'))
            ->whereNull('g.anulado_at')->whereBetween('g.fecha', [$d, $h]);
        $compras = self::base()->join('proveedor_movimientos as p', fn ($j) => $j->on('p.id', '=', 'cd.origen_id')->where('cd.origen_type', 'proveedor_movimiento'))
            ->where('p.tipo', 'compra')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('proveedor_movimientos as r')->whereColumn('r.revierte_id', 'p.id'))
            ->whereBetween('p.fecha', [$d, $h]);

        return [
            'disponible' => true,
            'ventas' => self::armar($ventas, $d, $h, 'ventas', 'v', "estado != 'anulada'"),
            'compras' => self::fusionar(self::armar($gastos, $d, $h, 'gastos', 'g', 'anulado_at IS NULL'), self::armar($compras, $d, $h, 'proveedor_movimientos', 'p', "tipo = 'compra' AND NOT EXISTS (SELECT 1 FROM proveedor_movimientos r WHERE r.revierte_id = proveedor_movimientos.id)")),
        ];
    }

    private static function base()
    {
        return DB::table('comprobante_desgloses as cd')->join('alicuotas as a', 'a.id', '=', 'cd.alicuota_id');
    }

    /** @return array{alicuotas: list<array{nombre: string, tasa: string, neto: string, impuesto: string, total: string, comprobantes: int}>, neto: string, impuesto: string, total: string, comprobantes: int, sin_discriminar: array{cantidad: int, importe: string}} */
    private static function vacio(): array
    {
        return ['alicuotas' => [], 'neto' => '0.00', 'impuesto' => '0.00', 'total' => '0.00', 'comprobantes' => 0, 'sin_discriminar' => ['cantidad' => 0, 'importe' => '0.00']];
    }

    private static function armar($consulta, string $d, string $h, string $tabla, string $alias, string $vigente): array
    {
        $r = self::vacio();
        foreach ($consulta->selectRaw('a.nombre, cd.tasa, SUM(cd.neto) AS neto, SUM(cd.impuesto) AS impuesto, SUM(cd.total) AS total, COUNT(DISTINCT cd.origen_id) AS n')->groupBy('a.nombre', 'cd.tasa')->orderBy('cd.tasa')->get() as $f) {
            $linea = ['nombre' => $f->nombre, 'tasa' => Dinero::normalizar((string) $f->tasa), 'neto' => Dinero::normalizar((string) $f->neto), 'impuesto' => Dinero::normalizar((string) $f->impuesto),
                'total' => Dinero::normalizar((string) $f->total), 'comprobantes' => (int) $f->n];
            $r['alicuotas'][] = $linea;
            foreach (['neto', 'impuesto', 'total'] as $k) {
                $r[$k] = Dinero::sumar($r[$k], $linea[$k]);
            }
            $r['comprobantes'] += $linea['comprobantes'];
        }
        $tipo = ['ventas' => 'venta', 'gastos' => 'gasto', 'proveedor_movimientos' => 'proveedor_movimiento'][$tabla];
        $col = $tabla === 'ventas' ? 'total' : 'importe';
        $sin = DB::table($tabla)->whereRaw($vigente)->whereBetween('fecha', [$d, $h])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('comprobante_desgloses as x')->whereColumn('x.origen_id', "{$tabla}.id")->where('x.origen_type', $tipo));
        if ($tabla === 'proveedor_movimientos') {
            $sin->where('efecto', 1);
        }
        $r['sin_discriminar'] = ['cantidad' => (clone $sin)->count(), 'importe' => Dinero::normalizar((string) ((clone $sin)->sum($col) ?: '0'))];

        return $r;
    }

    private static function fusionar(array $a, array $b): array
    {
        $por = [];
        foreach (array_merge($a['alicuotas'], $b['alicuotas']) as $l) {
            $k = $l['nombre'].'|'.$l['tasa'];
            if (! isset($por[$k])) {
                $por[$k] = $l;

                continue;
            }
            foreach (['neto', 'impuesto', 'total'] as $c) {
                $por[$k][$c] = Dinero::sumar($por[$k][$c], $l[$c]);
            }
            $por[$k]['comprobantes'] += $l['comprobantes'];
        }
        $r = self::vacio();
        $r['alicuotas'] = array_values($por);
        foreach ($r['alicuotas'] as $l) {
            foreach (['neto', 'impuesto', 'total'] as $c) {
                $r[$c] = Dinero::sumar($r[$c], $l[$c]);
            }
            $r['comprobantes'] += $l['comprobantes'];
        }
        $r['sin_discriminar'] = ['cantidad' => $a['sin_discriminar']['cantidad'] + $b['sin_discriminar']['cantidad'], 'importe' => Dinero::sumar($a['sin_discriminar']['importe'], $b['sin_discriminar']['importe'])];

        return $r;
    }
}
