<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Historial de asignación de técnicos a una orden (etapa 17A/17B). Solo se agregan filas. */
class OrdenAsignacion extends Model
{
    protected $table = 'orden_asignaciones';

    public const UPDATED_AT = null;

    public const ACCIONES = ['asignar' => 'Asignó', 'tomar' => 'Tomó', 'liberar' => 'Liberó', 'quitar' => 'Quitó la asignación', 'traspasar' => 'Pasó la orden'];

    protected $guarded = ['id'];

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function tecnico(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tecnico_id');
    }

    public function tecnicoAnterior(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tecnico_anterior_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
