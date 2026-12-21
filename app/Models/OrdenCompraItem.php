<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Renglón de una orden de compra: la foto del faltante en esa lista y lo que pasó con él. */
class OrdenCompraItem extends Model
{
    protected $table = 'orden_compra_items';

    public const RESULTADOS = ['pendiente' => 'Por comprar', 'comprado' => 'Comprado', 'no_comprado' => 'No comprado'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cantidad_pedida' => 'integer', 'cantidad' => 'integer'];
    }

    public function ordenCompra(): BelongsTo
    {
        return $this->belongsTo(OrdenCompra::class, 'orden_compra_id');
    }

    public function faltante(): BelongsTo
    {
        return $this->belongsTo(Faltante::class, 'faltante_id');
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    /** Renglón del pedido de cliente para el que se compra (lista de compras). */
    public function pedidoItem(): BelongsTo
    {
        return $this->belongsTo(PedidoItem::class, 'pedido_item_id');
    }
}
