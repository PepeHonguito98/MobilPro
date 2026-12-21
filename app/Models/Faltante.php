<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Artículo que falta pedir al proveedor (App\Support\Inventario\Faltantes). No mueve stock ni dinero. */
class Faltante extends Model
{
    protected $table = 'faltantes';

    public const ESTADOS = ['pendiente' => 'Para pedir', 'pedido' => 'Pedido', 'recibido' => 'Recibido', 'descartado' => 'Descartado'];

    public const ABIERTOS = ['pendiente', 'pedido'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cantidad' => 'integer', 'pedido_at' => 'datetime', 'cerrado_at' => 'datetime'];
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Renglón del pedido de cliente para el que se compra (lista de compras). */
    public function pedidoItem(): BelongsTo
    {
        return $this->belongsTo(PedidoItem::class, 'pedido_item_id');
    }
}
