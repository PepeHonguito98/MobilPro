<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

/** Tipo de trabajo / falla principal (lista configurable desde Ajustes). */
class TipoTrabajo extends Model
{
    protected $table = 'tipos_trabajo';

    protected $guarded = ['id'];

    /** Grupos del alta de órdenes (etapa 15), en este orden. «Humedad» va primero y destacado. */
    public const GRUPOS = ['humedad' => 'Daño por humedad', 'hardware' => 'Hardware', 'software' => 'Software', 'generales' => 'Generales'];

    /**
     * Tipos que piden una aclaración al elegirlos (se guarda en orden_tipo_trabajo.detalle).
     * backup: opciones fijas; paso y virus: texto libre corto.
     */
    public const DETALLES = [
        'backup' => ['texto' => '¿Qué información?', 'opciones' => ['toda' => 'Toda la información', 'fotos' => 'Solamente fotos']],
        'paso' => ['texto' => 'Alcance de la transferencia', 'opciones' => null],
        'virus' => ['texto' => 'Observaciones', 'opciones' => null],
        // P01d: «Otro» pide el trabajo concreto («Cambio de FPC»). Es la descripción principal.
        'otro' => ['texto' => 'Detallar trabajo a realizar', 'opciones' => null],
    ];

    /**
     * P01d: clave de aclaración del tipo. «Otro» se reconoce por su nombre (no se cambia el
     * registro ni su id: las estadísticas por tipo siguen igual).
     */
    public static function claveDetalle(string $nombre, ?string $detalle): ?string
    {
        return $detalle ?? (self::esOtro($nombre) ? 'otro' : null);
    }

    public static function esOtro(string $nombre): bool
    {
        return Str::lower(Str::ascii(trim($nombre))) === 'otro';
    }

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'orden' => 'integer'];
    }

    public function ordenes(): BelongsToMany
    {
        return $this->belongsToMany(OrdenReparacion::class, 'orden_tipo_trabajo', 'tipo_trabajo_id', 'orden_id');
    }

    public function scopeActivos(Builder $q): Builder
    {
        return $q->where('activo', true)->orderBy('orden')->orderBy('nombre');
    }

    /** «Backup de información (Solamente fotos)». */
    public function nombreConDetalle(?string $detalle): string
    {
        if ($detalle === null || $detalle === '') {
            return $this->nombre;
        }
        if (self::esOtro($this->nombre)) {
            return $detalle; // «Cambio de FPC», no «Otro (Cambio de FPC)»
        }
        $texto = self::DETALLES[$this->detalle]['opciones'][$detalle] ?? $detalle;

        return "{$this->nombre} ({$texto})";
    }
}
