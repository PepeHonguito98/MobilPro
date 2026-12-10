<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Notificación interna de un usuario (tarea 23). Usa la conexión por defecto: en modo
 * simulación queda en la base demo. No hay relación desde User a propósito: el usuario del
 * pedido viene siempre de la base real y su relación leería esa base también en simulación.
 * Ver App\Support\Notificaciones\Notificaciones.
 *
 * @property array{numero?: ?string, cliente?: ?string, equipo?: ?string} $datos
 */
class Notificacion extends Model
{
    public const ORDEN_LISTA = 'orden_lista';

    public const UPDATED_AT = null;

    protected $table = 'notificaciones';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'datos' => 'array',
            'leida_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
