<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** O4: precio de lista de un tipo de trabajo (general o para un modelo), por categoría de cliente. */
class PrecioReparacion extends Model
{
    protected $table = 'precios_reparacion';

    protected $guarded = ['id'];

    public function tipoTrabajo(): BelongsTo
    {
        return $this->belongsTo(TipoTrabajo::class);
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class)->with('marca:id,nombre');
    }
}
