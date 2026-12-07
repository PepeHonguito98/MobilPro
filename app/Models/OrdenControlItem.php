<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un elemento del checklist de control de calidad. */
class OrdenControlItem extends Model
{
    public const RESULTADOS = ['verificado' => 'Verificado', 'no_verificado' => 'No verificado', 'no_corresponde' => 'No corresponde'];

    public $timestamps = false;

    protected $table = 'orden_control_items';

    protected $guarded = ['id'];
}
