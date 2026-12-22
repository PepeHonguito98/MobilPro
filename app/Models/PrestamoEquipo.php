<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** O3: equipo en venta prestado al cliente de una orden (App\Support\Ordenes\PrestamosEquipo). */
class PrestamoEquipo extends Model
{
    protected $table = 'prestamos_equipo';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['devuelto_at' => 'datetime'];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id');
    }

    public function equipo(): BelongsTo
    {
        return $this->belongsTo(EquipoVenta::class, 'equipo_venta_id');
    }
}
