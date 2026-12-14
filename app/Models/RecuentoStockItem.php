<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un artículo contado en un recuento: stock del sistema, cantidad contada y diferencia (ajustada en el stock). */
class RecuentoStockItem extends Model
{
    protected $table = 'recuento_stock_items';

    protected $fillable = ['recuento_id', 'articulo_inventario_id', 'stock_sistema', 'cantidad_contada', 'diferencia', 'origen', 'venta_id', 'movimiento_id', 'contado_por'];

    protected function casts(): array
    {
        return ['stock_sistema' => 'integer', 'cantidad_contada' => 'integer', 'diferencia' => 'integer'];
    }

    public function recuento(): BelongsTo
    {
        return $this->belongsTo(RecuentoStock::class, 'recuento_id');
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'contado_por');
    }
}
