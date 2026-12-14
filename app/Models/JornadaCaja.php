<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Jornada de la caja física (caja, etapa B): una por día. Solo cambian su estado y los datos de la
 * apertura y del cierre; cada cambio queda en jornada_caja_eventos, que no se modifica ni se borra.
 */
class JornadaCaja extends Model
{
    public const ESTADOS = ['abierta' => 'Abierta', 'cerrando' => 'Cierre en curso', 'cerrada' => 'Cerrada'];

    protected $table = 'jornadas_caja';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'fecha' => 'date', 'apertura_at' => 'datetime', 'cierre_iniciado_at' => 'datetime', 'desbloqueado_at' => 'datetime', 'cerrada_at' => 'datetime',
        ];
    }

    public function medios(): HasMany
    {
        return $this->hasMany(JornadaCajaMedio::class, 'jornada_id');
    }

    public function eventos(): HasMany
    {
        return $this->hasMany(JornadaCajaEvento::class, 'jornada_id');
    }

    public function abiertaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'apertura_por');
    }

    public function iniciadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cierre_iniciado_por');
    }

    public function desbloqueadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'desbloqueado_por');
    }

    public function cerradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrada_por');
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new \LogicException('Las jornadas de caja no se borran.'));
    }
}
