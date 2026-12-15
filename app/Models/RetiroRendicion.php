<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Una parte de la rendición de un retiro: dinero devuelto a la caja, imputado a una categoría de gasto o mercadería
 * comprada que entró al inventario (articulo_inventario_id, cantidad y, si se usó en una orden, orden_repuesto_id). Una
 * compra se revierte con otra fila de importe negativo (revierte_id). Inmutable.
 */
class RetiroRendicion extends Model
{
    public const TIPOS = ['devolucion' => 'Devolución a la caja', 'gasto' => 'Gasto'];

    /** Compra de mercadería con el retiro (entra al inventario; no se elige en «Rendir»: la carga quien retiró). */
    public const MERCADERIA = 'mercaderia';

    public const UPDATED_AT = null;

    protected $table = 'retiro_rendiciones';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function retiro(): BelongsTo
    {
        return $this->belongsTo(RetiroCaja::class, 'retiro_id');
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(GastoCategoria::class, 'categoria_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La rendición de un retiro no se modifica.'));
        static::deleting(fn () => throw new LogicException('La rendición de un retiro no se borra.'));
    }
}
