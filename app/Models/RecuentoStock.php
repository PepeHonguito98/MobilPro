<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Recuento de stock de una categoría de artículos (abierto o cerrado). Ver App\Support\Inventario\Recuentos. */
class RecuentoStock extends Model
{
    protected $table = 'recuentos_stock';

    protected $fillable = ['categoria', 'estado', 'iniciado_por', 'cerrado_por', 'cerrado_at'];

    protected function casts(): array
    {
        return ['cerrado_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(RecuentoStockItem::class, 'recuento_id');
    }

    public function iniciador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'iniciado_por');
    }
}
