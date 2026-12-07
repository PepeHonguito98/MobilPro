<?php

namespace App\Models;

use App\Support\Simulacion\Tiempo\UsaHoraReal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** Evento del simulador (base de demostración). */
class SimulacionEvento extends Model
{
    use UsaHoraReal;

    protected $table = 'simulacion_eventos';

    protected $connection = 'demo';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['hora' => 'datetime'];
    }

    public function sujeto(): MorphTo
    {
        return $this->morphTo();
    }
}
