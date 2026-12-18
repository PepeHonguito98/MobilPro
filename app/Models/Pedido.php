<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pedido de un cliente: algo que no hay en stock, con seña opcional. La venta se crea al entregarlo.
 * Ver App\Support\Ventas\Pedidos.
 */
class Pedido extends Model
{
    public const ESTADOS = ['abierto' => 'Abierto', 'entregado' => 'Entregado', 'cancelado' => 'Cancelado'];

    protected $fillable = ['numero', 'cliente_id', 'estado', 'fecha', 'observaciones', 'venta_id', 'user_id', 'cerrado_por', 'cerrado_at', 'motivo_cancelacion'];

    protected function casts(): array
    {
        return ['fecha' => 'datetime', 'cerrado_at' => 'datetime'];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PedidoItem::class)->orderBy('id');
    }

    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
