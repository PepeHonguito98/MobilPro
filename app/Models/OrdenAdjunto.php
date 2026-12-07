<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Fotografía de la orden, guardada en el disco privado (solo se ve con sesión iniciada). */
class OrdenAdjunto extends Model
{
    protected $table = 'orden_adjuntos';

    protected $guarded = ['id'];
}
