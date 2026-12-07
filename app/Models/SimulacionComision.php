<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/** Comisión de un empleado virtual por una operación efectivamente realizada (etapa R5). Siempre en la base de demostración. */
class SimulacionComision extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_comisiones';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['base' => 'decimal:2', 'porcentaje' => 'decimal:2', 'fijo' => 'decimal:2', 'importe' => 'decimal:2', 'instante' => 'datetime', 'empleado_id' => 'integer', 'corrida_id' => 'integer', 'sujeto_id' => 'integer'];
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
