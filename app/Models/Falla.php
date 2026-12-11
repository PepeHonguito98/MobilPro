<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Etapa 22: falla del catálogo, propia de un tipo de equipo (distinta del tipo de trabajo y del diagnóstico). */
class Falla extends Model
{
    protected $table = 'fallas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }
}
