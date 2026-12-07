<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Cambio de clasificación minorista / mayorista de un cliente. Solo se agregan filas. */
class ClienteCategoriaCambio extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'cliente_categoria_cambios';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial de clasificación no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial de clasificación no se borra.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
