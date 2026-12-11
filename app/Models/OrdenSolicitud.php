<?php

namespace App\Models;

use App\Support\Avatar\ModoAvatar;
use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Builder;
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

    /** Sin las de órdenes en la papelera (MODO AVATAR): no se pueden resolver hasta recuperarlas. */
    public function scopeOperables(Builder $q): void
    {
        if (ModoAvatar::migrada($this->getConnection()->getName())) {
            $q->whereNotIn('orden_id', OrdenReparacion::query()->withoutGlobalScope(Papelera::ALCANCE)->whereNotNull('avatar_eliminada_at')->select('id'));
        }
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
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
