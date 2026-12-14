<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Proveedor de repuestos (ej. ITECNICO, CROWN).
 *
 * Un artículo puede tener varios proveedores, cada uno con su propio costo en la moneda del proveedor
 * (moneda: null = peso argentino; si no, el código de una divisa). Ese costo vive en la tabla intermedia
 * articulo_proveedor.coste_usdt (nombre histórico). Los gastos del proveedor (gastos()) se suman en porcentaje.
 * Los proveedores no se borran: se desactivan (activo = false).
 */
class Proveedor extends Model
{
    protected $table = 'proveedores';

    protected $fillable = ['nombre', 'moneda', 'activo'];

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

    /** Gastos en porcentaje (envío, comisiones…), en el orden en que se encadenan. */
    public function gastos(): HasMany
    {
        return $this->hasMany(ProveedorGasto::class)->orderBy('orden')->orderBy('id');
    }
}
