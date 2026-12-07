<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Línea (debe o haber) de un asiento (etapa 19E). Inmutable. */
class AsientoLinea extends Model
{
    protected $table = 'asiento_lineas';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Una línea de asiento no se modifica.'));
        static::deleting(fn () => throw new LogicException('Una línea de asiento no se borra.'));
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_id');
    }

    public function asiento(): BelongsTo
    {
        return $this->belongsTo(Asiento::class, 'asiento_id');
    }
}
