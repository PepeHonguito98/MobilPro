<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Un ciclo del motor de simulación (etapa R0), en la base de demostración. */
class SimulacionCiclo extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_ciclos';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['numero' => 'integer', 'duracion_ms' => 'integer', 'inicio' => 'datetime', 'fin' => 'datetime', 'instante_virtual' => 'datetime', 'corrida_id' => 'integer'];
    }
}
