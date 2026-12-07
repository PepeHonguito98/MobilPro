<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Evento de negocio programado en tiempo virtual (etapa R1): un vencimiento. */
class SimulacionProgramado extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_programados';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['fecha' => 'datetime', 'procesado_at' => 'datetime', 'datos' => 'array'];
    }
}
