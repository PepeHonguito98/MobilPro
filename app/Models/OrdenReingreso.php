<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Reingreso por garantía de una orden (ver migración 2026_12_20_100000 y Support\Ordenes\Reingresos). */
class OrdenReingreso extends Model
{
    protected $table = 'orden_reingresos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'fecha' => 'datetime',
            'garantia_vence' => 'date',
            'en_garantia' => 'boolean',
            'entregado_at' => 'datetime',
            'importe_final' => 'decimal:2',
            'importe_pagado' => 'decimal:2',
            'saldo_pendiente' => 'decimal:2',
            'conformidad' => 'boolean',
        ];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function entregadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entregado_por');
    }

    public function abierto(): bool
    {
        return $this->entregado_at === null;
    }
}
