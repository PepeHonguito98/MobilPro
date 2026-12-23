<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Mensaje del chat de Clini: de la persona («usuario»), de Clini («clini») o un aviso del sistema («aviso»). */
class CliniMensaje extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'clini_mensajes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['adjuntos' => 'array', 'tokens_entrada' => 'integer', 'tokens_salida' => 'integer'];
    }

    public function conversacion(): BelongsTo
    {
        return $this->belongsTo(CliniConversacion::class, 'conversacion_id');
    }

    public function propuestas(): HasMany
    {
        return $this->hasMany(CliniPropuesta::class, 'mensaje_id')->orderBy('id');
    }
}
