<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Accesorio recibido con el equipo (funda, cargador…). */
class OrdenAccesorio extends Model
{
    protected $table = 'orden_accesorios';

    public $timestamps = false;

    protected $guarded = ['id'];
}
