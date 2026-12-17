<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pausa de una orden (App\Support\Ordenes\Pausas). Sin «fin» = sigue en pausa. No se borran. */
class OrdenPausa extends Model
{
    protected $table = 'orden_pausas';

    public const MOTIVOS = [
        'repuesto' => 'Espera repuesto',
        'cliente' => 'Espera respuesta del cliente',
        'desbloqueo' => 'Espera PIN o desbloqueo',
        'otro' => 'Otro motivo',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['inicio' => 'datetime', 'fin' => 'datetime'];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
