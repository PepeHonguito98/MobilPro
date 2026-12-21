<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Orden de compra: la lista que alguien se lleva para salir a comprar (App\Support\Compras\OrdenesCompra). */
class OrdenCompra extends Model
{
    protected $table = 'ordenes_compra';

    public const ESTADOS = ['en_curso' => 'En curso', 'cerrada' => 'Cerrada', 'anulada' => 'Anulada'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['tomada_at' => 'datetime', 'cerrada_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrdenCompraItem::class, 'orden_compra_id')->orderBy('id');
    }

    public function tomadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tomada_por');
    }

    public function retiro(): BelongsTo
    {
        return $this->belongsTo(RetiroCaja::class, 'retiro_caja_id');
    }
}
