<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una pestaña abierta de un usuario (etapa 14). Se actualiza con un latido periódico;
 * ver App\Support\Actividad\Presencia. Vive siempre en la base real.
 */
class UsuarioPresencia extends Model
{
    protected $table = 'usuario_presencias';

    protected $fillable = ['user_id', 'pestana', 'sesion', 'ruta', 'en_simulacion', 'interaccion_at', 'latido_at', 'cerrada_at'];

    protected function casts(): array
    {
        return [
            'en_simulacion' => 'boolean',
            'interaccion_at' => 'datetime',
            'latido_at' => 'datetime',
            'cerrada_at' => 'datetime',
        ];
    }

    public function getConnectionName(): ?string
    {
        return config('database.real');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
