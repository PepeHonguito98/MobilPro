<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Número de orden reservado durante la vista previa (etapa 15). Ver
 * App\Support\Ordenes\ReservaNumero.
 */
class OrdenReserva extends Model
{
    protected $table = 'orden_reservas';

    protected $guarded = ['id'];
}
