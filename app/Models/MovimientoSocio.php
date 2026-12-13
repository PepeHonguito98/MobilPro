<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Registro inmutable de tesorería (plan maestro económico, etapa 1): no se edita ni se borra. */
class MovimientoSocio extends Model
{
    protected $table = 'movimientos_socios';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Este registro de tesorería no se modifica.'));
        static::deleting(fn () => throw new LogicException('Este registro de tesorería no se borra.'));
    }
}
