<?php

namespace App\Models;

use App\Support\Avatar\Papelera;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Cotización de una orden, por versiones. Solo el borrador se edita; una cotización
 * aprobada no se sobrescribe: se crea una versión nueva que la reemplaza.
 */
class OrdenCotizacion extends Model
{
    protected $table = 'orden_cotizaciones';

    public const ESTADOS = [
        'borrador' => 'Borrador',
        'enviada' => 'Enviada al cliente',
        'pendiente' => 'Pendiente de aprobación',
        'aprobada' => 'Aprobada',
        'rechazada' => 'Rechazada',
        'reemplazada' => 'Reemplazada',
    ];

    public const TIPOS_LINEA = ['mano_obra' => 'Mano de obra', 'repuesto' => 'Repuesto', 'insumo' => 'Insumo', 'servicio' => 'Servicio', 'otro' => 'Otro'];

    public const MEDIOS_AUTORIZACION = ['presencial' => 'En persona', 'whatsapp' => 'WhatsApp', 'telefono' => 'Llamada', 'email' => 'Correo', 'otro' => 'Otro'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'vencimiento' => 'date',
            'subtotal' => 'decimal:2',
            'descuento' => 'decimal:2',
            'total' => 'decimal:2',
            'sena' => 'decimal:2',
        ];
    }

    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenReparacion::class, 'orden_id')->withoutGlobalScope(Papelera::ALCANCE);
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(OrdenCotizacionDetalle::class, 'cotizacion_id')->orderBy('id');
    }

    public function autorizacion(): HasOne
    {
        return $this->hasOne(OrdenAutorizacion::class, 'cotizacion_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Aún esperando la respuesta del cliente. */
    public function esperandoRespuesta(): bool
    {
        return in_array($this->estado, ['enviada', 'pendiente'], true);
    }
}
