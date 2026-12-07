<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Categoría de gastos configurable (etapa 19B); cada una tiene su cuenta contable. */
class GastoCategoria extends Model
{
    protected $table = 'gasto_categorias';

    protected $fillable = ['nombre', 'activo', 'orden', 'cuenta_id'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_id');
    }
}
