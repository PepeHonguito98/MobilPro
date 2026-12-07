<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Cambio de estado de una orden (historial: no se edita ni se borra desde la aplicación). */
class OrdenEstadoHistorial extends Model
{
    protected $table = 'orden_estados_historial';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['excepcion' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial de estados no se modifica.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
