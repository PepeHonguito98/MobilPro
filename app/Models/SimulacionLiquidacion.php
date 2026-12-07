<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/** Liquidación cerrada de un período de un empleado virtual (etapa R5). Siempre en la base de demostración. */
class SimulacionLiquidacion extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_liquidaciones';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['base' => 'decimal:2', 'descuentos' => 'decimal:2', 'extras' => 'decimal:2', 'comisiones' => 'decimal:2', 'bonificaciones' => 'decimal:2', 'cargas' => 'decimal:2', 'total' => 'decimal:2', 'cerrada' => 'datetime', 'detalle' => 'array', 'empleado_id' => 'integer', 'corrida_id' => 'integer'];
    }

    /** Fecha pura (AAAA-MM-DD) en las dos bases: las comparaciones por día no dependen de la hora. */
    protected function desde(): Attribute
    {
        return Attribute::make(
            get: fn ($v) => $v === null ? null : CarbonImmutable::parse(substr((string) $v, 0, 10)),
            set: fn ($v) => $v === null ? null : ($v instanceof DateTimeInterface ? $v->format('Y-m-d') : substr((string) $v, 0, 10)),
        );
    }

    /** Fecha pura (AAAA-MM-DD) en las dos bases: las comparaciones por día no dependen de la hora. */
    protected function hasta(): Attribute
    {
        return Attribute::make(
            get: fn ($v) => $v === null ? null : CarbonImmutable::parse(substr((string) $v, 0, 10)),
            set: fn ($v) => $v === null ? null : ($v instanceof DateTimeInterface ? $v->format('Y-m-d') : substr((string) $v, 0, 10)),
        );
    }
}
