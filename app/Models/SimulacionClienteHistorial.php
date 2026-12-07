<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Hecho del historial de un cliente virtual (etapa R6), con la hora virtual en que ocurrió. Siempre en la base de demostración. */
class SimulacionClienteHistorial extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_cliente_historial';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['instante' => 'datetime', 'importe' => 'decimal:2', 'satisfaccion_delta' => 'integer', 'satisfaccion' => 'integer', 'datos' => 'array', 'cliente_virtual_id' => 'integer', 'corrida_id' => 'integer', 'sujeto_id' => 'integer'];
    }
}
