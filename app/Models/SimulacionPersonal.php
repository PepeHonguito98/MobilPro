<?php

namespace App\Models;

use App\Support\Simulacion\Personal\CatalogoPersonal;
use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;

/**
 * Configuración general del personal virtual (etapa R3–R5): una fila, en la base de
 * demostración. Modo empleados, pausa del comportamiento, reglas de nómina y hasta qué
 * instante virtual se procesó la asistencia de la corrida activa.
 */
class SimulacionPersonal extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_personal';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'pausado' => 'boolean', 'pausado_desde' => 'datetime', 'procesado_hasta' => 'datetime', 'config' => 'array',
            'corrida_id' => 'integer'];
    }

    public static function actual(): self
    {
        return static::query()->firstOrCreate(['entorno' => 'demo'], ['activo' => false, 'pausado' => false, 'config' => CatalogoPersonal::CONFIG_INICIAL]);
    }

    /** Solo lectura (informes, espectador): la fila existente o una sin guardar con los valores iniciales. Nunca escribe. */
    public static function leer(): self
    {
        return static::query()->where('entorno', 'demo')->first()
            ?? new static(['entorno' => 'demo', 'activo' => false, 'pausado' => false, 'config' => CatalogoPersonal::CONFIG_INICIAL]);
    }

    public static function paraActualizar(): self
    {
        $id = static::actual()->id;

        return static::query()->lockForUpdate()->findOrFail($id);
    }

    /** Un parámetro de la configuración (con su valor inicial si falta). */
    public function parametro(string $clave): mixed
    {
        return ($this->config ?? [])[$clave] ?? CatalogoPersonal::CONFIG_INICIAL[$clave] ?? null;
    }
}
