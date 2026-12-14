<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Parte de un pago (o devolución o nota de crédito) aplicada a una compra (caja, etapa C). Inmutable. */
class ProveedorImputacion extends Model
{
    protected $table = 'proveedor_imputaciones';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Una imputación no se modifica: se revierte el pago o la compra.'));
        static::deleting(fn () => throw new LogicException('Una imputación no se borra: se revierte el pago o la compra.'));
    }

    public function compra(): BelongsTo
    {
        return $this->belongsTo(ProveedorMovimiento::class, 'compra_id');
    }

    public function aplicado(): BelongsTo
    {
        return $this->belongsTo(ProveedorMovimiento::class, 'aplicado_id');
    }
}
