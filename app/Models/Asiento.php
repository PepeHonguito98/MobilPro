<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** Asiento contable numerado (etapa 19E). Inmutable: se corrige con un asiento de reversión. */
class Asiento extends Model
{
    protected $table = 'asientos';

    public const UPDATED_AT = null;

    public const TIPOS = ['automatico' => 'Automático', 'manual' => 'Manual', 'reversion' => 'Reversión', 'apertura' => 'Apertura', 'cierre' => 'Cierre de ejercicio'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'date'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un asiento no se modifica: se revierte.'));
        static::deleting(fn () => throw new LogicException('Un asiento no se borra: se revierte.'));
    }

    public function lineas(): HasMany
    {
        return $this->hasMany(AsientoLinea::class, 'asiento_id')->orderBy('id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function revertido(): BelongsTo
    {
        return $this->belongsTo(self::class, 'revierte_id');
    }

    public function reversion(): HasOne
    {
        return $this->hasOne(self::class, 'revierte_id');
    }
}
