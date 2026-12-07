<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Responsable virtual de una orden en la simulación (etapa R4). Siempre en la base de demostración. */
class SimulacionAsignacion extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_asignaciones';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['desde' => 'datetime', 'orden_id' => 'integer', 'empleado_id' => 'integer'];
    }
}
