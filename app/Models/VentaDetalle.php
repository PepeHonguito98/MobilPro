<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Línea de venta: apunta al artículo o al equipo y guarda descripción y precio históricos. */
class VentaDetalle extends Model
{
    protected $table = 'venta_detalles';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cantidad' => 'integer', 'cantidad_devuelta' => 'integer', 'precio_unitario' => 'decimal:2', 'subtotal' => 'decimal:2'];
    }

    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    /** El artículo (articulos_inventario) o el equipo (equipos_venta) vendido. */
    public function producto(): ?Model
    {
        return $this->producto_tipo === 'equipo'
            ? EquipoVenta::find($this->producto_id)
            : ArticuloInventario::find($this->producto_id);
    }
}
