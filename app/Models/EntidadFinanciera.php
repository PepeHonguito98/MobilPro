<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Banco, billetera o procesador configurable (plan maestro económico, etapa 1). No se borra: se desactiva. */
class EntidadFinanciera extends Model
{
    protected $table = 'entidades_financieras';

    public const TIPOS = ['banco' => 'Banco', 'billetera' => 'Billetera virtual', 'procesador' => 'Procesador de pagos', 'otra' => 'Otra'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Las entidades financieras no se borran: se desactivan.'));
    }
}
