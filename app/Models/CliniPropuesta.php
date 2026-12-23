<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cambio que Clini propone desde el chat. No se aplica hasta que la persona que le habló lo confirma. */
class CliniPropuesta extends Model
{
    protected $table = 'clini_propuestas';

    protected $guarded = ['id'];

    public const ESTADOS = ['pendiente' => 'Para confirmar', 'confirmada' => 'Confirmada', 'descartada' => 'Descartada', 'fallida' => 'No se pudo aplicar'];

    protected function casts(): array
    {
        return ['datos' => 'array', 'resuelta_at' => 'datetime'];
    }

    public function conversacion(): BelongsTo
    {
        return $this->belongsTo(CliniConversacion::class, 'conversacion_id');
    }

    public function mensaje(): BelongsTo
    {
        return $this->belongsTo(CliniMensaje::class, 'mensaje_id');
    }
}
