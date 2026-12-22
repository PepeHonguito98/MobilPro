<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** D2: repuesto apartado para devolver al proveedor por garantía (App\Support\Inventario\GarantiasProveedor). */
class GarantiaProveedor extends Model
{
    public const ORIGENES = ['inventario' => 'Del inventario', 'orden' => 'De una orden', 'venta' => 'De una devolución de venta'];

    public const ESTADOS = ['apartado' => 'Para devolver al proveedor', 'repuesto' => 'Lo repuso', 'nota_credito' => 'Nota de crédito', 'rechazado' => 'Rechazada'];

    protected $table = 'garantias_proveedor';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cantidad' => 'integer', 'resuelto_at' => 'datetime'];
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id');
    }
}
