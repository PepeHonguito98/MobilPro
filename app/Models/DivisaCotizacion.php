<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un valor de una divisa en pesos, vigente desde una fecha. Un valor nuevo no pisa el anterior: se agrega. */
class DivisaCotizacion extends Model
{
    protected $table = 'divisa_cotizaciones';

    protected $fillable = ['divisa_id', 'valor', 'vigente_desde', 'registrada_por', 'nota'];

    protected function casts(): array
    {
        return ['vigente_desde' => 'date'];
    }

    public function divisa(): BelongsTo
    {
        return $this->belongsTo(Divisa::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por');
    }
}
