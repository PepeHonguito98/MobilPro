<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Conversación de una persona con Clini. datos_personales: desde ahí solo responden servicios que no entrenan. */
class CliniConversacion extends Model
{
    protected $table = 'clini_conversaciones';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['datos_personales' => 'boolean'];
    }

    public function mensajes(): HasMany
    {
        return $this->hasMany(CliniMensaje::class, 'conversacion_id');
    }
}
