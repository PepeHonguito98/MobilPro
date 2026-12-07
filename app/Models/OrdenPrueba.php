<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Prueba del control de calidad (ok, falla o no probado). */
class OrdenPrueba extends Model
{
    protected $table = 'orden_pruebas';

    public const RESULTADOS = ['ok' => 'Funciona', 'falla' => 'Falla', 'no_probado' => 'No probado'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'datetime'];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
