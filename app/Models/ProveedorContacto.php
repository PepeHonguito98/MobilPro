<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Medio de contacto de un proveedor (WhatsApp, teléfono, correo…). Funciona igual que el de un cliente: mismos tipos,
 * misma validación y normalización del número y mismas acciones (abrir WhatsApp, llamar).
 *
 * @property int $proveedor_id
 */
class ProveedorContacto extends ClienteContacto
{
    protected $table = 'proveedor_contactos';

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }
}
