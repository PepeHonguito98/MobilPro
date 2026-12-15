<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Foto opcional de un artículo del inventario, guardada en el disco privado (ver FotosArticulo).
 *
 * @property int $id
 * @property int $articulo_inventario_id
 * @property string $ruta
 * @property string $nombre_original
 * @property string $mime
 * @property int $orden
 * @property bool $principal
 */
class ArticuloFoto extends Model
{
    protected $table = 'articulo_fotos';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['principal' => 'boolean', 'orden' => 'integer', 'tamano' => 'integer'];
    }
}
