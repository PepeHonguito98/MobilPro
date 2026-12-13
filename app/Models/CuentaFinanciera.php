<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Cuenta donde está el dinero: caja física, cuenta bancaria, billetera o procesador (etapa 1). No se borra: se desactiva. */
class CuentaFinanciera extends Model
{
    protected $table = 'cuentas_financieras';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Las cuentas financieras no se borran: se desactivan.'));
    }

    /** @return BelongsTo<EntidadFinanciera, $this> */
    public function entidad(): BelongsTo
    {
        return $this->belongsTo(EntidadFinanciera::class, 'entidad_id');
    }

    /** @return BelongsTo<CuentaContable, $this> */
    public function cuentaContable(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_contable_id');
    }
}
