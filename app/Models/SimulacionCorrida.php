<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Corrida de simulación (etapa R2): una ejecución con su configuración, calendario,
 * historial y resultados. Una sola activa a la vez (en curso o en pausa).
 */
class SimulacionCorrida extends Model
{
    use UsaHoraReal;

    public const ESTADOS = [
        'preparada' => 'Preparada',
        'en_curso' => 'En curso',
        'pausada' => 'En pausa',
        'finalizada' => 'Finalizada',
        'cancelada' => 'Cancelada',
    ];

    public const ACTIVOS = ['en_curso', 'pausada'];

    public const CERRADOS = ['finalizada', 'cancelada'];

    protected $table = 'simulacion_corridas';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'calendario' => 'array', 'resultados' => 'array', 'activa' => 'boolean', 'automatica' => 'boolean', 'fuera_de_horario' => 'boolean',
            'velocidad' => 'integer', 'semilla' => 'integer', 'operaciones_por_hora' => 'integer', 'duracion_prevista_min' => 'integer', 'real_ms' => 'integer', 'virtual_ms' => 'integer',
            'inicio_virtual' => 'datetime', 'fin_previsto_virtual' => 'datetime', 'fin_virtual' => 'datetime',
            'iniciada_at' => 'datetime', 'finalizada_at' => 'datetime',
        ];
    }

    public static function activa(): ?self
    {
        return static::query()->where('activa', true)->first();
    }

    public function cerrada(): bool
    {
        return in_array($this->estado, self::CERRADOS, true);
    }

    public function puntos(): HasMany
    {
        return $this->hasMany(SimulacionPuntoControl::class, 'corrida_id');
    }
}
