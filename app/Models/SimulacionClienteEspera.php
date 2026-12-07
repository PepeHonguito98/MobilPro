<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Cliente que llegó al local y espera ser atendido (etapa R4; desde R6, con el cliente virtual que llegó, su motivo, prioridad y paciencia). Siempre en la base de demostración. */
class SimulacionClienteEspera extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_clientes_espera';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['llegada' => 'datetime', 'atendido' => 'datetime', 'empleado_id' => 'integer', 'cliente_virtual_id' => 'integer', 'prioridad' => 'integer', 'paciencia_min' => 'integer'];
    }
}
