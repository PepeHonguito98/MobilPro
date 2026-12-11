<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pago de una orden (correcciones funcionales): seña o pago, con su medio, el recargo del
 * medio y quién lo recibió. El dinero vive en la cuenta corriente (cliente_movimiento_id)
 * y en la caja; esta fila los enlaza y conserva el recargo vigente en ese momento.
 */
class OrdenPago extends Model
{
    public const TIPOS = ['sena' => 'Seña', 'pago' => 'Pago'];

    protected $table = 'orden_pagos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'datetime', 'recargo_porcentaje' => 'decimal:2'];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
