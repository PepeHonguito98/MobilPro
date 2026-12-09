<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P01: comprobación opcional que el técnico agrega a una orden. Se marca o desmarca (queda
 * quién y cuándo); no se borra. Nunca impide cerrar la orden.
 */
class OrdenChecklistTecnico extends Model
{
    protected $table = 'orden_checklist_tecnico';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['hecho' => 'boolean', 'hecho_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Las comprobaciones del checklist no se borran.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function marcadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hecho_por');
    }
}
