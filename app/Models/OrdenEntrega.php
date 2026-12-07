<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Entrega del equipo al cliente, con los importes del momento y la garantía informada. */
class OrdenEntrega extends Model
{
    protected $table = 'orden_entregas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'fecha' => 'datetime',
            'importe_final' => 'decimal:2',
            'importe_pagado' => 'decimal:2',
            'saldo_pendiente' => 'decimal:2',
            'conformidad' => 'boolean',
        ];
    }

    public function entregadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entregado_por');
    }
}
