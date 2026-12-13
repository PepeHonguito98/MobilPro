<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Plantilla de un gasto que se repite (etapa 2). Solo avisa: cada gasto lo confirma una persona. */
class GastoRecurrente extends Model
{
    protected $table = 'gastos_recurrentes';

    public const PERIODICIDADES = ['semanal' => 'Semanal', 'mensual' => 'Mensual', 'bimestral' => 'Bimestral', 'trimestral' => 'Trimestral', 'anual' => 'Anual'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['proxima_fecha' => 'date', 'ultima_fecha' => 'date', 'activo' => 'boolean'];
    }

    /** @return BelongsTo<GastoCategoria, $this> */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(GastoCategoria::class, 'categoria_id');
    }

    /** @return BelongsTo<Proveedor, $this> */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }
}
