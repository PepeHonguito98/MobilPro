<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Una lista de precios de un competidor, de una fecha. */
class ListaCompetencia extends Model
{
    protected $table = 'listas_competencia';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'date'];
    }

    public function competidor(): BelongsTo
    {
        return $this->belongsTo(Competidor::class);
    }

    public function precios(): HasMany
    {
        return $this->hasMany(PrecioCompetencia::class, 'lista_id')->orderBy('id');
    }
}
