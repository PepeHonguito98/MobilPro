<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Intervención hecha en MODO AVATAR (una fila por campo). Vive en la base del entorno en que se
 * hizo: las de DEMO no se mezclan con las de PRODUCCIÓN. No se modifica ni se borra.
 */
class AvatarIntervencion extends Model
{
    public const UPDATED_AT = null;

    public const OPERACIONES = [
        'editar' => 'Modificación',
        'estado' => 'Cambio de estado',
        'importe' => 'Cambio de importe',
        'reversion' => 'Reversión',
        'eliminar' => 'Envío a la papelera',
        'restaurar' => 'Recuperación de la papelera',
        'cobro' => 'Corrección de cobro',
        'cobro_huerfano' => 'Reversión de cobro de orden eliminada',
        'gasto_editar' => 'Modificación de gasto',
        'gasto_anular' => 'Anulación de gasto',
        'gasto_recuperar' => 'Recuperación de gasto',
        'caja_eliminar' => 'Eliminación de movimiento de caja',
        'caja_recuperar' => 'Recuperación de movimiento de caja',
        'caja_cuenta' => 'Cambio de cuenta de un movimiento de caja',
        'cuenta_eliminar' => 'Eliminación de cuenta financiera',
        'cuenta_tipo' => 'Cambio de tipo y medio de cuenta financiera',
        'cuenta_desactivar' => 'Desactivación de cuenta con saldo',
        'socio_eliminar' => 'Eliminación de socio',
        'entidad_eliminar' => 'Eliminación de entidad financiera',
        'divisa_eliminar' => 'Eliminación de divisa',
        'cotizacion_eliminar' => 'Eliminación de un valor de divisa',
        'conteo_deshacer' => 'Conteo de recuento deshecho',
        'recuento_eliminar' => 'Eliminación de recuento de stock',
        'proveedor_eliminar' => 'Eliminación de proveedor',
        'usuario_eliminar' => 'Eliminación de usuario',
        'persona_eliminar' => 'Eliminación de una persona del personal',
        'horas_editar' => 'Modificación de horas trabajadas',
        'horas_eliminar' => 'Eliminación de horas trabajadas',
        'costo_editar' => 'Modificación de costo laboral',
        'modulo_importe' => 'Cambio de importe de un módulo por reponer',
        'clini_reabrir' => 'Corrección de una carga de Clini',
        'clini_eliminar' => 'Eliminación de una carga de Clini',
        'pedido_importador_reabrir' => 'Corrección de un pedido a importador',
        'pedido_importador_eliminar' => 'Eliminación de un pedido a importador',
    ];

    protected $table = 'avatar_intervenciones';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['anterior' => 'array', 'nuevo' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Las intervenciones del MODO AVATAR no se modifican.'));
        static::deleting(fn () => throw new LogicException('Las intervenciones del MODO AVATAR no se borran.'));
    }
}
