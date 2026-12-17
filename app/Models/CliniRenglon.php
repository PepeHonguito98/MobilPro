<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Renglón de una carga de Clini: lo leído, el artículo al que corresponde, la cantidad y el costo por unidad. */
class CliniRenglon extends Model
{
    protected $table = 'clini_renglones';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['leido' => 'array', 'candidatos' => 'array', 'cantidad' => 'integer'];
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }
}
