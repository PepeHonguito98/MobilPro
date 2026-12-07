<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Queja, reclamo o pedido de garantía de un cliente virtual (etapa R6). Entidad propia de la simulación. Siempre en la base de demostración. */
class SimulacionReclamo extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_reclamos';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['creado' => 'datetime', 'resuelto' => 'datetime', 'cliente_virtual_id' => 'integer', 'orden_id' => 'integer', 'venta_id' => 'integer', 'orden_garantia_id' => 'integer', 'empleado_id' => 'integer', 'corrida_id' => 'integer'];
    }
}
