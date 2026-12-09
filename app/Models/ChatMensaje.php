<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P01 v2: mensaje o aviso del chat global del taller. No se modifica ni se borra.
 */
class ChatMensaje extends Model
{
    public const UPDATED_AT = null;

    public const TIPOS = ['mensaje', 'aviso'];

    protected $table = 'chat_mensajes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los mensajes del chat no se modifican.'));
        static::deleting(fn () => throw new LogicException('Los mensajes del chat no se borran.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
