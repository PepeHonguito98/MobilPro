<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Código técnico de un dispositivo (ej. "SM-A135F" para el Galaxy A13).
 *
 * Sirve para identificar y buscar el equipo; no se muestra en el nombre del artículo.
 * Cada código es único en todo el catálogo: pertenece a un solo dispositivo.
 *
 * Columnas de trazabilidad (migración 2026_12_03_120000):
 * tipo (tecnico | codename), region (solo si la fuente la informa),
 * fuente, fuente_ref (fila de origen), fecha_fuente e importacion_id.
 */
class DispositivoCodigo extends Model
{
    protected $table = 'dispositivo_codigos';

    protected $fillable = ['dispositivo_id', 'codigo'];

    /** "sm-a135f " → "SM-A135F" */
    public static function normalizar(string $codigo): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', $codigo));
    }

    /** Al asignar un código, se guarda normalizado automáticamente. */
    protected function codigo(): Attribute
    {
        return Attribute::make(set: fn (string $valor) => self::normalizar($valor));
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }
}
