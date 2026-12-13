<?php

namespace App\Support\Finanzas;

use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;

/**
 * Cuentas por pagar (plan maestro económico, etapa 2): compras abiertas y su antigüedad por vencimiento.
 * No hay imputación de pagos a facturas concretas: los pagos y créditos se aplican a las compras más
 * antiguas primero (criterio ya usado para «vencido» en la cuenta del proveedor). Es una estimación de
 * gestión, no un saldo editable.
 */
final class CuentasPorPagar
{
    public const TRAMOS = ['vencido' => 'Vencido', 'semana' => 'Vence en 7 días', 'mes' => 'Vence en 8 a 30 días', 'despues' => 'Vence en más de 30 días', 'sin' => 'Sin vencimiento'];

    /**
     * @return array{tramos: array<string, string>, documentos: list<array<string, mixed>>, total: string}
     */
    public static function resumen(): array
    {
        $hoy = now(CuentaCorriente::ZONA)->startOfDay();
        $nombres = Proveedor::query()->pluck('nombre', 'id');
        $movs = ProveedorMovimiento::query()->orderBy('fecha')->orderBy('id')->get(['id', 'proveedor_id', 'tipo', 'importe', 'efecto', 'vencimiento', 'revierte_id', 'comprobante_tipo', 'comprobante_numero', 'descripcion', 'fecha'])->groupBy('proveedor_id');
        $tramos = array_fill_keys(array_keys(self::TRAMOS), '0.00');
        $docs = [];
        $total = '0.00';
        foreach ($movs as $proveedorId => $filas) {
            $revertidos = $filas->whereNotNull('revierte_id')->pluck('revierte_id')->flip();
            $vigentes = $filas->reject(fn ($m) => $m->tipo === 'reversion' || isset($revertidos[$m->id]));
            $disponible = '0.00';
            foreach ($vigentes->where('efecto', -1) as $m) {
                $disponible = Dinero::sumar($disponible, Dinero::normalizar((string) $m->getRawOriginal('importe')));
            }
            foreach ($vigentes->where('efecto', 1) as $c) {
                $imp = Dinero::normalizar((string) $c->getRawOriginal('importe'));
                $cubre = Dinero::comparar($disponible, $imp) >= 0 ? $imp : $disponible;
                $disponible = Dinero::restar($disponible, $cubre);
                $resta = Dinero::restar($imp, $cubre);
                if (! Dinero::esPositivo($resta)) {
                    continue;
                }
                $dias = $c->vencimiento === null ? null : (int) $hoy->diffInDays($c->vencimiento->startOfDay(), false);
                $tramo = $dias === null ? 'sin' : ($dias < 0 ? 'vencido' : ($dias <= 7 ? 'semana' : ($dias <= 30 ? 'mes' : 'despues')));
                $tramos[$tramo] = Dinero::sumar($tramos[$tramo], $resta);
                $total = Dinero::sumar($total, $resta);
                $docs[] = ['id' => $c->id, 'proveedor_id' => (int) $proveedorId, 'proveedor' => $nombres[$proveedorId] ?? '—', 'fecha' => $c->fecha->format('d/m/Y'),
                    'comprobante' => trim(($c->comprobante_tipo ? (ProveedorMovimiento::COMPROBANTES[$c->comprobante_tipo] ?? $c->comprobante_tipo) : '').' '.($c->comprobante_numero ?? '')) ?: $c->descripcion,
                    'vencimiento' => $c->vencimiento?->format('d/m/Y'), 'dias' => $dias, 'tramo' => $tramo, 'pendiente' => $resta, 'importe' => $imp];
            }
        }
        usort($docs, fn ($a, $b) => [$a['dias'] ?? PHP_INT_MAX, $a['id']] <=> [$b['dias'] ?? PHP_INT_MAX, $b['id']]);

        return ['tramos' => $tramos, 'documentos' => $docs, 'total' => $total];
    }
}
