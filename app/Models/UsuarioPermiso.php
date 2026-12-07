<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Permiso puntual de un usuario. Vive siempre en la base real, aunque el usuario
 * esté en modo simulación.
 */
class UsuarioPermiso extends Model
{
    /**
     * Permisos individuales que se suman al rol (etapa 16A). Qué capacidades agrega cada
     * uno: Permisos::INDIVIDUALES. Ninguno da administración de usuarios.
     */
    public const PERMISOS = [
        'ver_credenciales' => 'Ver credenciales de desbloqueo de equipos',
        'administrar' => 'Administrar ajustes del negocio y apariencia',
        // Etapa 19.
        'finanzas' => 'Registrar gastos, caja y pagos a proveedores',
    ];

    protected $table = 'usuario_permisos';

    protected $guarded = ['id'];

    public function getConnectionName(): ?string
    {
        return config('database.real');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
