<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Registro de accesos a una credencial (quién y cuándo; nunca el dato). Solo se agregan filas. */
class OrdenCredencialAcceso extends Model
{
    public const ACCIONES = [
        'registrar' => 'Registró la credencial',
        'ver' => 'Vio la credencial',
        'eliminar' => 'Eliminó la credencial',
        'eliminar_auto' => 'Credencial eliminada al cerrar la orden',
        'denegado' => 'Intento de acceso rechazado',
    ];

    protected $table = 'orden_credencial_accesos';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('El registro de accesos no se modifica.'));
        static::deleting(fn () => throw new LogicException('El registro de accesos no se borra.'));
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
