<?php

namespace App\Ai\Tools\Clini;

use App\Models\Venta;
use App\Models\VentaDetalle;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Stringable;

/** Totales de ventas de un período (sin anuladas) y los productos más vendidos. Sin el historial completo, solo hoy. */
class ResumenVentas extends Herramienta
{
    protected function capacidad(): string
    {
        return 'ventas.ver';
    }

    public function description(): Stringable|string
    {
        return 'Resume las ventas de mostrador de un período: cantidad, total, ticket promedio, total por día y los productos más vendidos. '
            .'No incluye las anuladas. Sin fechas, resume el día de hoy.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'desde' => $schema->string()->description('Fecha inicial, AAAA-MM-DD.'),
            'hasta' => $schema->string()->description('Fecha final, AAAA-MM-DD.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
        $desde = self::fecha($datos['desde'] ?? null) ?? $hoy;
        $hasta = self::fecha($datos['hasta'] ?? null) ?? max($desde, $hoy);
        $aviso = '';
        if (! $this->usuario->can('ventas.historial') && ($desde !== $hoy || $hasta !== $hoy)) {
            [$desde, $hasta, $aviso] = [$hoy, $hoy, "\n({$this->usuario->name} solo puede ver las ventas de hoy.)"];
        }
        $inicio = Carbon::parse($desde.' 00:00:00', CuentaCorriente::ZONA)->utc();
        $fin = Carbon::parse($hasta.' 23:59:59', CuentaCorriente::ZONA)->utc();
        $ventas = Venta::query()->where('estado', '!=', 'anulada')->whereBetween('fecha', [$inicio, $fin])->get(['id', 'fecha', 'total', 'estado']);
        if ($ventas->isEmpty()) {
            return "No hay ventas entre el {$desde} y el {$hasta}.{$aviso}";
        }
        $total = $ventas->reduce(fn (string $t, Venta $v) => Dinero::sumar($t, (string) $v->getRawOriginal('total')), '0');
        $pesos = fn (string $v) => '$'.number_format((float) $v, 0, ',', '.');
        $porDia = $ventas->groupBy(fn (Venta $v) => $v->fecha->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m'))
            ->map(fn ($vs, $dia) => "- {$dia}: {$vs->count()} ventas, ".$pesos($vs->reduce(fn (string $t, Venta $v) => Dinero::sumar($t, (string) $v->getRawOriginal('total')), '0')));
        $productos = VentaDetalle::query()->whereIn('venta_id', $ventas->pluck('id'))
            ->selectRaw('descripcion, SUM(cantidad - cantidad_devuelta) AS unidades, SUM(subtotal) AS importe')
            ->groupBy('descripcion')->orderByDesc('unidades')->limit(15)->get()
            ->map(fn ($d) => "- {$d->descripcion}: {$d->unidades} u., ".$pesos((string) $d->importe));
        $pendientes = $ventas->where('estado', 'pendiente')->count();

        return "Ventas del {$desde} al {$hasta}: {$ventas->count()}, total ".$pesos($total).', promedio '.$pesos(bcdiv($total, (string) $ventas->count(), 2))
            .($pendientes > 0 ? " ({$pendientes} con pago pendiente)" : '')
            ."\nPor día:\n".$porDia->implode("\n")."\nMás vendidos:\n".$productos->implode("\n").$aviso;
    }
}
