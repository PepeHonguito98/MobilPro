<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/** Movimiento de la cuenta de un proveedor (etapa 19D). Inmutable: se corrige revirtiéndolo. */
class ProveedorMovimiento extends Model
{
    protected $table = 'proveedor_movimientos';

    public const UPDATED_AT = null;

    public const TIPOS = [
        'compra' => ['texto' => 'Compra', 'efecto' => 1],
        'pago' => ['texto' => 'Pago', 'efecto' => -1],
        'devolucion' => ['texto' => 'Devolución de mercadería', 'efecto' => -1],
        'nota_credito' => ['texto' => 'Nota de crédito', 'efecto' => -1],
        'reversion' => ['texto' => 'Reversión', 'efecto' => null],
    ];

    public const COMPROBANTES = ['factura' => 'Factura', 'remito' => 'Remito', 'recibo' => 'Recibo', 'otro' => 'Otro'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'datetime', 'vencimiento' => 'date', 'lineas' => 'array', 'efecto' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un movimiento de proveedor no se modifica: se revierte.'));
        static::deleting(fn () => throw new LogicException('Un movimiento de proveedor no se borra: se revierte.'));
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function reversion(): HasOne
    {
        return $this->hasOne(self::class, 'revierte_id');
    }
}
