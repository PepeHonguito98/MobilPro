<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Solicitud de cambio del pacto de una orden (etapa 18). */
class OrdenSolicitud extends Model
{
    protected $table = 'orden_solicitudes';

    protected $guarded = ['id'];

    public const TIPOS = [
        'prioridad' => 'Cambiar la prioridad',
        'posicion' => 'Cambiar la posición',
        'adelantar' => 'Adelantar la fecha pactada',
        'retrasar' => 'Retrasar la fecha pactada',
        'fecha' => 'Cambiar la fecha pactada',
    ];

    public const ESTADOS = ['pendiente' => 'Pendiente', 'aclaracion' => 'Pide aclaración', 'aprobada' => 'Aprobada', 'rechazada' => 'Rechazada'];

    protected function casts(): array
    {
        return ['resuelto_at' => 'datetime'];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function resolvio(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resuelto_por');
    }
}
