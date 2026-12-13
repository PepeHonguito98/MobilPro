<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Propietario que aporta o retira dinero (etapa 1). No se borra: se desactiva. */
class Socio extends Model
{
    protected $table = 'socios';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Los socios no se borran: se desactivan.'));
    }
}
