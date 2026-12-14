<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Gasto de un proveedor en porcentaje (envío, comisión…). Se encadenan en orden sobre el precio del proveedor. */
class ProveedorGasto extends Model
{
    protected $table = 'proveedor_gastos';

    protected $fillable = ['proveedor_id', 'nombre', 'porcentaje', 'orden'];

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }
}
