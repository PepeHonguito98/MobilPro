<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Estrella de una persona sobre una orden del taller (prioridad interna, con fecha opcional). Ver App\Support\Ordenes\Estrellas. */
class OrdenEstrella extends Model
{
    protected $table = 'orden_estrellas';

    protected $fillable = ['orden_id', 'user_id', 'fecha'];

    protected function casts(): array
    {
        return ['fecha' => 'date'];
    }

    /** @return BelongsTo<OrdenReparacion, $this> */
    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id');
    }
}
