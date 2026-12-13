<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Línea inmutable de neto / impuesto / total de un comprobante (plan maestro económico, etapa 3A).
 */
class ComprobanteDesglose extends Model
{
    protected $table = 'comprobante_desgloses';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un desglose impositivo no se modifica.'));
        static::deleting(fn () => throw new LogicException('Un desglose impositivo no se borra.'));
    }

    /** @return MorphTo<Model, $this> */
    public function origen(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<Alicuota, $this> */
    public function alicuota(): BelongsTo
    {
        return $this->belongsTo(Alicuota::class);
    }
}
