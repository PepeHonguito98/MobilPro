<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Etapa 22: observación interna de una orden. Solo se agregan (no se editan ni se borran). */
class OrdenNota extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'orden_notas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las notas no se modifican.'));
        static::deleting(fn () => throw new LogicException('Las notas no se borran.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
