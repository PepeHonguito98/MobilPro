<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Gasto (etapa 19B): una salida de caja con categoría, proveedor opcional y comprobante
 * opcional. No se edita ni se borra: se anula (y su movimiento de caja se revierte). Solo
 * los datos de la anulación se completan después.
 */
class Gasto extends Model
{
    protected $table = 'gastos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'datetime', 'anulado_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (Gasto $g) {
            $permitidos = ['anulado_at', 'anulado_por', 'anulacion_motivo', 'caja_movimiento_id', 'updated_at'];
            if (array_diff(array_keys($g->getDirty()), $permitidos) !== []) {
                throw new LogicException('Un gasto no se modifica: se anula y se registra de nuevo.');
            }
        });
        static::deleting(fn () => throw new LogicException('Un gasto no se borra: se anula.'));
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(GastoCategoria::class, 'categoria_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por');
    }

    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(CajaMovimiento::class, 'caja_movimiento_id');
    }
}
