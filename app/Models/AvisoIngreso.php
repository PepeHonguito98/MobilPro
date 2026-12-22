<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** K1: cliente anotado para que le avisen cuando entre mercadería o un equipo (App\Support\Clientes\AvisosIngreso). */
class AvisoIngreso extends Model
{
    public const TIPOS = ['general' => 'Cualquier ingreso', 'articulo' => 'Un artículo', 'equipo' => 'Un modelo de equipo'];

    public const ESTADOS = ['esperando' => 'Esperando', 'llego' => 'Llegó: falta avisarle', 'avisado' => 'Avisado', 'cancelado' => 'Cancelado'];

    protected $table = 'avisos_ingreso';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['llego_at' => 'datetime', 'avisado_at' => 'datetime'];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class)->withTrashed();
    }

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(ArticuloInventario::class, 'articulo_inventario_id');
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }
}
