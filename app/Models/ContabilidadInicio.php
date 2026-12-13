<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Fecha de inicio de la contabilidad de una base (plan maestro económico, etapa 0).
 * Una sola fila, inmutable: lo anterior a esta fecha queda «no contabilizado».
 */
class ContabilidadInicio extends Model
{
    protected $table = 'contabilidad_inicio';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'date'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La fecha de inicio de la contabilidad no se modifica.'));
        static::deleting(fn () => throw new LogicException('La fecha de inicio de la contabilidad no se borra.'));
    }

    /** @return BelongsTo<User, $this> */
    public function fijadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fijado_por');
    }
}
