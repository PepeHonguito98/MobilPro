<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Devolución parcial de una venta (qué volvió, cuánto y a dónde: stock o revisión). */
class VentaDevolucion extends Model
{
    protected $table = 'venta_devoluciones';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['importe' => 'decimal:2'];
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(VentaDevolucionDetalle::class, 'devolucion_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
