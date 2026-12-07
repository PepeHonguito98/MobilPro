<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Costo en pesos de un módulo, equipo o concepto (etapa 19C). El actual es el último. */
class CostoHistorial extends Model
{
    protected $table = 'costos_historial';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial de costos no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial de costos no se borra.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
