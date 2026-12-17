<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Carga de stock propuesta por Clini. Mueve stock o deuda recién cuando una persona la confirma (App\Support\Clini\Cargas). */
class CliniCarga extends Model
{
    public const ESTADOS = ['borrador' => 'Sin confirmar', 'confirmada' => 'Confirmada', 'descartada' => 'Descartada', 'revertida' => 'Revertida'];

    public const DESTINOS = ['compra' => 'Compra a proveedor', 'ingreso' => 'Solo ingreso de stock'];

    protected $table = 'clini_cargas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['confirmada_at' => 'datetime', 'revertida_at' => 'datetime'];
    }

    public function renglones(): HasMany
    {
        return $this->hasMany(CliniRenglon::class, 'carga_id')->orderBy('orden')->orderBy('id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }
}
