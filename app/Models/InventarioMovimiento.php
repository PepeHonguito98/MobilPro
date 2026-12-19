<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * Movimiento de stock (módulos o equipos). Inmutable: los errores se corrigen con un
 * movimiento inverso. Se crea siempre con App\Support\Inventario\Stock (o el registro
 * automático de cambios manuales de los formularios).
 */
class InventarioMovimiento extends Model
{
    protected $table = 'inventario_movimientos';

    public const TIPOS = [
        'venta' => 'Venta',
        'anulacion_venta' => 'Anulación de venta',
        'devolucion_venta' => 'Devolución de venta',
        'uso_reparacion' => 'Uso en reparación',
        'devolucion_reparacion' => 'Devolución de repuesto',
        'ajuste_manual' => 'Ajuste manual',
        'ingreso_mercaderia' => 'Ingreso de mercadería',
        'reversion_compra' => 'Reversión de compra',
        'recuento' => 'Ajuste por recuento',
        // Stock por proveedor: unidades que pasan de un proveedor a otro (una salida y una entrada; el total no cambia).
        'cambio_proveedor' => 'Cambio de proveedor',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cantidad' => 'integer', 'stock_anterior' => 'integer', 'stock_posterior' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los movimientos de inventario no se modifican.'));
        static::deleting(fn () => throw new LogicException('Los movimientos de inventario no se borran.'));
    }

    public function inventariable(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScopes([Papelera::ALCANCE]);
    }

    public function origen(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScopes([Papelera::ALCANCE]);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
