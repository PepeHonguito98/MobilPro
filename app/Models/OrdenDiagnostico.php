<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Versión del diagnóstico técnico (la más reciente es la vigente). No modifica la falla declarada. */
class OrdenDiagnostico extends Model
{
    protected $table = 'orden_diagnosticos';

    protected $guarded = ['id'];

    public function tecnico(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tecnico_id');
    }
}
