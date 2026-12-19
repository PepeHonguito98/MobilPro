<?php

namespace App\Observers;

use App\Models\ArticuloInventario;
use App\Models\InventarioMovimiento;
use App\Support\Inventario\Stock;
use Illuminate\Database\Eloquent\Model;

/**
 * Registra en inventario_movimientos los cambios de stock hechos con Eloquent fuera de
 * App\Support\Inventario\Stock (los formularios de Módulos y Equipos, comandos…).
 * Stock actualiza con consultas directas y registra su propio movimiento, así que no
 * pasa por acá y nunca se registra dos veces.
 */
class RegistroStockManual
{
    public function created(Model $item): void
    {
        if ($item->stock !== null && (int) $item->stock !== 0) {
            $this->registrar($item, null, (int) $item->stock);
        }
    }

    public function updated(Model $item): void
    {
        if (! $item->wasChanged('stock')) {
            return;
        }
        $antes = $item->getOriginal('stock');
        $despues = $item->stock;
        if ($despues === null || (int) $antes === (int) $despues && $antes !== null) {
            return; // vaciar el stock de un equipo ("sin cargar") no es un movimiento
        }
        $this->registrar($item, $antes === null ? null : (int) $antes, (int) $despues);
    }

    private function registrar(Model $item, ?int $antes, int $despues): void
    {
        $cantidad = $despues - (int) $antes;
        if ($cantidad === 0) {
            return;
        }
        $movimiento = InventarioMovimiento::create([
            'inventariable_type' => $item->getMorphClass(),
            'inventariable_id' => $item->getKey(),
            'tipo' => 'ajuste_manual',
            'cantidad' => $cantidad,
            'stock_anterior' => $antes,
            'stock_posterior' => $despues,
            'user_id' => auth()->id(),
            'observaciones' => $antes === null ? 'Carga inicial de stock' : 'Cambio desde el formulario',
        ]);
        // Stock por proveedor: el cambio también se reparte entre los renglones del artículo.
        if ($item instanceof ArticuloInventario) {
            Stock::repartirManual($item, (int) $antes, $cantidad, $movimiento);
        }
    }
}
