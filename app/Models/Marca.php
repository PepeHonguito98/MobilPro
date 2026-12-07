<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Marca del catálogo de dispositivos (SAMSUNG, MOTOROLA, APPLE…), siempre en mayúsculas.
 *
 * importacion_id indica qué importación del catálogo la creó (NULL = creada a mano).
 * Una marca con dispositivos no se puede borrar (la base lo impide).
 */
class Marca extends Model
{
    protected $table = 'marcas';

    protected $fillable = ['nombre'];

    /** Nombre normalizado: sin espacios de más y en mayúsculas, como en el inventario. */
    public static function normalizar(string $nombre): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', ' ', trim($nombre)));
    }

    /** Devuelve la marca con ese nombre, creándola si no existe (nunca la duplica). */
    public static function obtenerOCrear(string $nombre): self
    {
        return self::firstOrCreate(['nombre' => self::normalizar($nombre)]);
    }

    /** Artículos del inventario de esta marca (articulos_inventario.marca_id). */
    public function articulos(): HasMany
    {
        return $this->hasMany(ArticuloInventario::class, 'marca_id');
    }

    /** Dispositivos (modelos de celular) de la marca. */
    public function dispositivos(): HasMany
    {
        return $this->hasMany(Dispositivo::class);
    }
}
