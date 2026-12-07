<?php

namespace App\Support\Equipos;

use App\Support\Preferencias\PreferenciasVista;

/**
 * Preferencias de la pantalla Equipos para la venta (/panel/equipos), por usuario:
 * vista compacta (predeterminada) o extendida, y columnas de la extendida.
 * "Modelo" es obligatoria; "Acciones" siempre se muestra.
 */
class PreferenciasEquipos extends PreferenciasVista
{
    public const CLAVE = 'equipos';

    public const COLUMNAS = [
        'marca' => 'Marca',
        'modelo' => 'Modelo',
        'condicion' => 'Nuevo / usado',
        'ram' => 'RAM',
        'almacenamiento' => 'Almacenamiento',
        'precio' => 'Precio',
        'stock' => 'Stock',
        'stock_minimo' => 'Mínimo',
        'estado_fisico' => 'Estado físico',
        'bateria' => 'Batería',
        'observaciones' => 'Observaciones',
    ];

    public const OBLIGATORIA = 'modelo';
}
