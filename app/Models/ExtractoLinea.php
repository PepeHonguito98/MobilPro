<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Línea de un extracto. Solo cambia su conciliación; no se borra (etapa 1). */
class ExtractoLinea extends Model
{
    protected $table = 'extracto_lineas';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'date', 'conciliada_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Una línea de extracto no se borra.'));
    }
}
