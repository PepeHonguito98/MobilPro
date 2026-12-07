<?php

namespace App\Support\Dispositivos;

use App\Support\Preferencias\PreferenciasVista;

/**
 * Preferencias de la pantalla Dispositivos (/panel/dispositivos), por usuario:
 *
 * - vista: "compacta" (predeterminada; estado del stock comercial, modelo y precio)
 *   o "extendida" (tabla técnica del catálogo).
 * - columnas: columnas visibles de la vista extendida ("Configuración de tabla").
 *   "Modelo comercial" es obligatoria; "Acciones" (Editar) siempre se muestra.
 *
 * Se guardan en users.preferencias["vistas"]["dispositivos"] y
 * users.preferencias["columnas"]["dispositivos"] (ver PreferenciasVista).
 */
class PreferenciasDispositivos extends PreferenciasVista
{
    public const CLAVE = 'dispositivos';

    public const COLUMNAS = [
        'marca' => 'Marca',
        'modelo' => 'Modelo comercial (y año)',
        'codigos' => 'Códigos técnicos',
        'articulos' => 'Artículos',
        'estado' => 'Estado (activo/inactivo)',
    ];

    public const OBLIGATORIA = 'modelo';
}
