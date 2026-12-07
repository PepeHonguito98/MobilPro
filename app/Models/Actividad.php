<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Evento de actividad o alerta (etapa 14). Usa la conexión por defecto: en modo
 * simulación queda en la base demo. Ver App\Support\Actividad\RegistroActividad.
 */
class Actividad extends Model
{
    public const NIVELES = [
        'info' => 'Información',
        'comercial' => 'Actividad comercial',
        'atencion' => 'Atención requerida',
        'advertencia' => 'Advertencia',
        'error' => 'Error',
    ];

    /** Niveles que cuentan como alerta (se pueden marcar como leídas). */
    public const ALERTAS = ['atencion', 'advertencia', 'error'];

    public const MODULOS = [
        'ordenes' => 'Órdenes',
        'ventas' => 'Ventas',
        'inventario' => 'Inventario',
        'clientes' => 'Clientes',
        'sesion' => 'Sesiones',
        'sistema' => 'Sistema',
    ];

    public const UPDATED_AT = null;

    protected $table = 'actividades';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'simulada' => 'boolean',
            'solo_admin' => 'boolean',
            'created_at' => 'datetime',
        ];
    }
}
