<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Proveedor de repuestos (ej. ITECNICO, CROWN).
 *
 * Un artículo puede tener varios proveedores, cada uno con su propio coste en USDT;
 * esos datos viven en la tabla intermedia articulo_proveedor (ver articulos()).
 * Los proveedores no se borran: se desactivan (activo = false).
 */
class Proveedor extends Model
{
    protected $table = 'proveedores';

    protected $fillable = ['nombre', 'activo'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    /**
     * Artículos que vende este proveedor. Datos extra de la relación (pivot):
     * coste_usdt, referencia (código del proveedor), observaciones y preferido
     * (el proveedor que se muestra en el nombre del artículo).
     */
    public function articulos(): BelongsToMany
    {
        return $this->belongsToMany(ArticuloInventario::class, 'articulo_proveedor')
            ->withPivot(['coste_usdt', 'referencia', 'observaciones', 'preferido'])
            ->withTimestamps();
    }
}
