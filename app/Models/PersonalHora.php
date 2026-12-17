<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Horas trabajadas cargadas a mano. Sin pagar se corrigen o se quitan (quedan anuladas); pagadas, primero se anula el pago. */
class PersonalHora extends Model
{
    protected $table = 'personal_horas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['anulado_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Las horas no se borran: se anulan.'));
    }

    /** @return BelongsTo<Personal, $this> */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Personal::class, 'personal_id');
    }
}
