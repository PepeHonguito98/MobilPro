<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use App\Support\Finanzas\Caja;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Movimiento de dinero (etapa 17A): entra o sale plata, con su medio de pago. No se edita
 * ni se borra: una corrección es otra fila (tipo "reversion") que apunta a la original.
 */
class CajaMovimiento extends Model
{
    protected $table = 'caja_movimientos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fecha' => 'datetime', 'historico' => 'boolean', 'sentido' => 'integer'];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function autorizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autorizado_por');
    }

    public function origen(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScopes([Papelera::ALCANCE]);
    }

    public function revertido(): BelongsTo
    {
        return $this->belongsTo(self::class, 'revierte_id');
    }

    public function reversion(): HasOne
    {
        return $this->hasOne(self::class, 'revierte_id');
    }

    /** Vigente, revertido (tiene reversión) o reversión. */
    public function estado(): string
    {
        if ($this->tipo === 'reversion') {
            return 'reversion';
        }

        return $this->relationLoaded('reversion') ? ($this->reversion ? 'revertido' : 'vigente') : ($this->reversion()->exists() ? 'revertido' : 'vigente');
    }

    public function textoTipo(): string
    {
        return Caja::TIPOS[$this->tipo]['texto'] ?? $this->tipo;
    }

    protected static function booted(): void
    {
        // Libro de solo agregar: una vez guardado no cambia ni se borra.
        static::updating(fn () => throw new \LogicException('Los movimientos de caja no se modifican: registrá una reversión.'));
        static::deleting(fn () => throw new \LogicException('Los movimientos de caja no se borran: registrá una reversión.'));
    }
}
