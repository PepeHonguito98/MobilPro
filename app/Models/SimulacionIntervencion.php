<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Intervención manual en la simulación (etapa R8): inmediata, programada o repetida, con usuario, motivo, resultado y efecto. Siempre en la base de demostración. */
class SimulacionIntervencion extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_intervenciones';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['parametros' => 'array', 'repeticion' => 'array', 'efecto' => 'array', 'ejecutar_en' => 'datetime', 'ejecutada_en' => 'datetime', 'cancelada_at' => 'datetime', 'numero' => 'integer', 'origen_id' => 'integer', 'usuario_id' => 'integer', 'corrida_id' => 'integer'];
    }
}
