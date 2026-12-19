<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Artículo de un pedido: cantidad, precio pactado y cuántas unidades del stock ya están apartadas para él. */
class PedidoItem extends Model
{
    protected $fillable = ['articulo_inventario_id', 'proveedor_id', 'descripcion', 'cantidad', 'precio', 'reservado', 'compra_id'];

    protected function casts(): array
    {
        return ['cantidad' => 'integer', 'reservado' => 'integer'];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }
}
