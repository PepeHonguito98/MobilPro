<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Etapa 22: cambio de un dato de la orden (valor anterior y nuevo, autor, nivel y motivo).
 * Solo se agregan filas: nadie borra ni corrige un cambio anterior.
 */
class OrdenCambio extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'orden_cambios';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial de la orden no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial de la orden no se borra.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
