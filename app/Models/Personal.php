<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Ficha de gestión de una persona del equipo (etapa 4). No se borra: se desactiva. */
class Personal extends Model
{
    protected $table = 'personal';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('El personal no se borra: se desactiva.'));
    }
}
