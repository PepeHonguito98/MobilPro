<?php

namespace App\Models;

use App\Support\Ventas\RegistroVentas;
use Illuminate\Database\Eloquent\Model;

/**
 * Medio de pago configurable (etapa 17A). Los de fábrica (efectivo, transferencia, tarjeta,
 * otro) tienen sistema = true y no se desactivan. La clave es la que se guarda en los pagos.
 */
class MedioPago extends Model
{
    protected $table = 'medios_pago';

    protected $fillable = ['clave', 'nombre', 'activo', 'orden', 'recargo_porcentaje'];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'sistema' => 'boolean'];
    }

    /** @return array<string, string> clave => nombre de los medios activos, en orden. */
    public static function opciones(): array
    {
        return self::query()->where('activo', true)->orderBy('orden')->orderBy('id')->pluck('nombre', 'clave')->all();
    }

    /** @return list<string> claves aceptadas para un pago nuevo. */
    public static function claves(): array
    {
        return array_keys(self::opciones());
    }

    /** Nombre para mostrar (incluye los desactivados); null = sin informar. */
    public static function nombre(?string $clave): string
    {
        if ($clave === null) {
            return 'Sin informar';
        }
        static $cache = [];

        return $cache[$clave] ??= (self::query()->where('clave', $clave)->value('nombre') ?? Venta::MEDIOS_PAGO[$clave] ?? RegistroVentas::MEDIOS_INTERNOS[$clave] ?? $clave);
    }
}
