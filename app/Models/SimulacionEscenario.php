<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Escenario empresarial combinable (etapa R7): condiciones con intensidad, prioridad y ventana de tiempo virtual. Siempre en la base de demostración. */
class SimulacionEscenario extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_escenarios';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['condiciones' => 'array', 'activo' => 'boolean', 'prioridad' => 'integer', 'duracion_min' => 'integer', 'inicio' => 'datetime', 'fin' => 'datetime', 'anunciado_inicio' => 'datetime', 'anunciado_fin' => 'datetime', 'intervencion_id' => 'integer', 'corrida_id' => 'integer'];
    }
}
