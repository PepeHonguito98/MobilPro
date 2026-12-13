<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Intervención hecha en MODO AVATAR (una fila por campo). Vive en la base del entorno en que se
 * hizo: las de DEMO no se mezclan con las de PRODUCCIÓN. No se modifica ni se borra.
 */
class AvatarIntervencion extends Model
{
    public const UPDATED_AT = null;

    public const OPERACIONES = [
        'editar' => 'Modificación',
        'estado' => 'Cambio de estado',
        'importe' => 'Cambio de importe',
        'reversion' => 'Reversión',
        'eliminar' => 'Envío a la papelera',
        'restaurar' => 'Recuperación de la papelera',
        'cobro' => 'Corrección de cobro',
        'gasto_editar' => 'Modificación de gasto',
        'gasto_anular' => 'Anulación de gasto',
        'gasto_recuperar' => 'Recuperación de gasto',
    ];

    protected $table = 'avatar_intervenciones';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['anterior' => 'array', 'nuevo' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las intervenciones del MODO AVATAR no se modifican.'));
        static::deleting(fn () => throw new LogicException('Las intervenciones del MODO AVATAR no se borran.'));
    }
}
