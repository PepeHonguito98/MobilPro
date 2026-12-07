<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Estado del simulador (una sola fila, en la base de demostración). */
class SimulacionEstado extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_estado';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    /** Con milisegundos: el control de velocidad compara pasos separados por menos de un segundo. */
    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['reloj' => 'datetime', 'ultimo_paso_at' => 'datetime', 'velocidad' => 'integer', 'pasos' => 'integer'];
    }

    public static function actual(): self
    {
        return static::query()->firstOrCreate(['id' => 1], ['escenario' => 'jornada', 'estado' => 'detenida', 'velocidad' => 1]);
    }
}
