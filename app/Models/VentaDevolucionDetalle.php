<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VentaDevolucionDetalle extends Model
{
    protected $table = 'venta_devolucion_detalles';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cantidad' => 'integer', 'importe' => 'decimal:2'];
    }
}
