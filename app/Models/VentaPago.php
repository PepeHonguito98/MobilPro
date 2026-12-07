<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pago de una venta (medio e importe); con cliente, enlazado a su movimiento de cuenta corriente. */
class VentaPago extends Model
{
    protected $table = 'venta_pagos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['importe' => 'decimal:2'];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
