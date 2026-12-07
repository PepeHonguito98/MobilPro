<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Etapa 22: quién fijó el valor actual de un dato protegido de la orden, con su nivel de ese momento. */
class OrdenCampoAutoria extends Model
{
    public const CREATED_AT = null;

    protected $table = 'orden_campo_autoria';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['updated_at' => 'datetime'];
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
