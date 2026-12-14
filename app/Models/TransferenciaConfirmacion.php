<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Si una transferencia cobrada ya llegó a la cuenta o llega más tarde (App\Support\Finanzas\Transferencias). */
class TransferenciaConfirmacion extends Model
{
    protected $table = 'transferencias_confirmacion';

    public const ESTADOS = ['llego' => 'Llegó al cobrar', 'pendiente' => 'Sin confirmar', 'confirmada' => 'Confirmada', 'no_llego' => 'No llegó'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['confirmada_at' => 'datetime'];
    }

    /** @return BelongsTo<CajaMovimiento, $this> */
    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(CajaMovimiento::class, 'caja_movimiento_id');
    }
}
