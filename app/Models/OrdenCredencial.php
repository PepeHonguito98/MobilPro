<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Credencial temporal de desbloqueo de un equipo. "valor" se cifra con la APP_KEY
 * (cast "encrypted") y está oculto: nunca sale en toArray()/JSON ni en props de
 * Inertia. Solo App\Support\Ordenes\CredencialesEquipo::revelar() lo devuelve.
 */
class OrdenCredencial extends Model
{
    public const METODOS = ['pin' => 'PIN', 'patron' => 'Patrón', 'contrasena' => 'Contraseña'];

    protected $table = 'orden_credenciales';

    protected $guarded = ['id'];

    protected $hidden = ['valor'];

    protected function casts(): array
    {
        return ['valor' => 'encrypted', 'consentimiento' => 'boolean', 'eliminada_at' => 'datetime'];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por');
    }

    public function disponible(): bool
    {
        return $this->eliminada_at === null && $this->getRawOriginal('valor') !== null;
    }
}
