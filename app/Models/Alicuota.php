<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Alícuota configurable del desglose impositivo (plan maestro económico, etapa 3A).
 * No se borra: se desactiva, así los desgloses ya registrados conservan su referencia.
 */
class Alicuota extends Model
{
    protected $table = 'alicuotas';

    protected $fillable = ['nombre', 'tasa', 'activa'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Las alícuotas no se borran: se desactivan.'));
    }
}
