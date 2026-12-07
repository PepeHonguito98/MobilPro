<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Control de calidad de una orden (checklist). Cada control es un registro nuevo: un segundo
 * control (de otro usuario) nunca reemplaza al primero.
 */
class OrdenControlCalidad extends Model
{
    public const UPDATED_AT = null;

    public const RESULTADOS = ['aprobado' => 'Aprobado', 'rechazado' => 'No aprobado'];

    protected $table = 'orden_controles_calidad';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'numero' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un control de calidad registrado no se modifica.'));
        static::deleting(fn () => throw new LogicException('Un control de calidad registrado no se borra.'));
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrdenControlItem::class, 'control_id')->orderBy('id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
