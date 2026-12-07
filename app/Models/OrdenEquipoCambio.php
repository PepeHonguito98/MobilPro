<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Confirmación o corrección de un dato del equipo por un técnico (valor anterior y nuevo). Solo se agregan filas. */
class OrdenEquipoCambio extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'orden_equipo_cambios';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial del equipo no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial del equipo no se borra.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
