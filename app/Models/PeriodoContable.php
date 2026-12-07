<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Período contable mensual (AAAA-MM), abierto o cerrado (etapa 19E). */
class PeriodoContable extends Model
{
    protected $table = 'periodos_contables';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cerrado_at' => 'datetime'];
    }

    public function cerradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrado_por');
    }
}
