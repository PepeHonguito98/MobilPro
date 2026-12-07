<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rol de un usuario (etapa 16A: define sus permisos; ver App\Support\Permisos\Permisos).
 * Un usuario tiene como máximo un rol. Vive siempre en la base real.
 */
class UsuarioRol extends Model
{
    /** clave => nombre visible (la matriz completa está en Permisos::ROLES). */
    public const ROLES = [
        'admin_programador' => 'Admin programador',
        'socio' => 'Socio',
        'vendedor' => 'Vendedor',
        'tecnico' => 'Técnico',
        'asistente' => 'Asistente',
    ];

    protected $table = 'usuario_roles';

    protected $fillable = ['user_id', 'rol'];

    public function getConnectionName(): ?string
    {
        return config('database.real');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
