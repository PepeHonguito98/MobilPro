<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Pedido a un importador (ver App\Support\Compras\PedidosImportador). */
class PedidoImportador extends Model
{
    protected $table = 'pedidos_importador';

    protected $guarded = ['id'];

    public const ESTADOS = ['enviado' => 'Enviado', 'parcial' => 'Llegó una parte', 'recibido' => 'Recibido', 'cancelado' => 'Cancelado'];

    /** Estados con algo pendiente de llegar. */
    public const ABIERTOS = ['enviado', 'parcial'];

    protected function casts(): array
    {
        return ['fecha' => 'date'];
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PedidoImportadorItem::class, 'pedido_id')->orderBy('id');
    }
}
