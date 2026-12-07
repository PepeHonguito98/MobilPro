<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/** Jornada de un empleado virtual (etapa R5): asistencia, minutos y costo, con el reloj virtual. Siempre en la base de demostración. */
class SimulacionJornada extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_jornadas';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['valor_hora' => 'decimal:4', 'costo_base' => 'decimal:2', 'descuento' => 'decimal:2', 'costo_extra' => 'decimal:2', 'cargas' => 'decimal:2', 'total' => 'decimal:2', 'entrada_prevista' => 'datetime', 'salida_prevista' => 'datetime', 'entrada' => 'datetime', 'salida' => 'datetime', 'cerrada' => 'datetime',
            'minutos_programados' => 'integer', 'minutos_trabajados' => 'integer', 'minutos_tarde' => 'integer', 'minutos_extra' => 'integer',
            'minutos_descanso' => 'integer', 'tareas' => 'integer', 'errores' => 'integer', 'empleado_id' => 'integer', 'corrida_id' => 'integer'];
    }

    /** Fecha pura (AAAA-MM-DD) en las dos bases: las comparaciones por día no dependen de la hora. */
    protected function fecha(): Attribute
    {
        return Attribute::make(
            get: fn ($v) => $v === null ? null : CarbonImmutable::parse(substr((string) $v, 0, 10)),
            set: fn ($v) => $v === null ? null : ($v instanceof DateTimeInterface ? $v->format('Y-m-d') : substr((string) $v, 0, 10)),
        );
    }
}
