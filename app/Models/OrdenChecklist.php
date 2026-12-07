<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Resultado de un elemento del checklist de ingreso (funciona, falla, no probado, no aplica). */
class OrdenChecklist extends Model
{
    protected $table = 'orden_checklist';

    public $timestamps = false;

    protected $guarded = ['id'];
}
