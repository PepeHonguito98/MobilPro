<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Una parte de la rendición de un retiro: dinero devuelto a la caja o imputado a una categoría de gasto. Inmutable. */
class RetiroRendicion extends Model
{
    public const TIPOS = ['devolucion' => 'Devolución a la caja', 'gasto' => 'Gasto'];

    public const UPDATED_AT = null;

    protected $table = 'retiro_rendiciones';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function retiro(): BelongsTo
    {
        return $this->belongsTo(RetiroCaja::class, 'retiro_id');
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(GastoCategoria::class, 'categoria_id');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La rendición de un retiro no se modifica.'));
        static::deleting(fn () => throw new LogicException('La rendición de un retiro no se borra.'));
    }
}
