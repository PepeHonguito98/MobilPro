<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Historial del pacto de una orden (etapa 18): solo se agregan filas. */
class OrdenPactoHistorial extends Model
{
    protected $table = 'orden_pacto_historial';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    public const CAMPOS = [
        'fecha_pactada' => 'Fecha pactada', 'prioridad' => 'Prioridad', 'posicion' => 'Posición', 'responsable_id' => 'Responsable',
        'pacto_observaciones' => 'Observaciones', 'fecha_estimada' => 'Fecha estimada', 'solicitud' => 'Solicitud',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial del pacto no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial del pacto no se borra.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
