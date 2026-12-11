<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * P01 v3: mensaje armado para el cliente desde «Diagnóstico y precio» (equipo, falla, diagnóstico,
 * trabajo, precio, adicional + el texto que se mandó). Estados: preparado → enviado.
 *
 * Un mensaje enviado es lo que se le informó al cliente: no se modifica. Ninguno se borra.
 * Enviarlo NO aprueba el presupuesto ni cambia el estado de la orden.
 */
class OrdenMensajeCliente extends Model
{
    public const ESTADOS = ['preparado' => 'Preparado', 'enviado' => 'Enviado'];

    public const CAMPOS = ['equipo', 'falla', 'diagnostico', 'trabajo', 'precio', 'adicional'];

    protected $table = 'orden_mensajes_cliente';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['contenido' => 'array', 'enviado_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $m) {
            if ($m->getOriginal('estado') === 'enviado') {
                throw new LogicException('Un mensaje ya enviado al cliente no se modifica.');
            }
        });
        static::deleting(fn () => throw new LogicException('Los mensajes al cliente no se borran.'));
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function enviadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enviado_por');
    }
}
