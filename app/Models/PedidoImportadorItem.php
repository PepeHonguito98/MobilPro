<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Renglón de un pedido a un importador: pendiente = cantidad − recibida − cancelada. */
class PedidoImportadorItem extends Model
{
    protected $table = 'pedido_importador_items';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cantidad' => 'integer', 'recibida' => 'integer', 'cancelada' => 'integer', 'en_camino' => 'integer', 'costo' => 'decimal:2'];
    }

    public function pendiente(): int
    {
        return max(0, $this->cantidad - $this->recibida - $this->cancelada);
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(PedidoImportador::class, 'pedido_id');
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }
}
