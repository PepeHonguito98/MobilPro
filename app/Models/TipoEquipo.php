<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Etapa 22: tipo de equipo configurable (celular, laptop, consola…). La orden guarda la clave. */
class TipoEquipo extends Model
{
    public const IDENTIFICACIONES = ['imei' => 'IMEI', 'serie' => 'Número de serie'];

    protected $table = 'tipos_equipo';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function fallas(): HasMany
    {
        return $this->hasMany(Falla::class, 'tipo_equipo_id')->orderBy('orden')->orderBy('nombre');
    }
}
