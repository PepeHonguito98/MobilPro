<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/** Extracto importado de una cuenta financiera (etapa 1). Inmutable. */
class Extracto extends Model
{
    protected $table = 'extractos';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['desde' => 'date', 'hasta' => 'date'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un extracto importado no se modifica.'));
        static::deleting(fn () => throw new LogicException('Un extracto importado no se borra.'));
    }

    /** @return HasMany<ExtractoLinea, $this> */
    public function lineasExtracto(): HasMany
    {
        return $this->hasMany(ExtractoLinea::class);
    }
}
