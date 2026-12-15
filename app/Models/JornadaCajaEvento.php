<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Historial de una jornada de caja: quién abrió, inició el cierre, desbloqueó, cerró, reabrió o concilió. Inmutable. */
class JornadaCajaEvento extends Model
{
    public const ACCIONES = [
        'apertura' => 'Apertura', 'inicio_cierre' => 'Inicio del cierre (caja bloqueada)', 'desbloqueo' => 'Desbloqueo',
        'cierre' => 'Cierre', 'reapertura' => 'Reapertura del día', 'conciliacion' => 'Conciliación de un medio',
        'apertura_anulada' => 'Apertura anulada', 'cierre_cancelado' => 'Cierre cancelado',
    ];

    public const UPDATED_AT = null;

    protected $table = 'jornada_caja_eventos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['datos' => 'array', 'created_at' => 'datetime'];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El historial de la caja no se modifica.'));
        static::deleting(fn () => throw new LogicException('El historial de la caja no se borra.'));
    }
}
