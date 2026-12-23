<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un producto de una lista de la competencia, con su precio y el artículo nuestro con el que se compara. */
class PrecioCompetencia extends Model
{
    protected $table = 'precios_competencia';

    protected $guarded = ['id'];

    public const COINCIDENCIAS = ['encontrado' => 'Encontrado', 'dudoso' => 'A revisar', 'nuevo' => 'No lo tenemos', 'manual' => 'Elegido a mano'];

    protected function casts(): array
    {
        return ['precio' => 'decimal:2'];
    }

    public function lista(): BelongsTo
    {
        return $this->belongsTo(ListaCompetencia::class, 'lista_id');
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }
}
