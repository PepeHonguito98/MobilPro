<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Costo de la economía simulada (etapa R7): compra a proveedor o gasto operativo, con la operación que lo originó. No pasa por la contabilidad. Siempre en la base de demostración. */
class SimulacionMovimiento extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_movimientos';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['instante' => 'datetime', 'importe' => 'decimal:2', 'datos' => 'array', 'sujeto_id' => 'integer', 'corrida_id' => 'integer'];
    }
}
