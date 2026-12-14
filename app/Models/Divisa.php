<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Divisa con su valor en pesos argentinos (la moneda principal). No se borra: se desactiva (solo el MODO AVATAR la
 * elimina, con su historial).
 */
class Divisa extends Model
{
    protected $table = 'divisas';

    protected $fillable = ['codigo', 'nombre', 'simbolo', 'activa'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    /** Historial de valores, del más reciente al más antiguo. */
    public function cotizaciones(): HasMany
    {
        return $this->hasMany(DivisaCotizacion::class)->orderByDesc('vigente_desde')->orderByDesc('id');
    }
}
