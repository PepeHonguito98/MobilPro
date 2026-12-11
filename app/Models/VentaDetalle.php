<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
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
        return $this->belongsTo(Venta::class)->withoutGlobalScope(Papelera::ALCANCE);
    }

    /** El artículo (articulos_inventario) o el equipo (equipos_venta) vendido; null en una línea «Otro». */
    public function producto(): ?Model
    {
        if ($this->producto_tipo === 'otro' || $this->producto_id === null) {
            return null;
        }

        return $this->producto_tipo === 'equipo'
            ? EquipoVenta::find($this->producto_id)
            : ArticuloInventario::find($this->producto_id);
    }
}
