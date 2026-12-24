<?php

namespace App\Ai\Tools\Clini;

use App\Models\RecuentoStock;
use App\Models\RecuentoStockItem;
use App\Support\Inventario\Recuentos;
use App\Support\Inventario\Stock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Recuentos de stock: el avance del abierto, los artículos con diferencia y los últimos cerrados. */
class ConsultarRecuentos extends Herramienta
{
    private const DIFERENCIAS = 40;

    protected function capacidad(): string
    {
        return 'inventario.contar';
    }

    public function description(): Stringable|string
    {
        return 'Muestra los recuentos de stock: el que está abierto con su avance (contados, sin contar) y los artículos donde lo contado '
            .'no coincide con el sistema, y los últimos recuentos cerrados.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function ejecutar(array $datos): string
    {
        if (! Recuentos::disponible()) {
            return 'Esta base todavía no tiene recuentos de stock.';
        }
        $lineas = [];
        foreach (Recuentos::abiertos() as $r) {
            $res = Recuentos::resumen($r);
            $lineas[] = 'Recuento de '.Recuentos::nombre($r->categoria).' abierto desde el '.$r->created_at?->format('d/m/Y')
                .": {$res['contados']} de {$res['total']} contados, {$res['pendientes']} sin contar, {$res['con_diferencia']} con diferencia.";
            $difs = $r->items()->with('articulo')->where('diferencia', '<>', 0)->orderByRaw('ABS(diferencia) DESC')->limit(self::DIFERENCIAS)->get();
            foreach ($difs as $i) {
                /** @var RecuentoStockItem $i */
                $lineas[] = '- '.($i->articulo ? Stock::nombre($i->articulo) : 'Artículo')." (id {$i->articulo_inventario_id}): sistema {$i->stock_sistema}, contado {$i->cantidad_contada}"
                    .' ('.($i->diferencia > 0 ? '+' : '')."{$i->diferencia})";
            }
        }
        if ($lineas === []) {
            $lineas[] = 'No hay ningún recuento abierto.';
        }
        $cerrados = RecuentoStock::query()->where('estado', 'cerrado')->withCount(['items', 'items as con_diferencia' => fn ($q) => $q->where('diferencia', '<>', 0)])
            ->orderByDesc('cerrado_at')->limit(5)->get();
        if ($cerrados->isNotEmpty()) {
            $lineas[] = 'Últimos cerrados:';
            foreach ($cerrados as $r) {
                $lineas[] = '- '.Recuentos::nombre($r->categoria).' · cerrado el '.$r->cerrado_at?->format('d/m/Y')." · {$r->items_count} contados, {$r->con_diferencia} con diferencia";
            }
        }

        return implode("\n", $lineas);
    }
}
