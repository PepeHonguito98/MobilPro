<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Movimiento de la cuenta corriente de un cliente (libro de movimientos).
 *
 * importe siempre positivo; signo +1 = a favor del cliente, −1 = deuda.
 * Saldo = SUM(importe × signo): positivo = dinero a favor, negativo = deuda.
 *
 * Inmutable: una vez registrado no se edita ni se borra (también lo impide un trigger
 * en la base). Los errores se corrigen con una reversión o un ajuste.
 * Se registra siempre con App\Support\Clientes\CuentaCorriente (transacción y bloqueo).
 *
 * @property int $id
 * @property int $cliente_id
 * @property string $tipo
 * @property string $importe
 * @property int $signo
 * @property Carbon $fecha
 * @property string $concepto
 * @property string|null $observaciones
 * @property int $user_id
 * @property int|null $movimiento_revertido_id
 */
class ClienteMovimiento extends Model
{
    protected $table = 'cliente_movimientos';

    /**
     * Tipos y su efecto en el saldo. Ajuste y reversión no tienen signo fijo:
     * el ajuste lo elige el usuario y la reversión es el opuesto del original.
     */
    public const TIPOS = [
        'credito' => ['texto' => 'Dinero a favor', 'signo' => 1],
        'cargo' => ['texto' => 'Deuda o cargo', 'signo' => -1],
        'pago' => ['texto' => 'Pago de deuda', 'signo' => 1],
        'devolucion' => ['texto' => 'Devolución al cliente', 'signo' => -1],
        'ajuste' => ['texto' => 'Ajuste', 'signo' => null],
        'reversion' => ['texto' => 'Reversión', 'signo' => null],
        // Etapa 22: saldo a favor aplicado a una venta (par +/−: no cambia el saldo total).
        'aplicacion' => ['texto' => 'Saldo aplicado', 'signo' => null],
    ];

    /** Tipos que se cargan a mano desde la ficha (la reversión tiene su propia acción). */
    public const MANUALES = ['credito', 'cargo', 'pago', 'devolucion', 'ajuste'];

    protected $fillable = ['tipo', 'importe', 'signo', 'fecha', 'concepto', 'observaciones'];

    protected function casts(): array
    {
        return [
            'importe' => 'decimal:2',
            'signo' => 'integer',
            'fecha' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Los movimientos de cuenta corriente no se modifican: registrá una reversión o un ajuste.'));
        static::deleting(fn () => throw new LogicException('Los movimientos de cuenta corriente no se borran: registrá una reversión o un ajuste.'));
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class)->withTrashed();
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Movimiento que esta reversión anula. */
    public function revertido(): BelongsTo
    {
        return $this->belongsTo(self::class, 'movimiento_revertido_id');
    }

    /** Reversión que anuló este movimiento (si la hay). */
    public function reversion(): HasOne
    {
        return $this->hasOne(self::class, 'movimiento_revertido_id');
    }

    /** Operación de origen (futuras ventas, reparaciones…). NULL = registro manual. */
    public function origen(): MorphTo
    {
        return $this->morphTo()->withoutGlobalScopes([Papelera::ALCANCE]);
    }

    public static function textoTipo(string $tipo): string
    {
        return self::TIPOS[$tipo]['texto'] ?? $tipo;
    }
}
