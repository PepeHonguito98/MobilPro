<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/**
 * Motor de simulación (etapa R0): ciclo de vida y supervisión del proceso. Una fila por
 * entorno, siempre en la base de demostración.
 */
class SimulacionMotor extends Model
{
    use UsaHoraReal;

    public const ESTADOS = ['detenida', 'iniciando', 'corriendo', 'pausada', 'deteniendo', 'error'];

    /** Estados en los que debería haber un proceso vivo. */
    public const ACTIVOS = ['corriendo', 'pausada', 'deteniendo'];

    protected $table = 'simulacion_motor';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'intervalo_ms' => 'integer', 'pid' => 'integer', 'ciclos' => 'integer', 'exitosas' => 'integer', 'fallidas' => 'integer',
            'sin_operacion' => 'integer', 'fallos_consecutivos' => 'integer', 'memoria_kb' => 'integer', 'ultimo_ciclo_numero' => 'integer',
            'iniciado_at' => 'datetime', 'latido_at' => 'datetime', 'ultimo_ciclo_at' => 'datetime', 'ultimo_error_at' => 'datetime',
            'solicitado_at' => 'datetime', 'detenido_at' => 'datetime', 'lanzamiento_at' => 'datetime', 'lanzamiento_pid' => 'integer',
        ];
    }

    public static function actual(): self
    {
        return static::query()->firstOrCreate(['entorno' => 'demo'], ['estado' => 'detenida', 'intervalo_ms' => (int) config('simulacion.intervalo_ms', 5000)]);
    }

    /** La fila bloqueada para actualizarla dentro de una transacción. */
    public static function paraActualizar(): self
    {
        $id = static::actual()->id;

        return static::query()->lockForUpdate()->findOrFail($id);
    }
}
