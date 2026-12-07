<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Cuenta del plan de cuentas (etapa 19E). Las de sistema no se desactivan. */
class CuentaContable extends Model
{
    protected $table = 'cuentas_contables';

    public const TIPOS = ['activo' => 'Activo', 'pasivo' => 'Pasivo', 'patrimonio' => 'Patrimonio neto', 'ingreso' => 'Ingresos', 'egreso' => 'Egresos'];

    protected $fillable = ['codigo', 'nombre', 'tipo', 'imputable', 'activa', 'sistema', 'clave'];

    protected function casts(): array
    {
        return ['imputable' => 'boolean', 'activa' => 'boolean', 'sistema' => 'boolean'];
    }

    /** Saldo «natural»: deudor para activo y egreso, acreedor para el resto. */
    public static function deudora(string $tipo): bool
    {
        return in_array($tipo, ['activo', 'egreso'], true);
    }
}
