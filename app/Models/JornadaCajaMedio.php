<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cierre de un medio que no es efectivo (transferencias, tarjetas…): borrador hasta conciliarlo. */
class JornadaCajaMedio extends Model
{
    protected $table = 'jornada_caja_medios';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['conciliado_at' => 'datetime'];
    }

    public function jornada(): BelongsTo
    {
        return $this->belongsTo(JornadaCaja::class, 'jornada_id');
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('El cierre de un medio no se borra.'));
    }
}
