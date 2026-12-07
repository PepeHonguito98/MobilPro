<?php

namespace App\Models;

use App\Support\Clientes\CuentaCorriente;
use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/**
 * Reloj virtual del simulador (etapa R1): una fila, en la base de demostración. Los
 * instantes se guardan en UTC; la zona indica cómo se muestran y cómo se aplica el
 * calendario laboral.
 */
class SimulacionReloj extends Model
{
    use UsaHoraReal;

    public const ESTADOS = ['detenido', 'corriendo', 'pausado'];

    public const VELOCIDADES = [1, 2, 4, 8, 16, 32];

    protected $table = 'simulacion_reloj';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return [
            'instante' => 'datetime', 'inicio' => 'datetime', 'ultimo_paso' => 'datetime', 'actualizado_at' => 'datetime',
            'velocidad' => 'integer', 'real_ms' => 'integer', 'virtual_ms' => 'integer', 'avance_manual_ms' => 'integer', 'credito' => 'float',
            'corrida_id' => 'integer',
        ];
    }

    public static function actual(): self
    {
        return static::query()->firstOrCreate(['entorno' => 'demo'], ['estado' => 'detenido', 'velocidad' => 1, 'zona' => CuentaCorriente::ZONA]);
    }

    /** Solo lectura (informes, espectador): la fila existente o una sin guardar. Nunca escribe. */
    public static function leer(): self
    {
        return static::query()->where('entorno', 'demo')->first() ?? new static(['entorno' => 'demo', 'estado' => 'detenido', 'velocidad' => 1, 'zona' => CuentaCorriente::ZONA]);
    }

    public static function paraActualizar(): self
    {
        $id = static::actual()->id;

        return static::query()->lockForUpdate()->findOrFail($id);
    }
}
