<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/** Tarea de un empleado virtual (etapa R4): lo que tomó, cuándo termina y cómo salió. Siempre en la base de demostración. */
class SimulacionEmpleadoTarea extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_empleado_tareas';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['importe' => 'decimal:2', 'inicio' => 'datetime', 'fin_previsto' => 'datetime', 'fin' => 'datetime', 'intervencion_resuelta' => 'datetime', 'datos' => 'array',
            'con_error' => 'boolean', 'error_detectado' => 'boolean', 'requiere_intervencion' => 'boolean', 'dificultad' => 'integer',
            'minutos_estimados' => 'integer', 'minutos_reales' => 'integer', 'empleado_id' => 'integer', 'sujeto_id' => 'integer', 'corrida_id' => 'integer'];
    }
}
