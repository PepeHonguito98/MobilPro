<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tramo de trabajo efectivo sobre una orden (etapa 17D). Fin vacío = cronómetro corriendo. */
class OrdenTiempo extends Model
{
    protected $table = 'orden_tiempos';

    protected $fillable = ['orden_id', 'user_id', 'estado_orden', 'inicio', 'fin', 'cierre', 'segundos'];

    protected function casts(): array
    {
        return ['inicio' => 'datetime', 'fin' => 'datetime', 'segundos' => 'integer'];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Segundos del tramo (si sigue corriendo, hasta ahora). */
    public function duracion(): int
    {
        return $this->segundos ?? max(0, (int) $this->inicio->diffInSeconds($this->fin ?? now(), true));
    }
}
