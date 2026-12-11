<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Venta (etapa 12). Se confirma con App\Support\Ventas\RegistroVentas: descuenta stock,
 * registra movimientos y, con cliente, el cargo y los pagos en la cuenta corriente.
 * No se borra: se anula (con motivo) o se devuelve en parte.
 */
class Venta extends Model
{
    protected $table = 'ventas';

    public const ESTADOS = ['pagada' => 'Pagada', 'pendiente' => 'Pendiente de pago', 'anulada' => 'Anulada'];

    public const MEDIOS_PAGO = ['efectivo' => 'Efectivo', 'transferencia' => 'Transferencia', 'tarjeta' => 'Tarjeta', 'otro' => 'Otro'];

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // MODO AVATAR: lo que está en la papelera no se ve ni se opera.
        static::addGlobalScope(Papelera::ALCANCE, Papelera::alcance());
    }

    protected function casts(): array
    {
        return [
            'fecha' => 'datetime',
            'anulada_at' => 'datetime',
            'subtotal' => 'decimal:2',
            'descuento' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class)->withTrashed();
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function anuladaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulada_por');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(VentaDetalle::class)->orderBy('id');
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(VentaPago::class)->orderBy('id');
    }

    public function devoluciones(): HasMany
    {
        return $this->hasMany(VentaDevolucion::class)->orderBy('id');
    }

    public function movimientosStock(): MorphMany
    {
        return $this->morphMany(InventarioMovimiento::class, 'origen');
    }
}
