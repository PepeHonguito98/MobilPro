<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Perfil de consumo de los clientes virtuales (etapa R6): peso entre los clientes nuevos y rangos de cada rasgo. Siempre en la base de demostración. */
class SimulacionPerfilCliente extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_perfiles_cliente';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['rasgos' => 'array', 'activo' => 'boolean', 'peso' => 'integer'];
    }
}
