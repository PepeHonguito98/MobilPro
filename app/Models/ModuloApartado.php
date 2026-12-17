<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Dinero que se movió para apartar la plata de uno o más módulos. No se edita ni se borra: deshacer genera el movimiento inverso. */
class ModuloApartado extends Model
{
    protected $table = 'modulo_apartados';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un apartado no se modifica: se deshace.'));
        static::deleting(fn () => throw new LogicException('Un apartado no se borra: se deshace.'));
    }
}
