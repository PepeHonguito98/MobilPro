<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Retiro de efectivo de la caja hecho por una persona del personal (caja, etapa B). Sale de la caja
 * contra «Fondos a rendir» hasta que un socio lo rinde (devolución o gasto). No se borra: se anula
 * con la reversión de su salida de caja.
 */
class RetiroCaja extends Model
{
    protected $table = 'retiros_caja';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'datetime', 'rendido_at' => 'datetime', 'anulado_at' => 'datetime'];
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function movimiento(): BelongsTo
    {
        return $this->belongsTo(CajaMovimiento::class, 'caja_movimiento_id');
    }

    public function rendiciones(): HasMany
    {
        return $this->hasMany(RetiroRendicion::class, 'retiro_id');
    }

    public function estado(): string
    {
        return match (true) {
            $this->anulado_at !== null => 'anulado',
            $this->rendido_at !== null => 'rendido',
            default => 'pendiente',
        };
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Los retiros de caja no se borran: se anulan.'));
    }
}
