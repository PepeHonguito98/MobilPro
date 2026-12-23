<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un competidor del que se suben listas de precios (ver App\Support\Competencia\PreciosCompetencia). */
class Competidor extends Model
{
    protected $table = 'competidores';

    protected $guarded = ['id'];

    public function listas(): HasMany
    {
        return $this->hasMany(ListaCompetencia::class, 'competidor_id');
    }
}
