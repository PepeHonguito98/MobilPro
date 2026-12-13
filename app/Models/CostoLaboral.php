<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Costo laboral de un período (etapa 4). Inmutable salvo su anulación, que conserva el registro. */
class CostoLaboral extends Model
{
    protected $table = 'costos_laborales';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['anulado_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $c) {
            if (array_diff(array_keys($c->getDirty()), ['anulado_at', 'anulacion_motivo']) !== []) {
                throw new LogicException('Un costo laboral no se modifica: se anula.');
            }
        });
        static::deleting(fn () => throw new LogicException('Un costo laboral no se borra: se anula.'));
    }

    /** @return BelongsTo<Personal, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Personal::class, 'personal_id');
    }
}
