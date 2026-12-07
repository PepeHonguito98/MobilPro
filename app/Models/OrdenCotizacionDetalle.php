<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Línea de una cotización (subtotal calculado por Laravel con BCMath). */
class OrdenCotizacionDetalle extends Model
{
    protected $table = 'orden_cotizacion_detalles';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cantidad' => 'decimal:2', 'precio_unitario' => 'decimal:2', 'subtotal' => 'decimal:2'];
    }
}
