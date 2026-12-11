<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Repuesto usado en una orden. Si viene del inventario, al registrarlo se descuenta el
 * stock (una sola vez); al devolverlo se reintegra con un movimiento inverso.
 */
class OrdenRepuesto extends Model
{
    protected $table = 'orden_repuestos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['precio_unitario' => 'decimal:2', 'devuelto_at' => 'datetime', 'cantidad' => 'integer'];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }

    /** Complemento P01: proveedor del repuesto (opcional; del registro general de proveedores). */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
