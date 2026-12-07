<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;

/**
 * Columna "Modelos técnicos" del listado de módulos:
 * los códigos técnicos (dispositivo_codigos con tipo = 'tecnico') de los
 * dispositivos COMPATIBLES con el artículo, por ejemplo
 *   "SM-A135F / SM-A135M / SM-A135N"
 *
 * - Solo de los dispositivos relacionados con el artículo (articulo_dispositivo).
 * - Nunca codenames (tipo = 'codename') ni códigos inventados.
 * - Sin repetidos; en el mismo orden que los modelos del nombre (los que coinciden
 *   con la búsqueda primero) y, dentro de cada modelo, en orden natural.
 * - Se calcula en cada consulta: si cambian las compatibilidades o los códigos
 *   del catálogo, la columna cambia sola. Sin códigos → lista vacía (la tabla muestra "—").
 *
 * Requiere el artículo con `dispositivos.codigos` cargado.
 */
class CodigosTecnicos
{
    public const TIPO = 'tecnico';

    /**
     * @param  list<int>  $ordenDispositivos  ids de dispositivos en el orden del nombre
     * @return list<string>
     */
    public static function de(ArticuloInventario $articulo, array $ordenDispositivos = []): array
    {
        $posicion = array_flip($ordenDispositivos);

        $codigos = [];
        foreach ($articulo->dispositivos->sortBy(fn ($d) => $posicion[$d->id] ?? PHP_INT_MAX) as $dispositivo) {
            $propios = $dispositivo->codigos
                ->filter(fn ($c) => ($c->tipo ?? self::TIPO) === self::TIPO)
                ->pluck('codigo')
                ->all();
            natcasesort($propios);
            array_push($codigos, ...$propios);
        }

        return array_values(array_unique($codigos));
    }
}
