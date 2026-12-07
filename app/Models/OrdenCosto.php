<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Costo de insumo o trabajo asignado a una reparación (etapa 19C), para calcular el margen.
 * No genera asiento (el pago de esos insumos ya es un gasto). Se corrige con una reversión.
 */
class OrdenCosto extends Model
{
    protected $table = 'orden_costos';

    public const UPDATED_AT = null;

    public const TIPOS = ['insumo' => 'Insumo', 'trabajo' => 'Trabajo de terceros', 'otro' => 'Otro'];

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un costo de orden no se modifica: se revierte.'));
        static::deleting(fn () => throw new LogicException('Un costo de orden no se borra: se revierte.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
