<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Punto de control de una corrida (etapa R2). Nunca se sobrescribe. */
class SimulacionPuntoControl extends Model
{
    use UsaHoraReal;

    public const TIPOS = ['manual' => 'Manual', 'automatico' => 'Automático', 'seguridad' => 'De seguridad'];

    protected $table = 'simulacion_puntos_control';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['pendientes' => 'array',
            'reloj' => 'array', 'corrida' => 'array', 'motor' => 'array', 'resumen' => 'array',
            'instante_virtual' => 'datetime', 'ultima_restauracion_at' => 'datetime', 'bytes' => 'integer', 'restauraciones' => 'integer',
        ];
    }

    public function corridaRelacion(): BelongsTo
    {
        return $this->belongsTo(SimulacionCorrida::class, 'corrida_id');
    }
}
