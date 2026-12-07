<?php

namespace App\Support\Inventario;

/**
 * Dirección de vuelta al listado de inventario después de crear o editar un artículo.
 *
 * El listado manda su propia URL (con búsqueda, filtros, orden y página) en el
 * parámetro "volver", por ejemplo "/panel/inventario?buscar=a13&page=2".
 * Al guardar, se vuelve exactamente ahí.
 *
 * Seguridad: solo se aceptan direcciones RELATIVAS del listado de inventario.
 * Cualquier otra cosa ("https://otro-sitio", "//otro-sitio", "/panel/usuarios")
 * se reemplaza por el listado sin filtros. Así nadie puede armar un enlace que,
 * al guardar, mande al usuario a otra página (redirección abierta).
 */
class RetornoInventario
{
    /**
     * Devuelve una dirección segura del listado (relativa), o el listado sin filtros.
     * $ruta = listado de destino (también sirve para /panel/equipos).
     */
    public static function seguro(?string $volver, string $ruta = 'panel.inventario'): string
    {
        $listado = parse_url(route($ruta), PHP_URL_PATH); // "/panel/inventario"

        if ($volver === null || $volver === '' || preg_match('/[\x00-\x1F\\\\]/', $volver)) {
            return $listado;
        }

        $partes = parse_url($volver);

        // Sin esquema ni host (o sea, relativa) y con la ruta exacta del listado.
        $esListado = $partes !== false
            && ! isset($partes['scheme'])
            && ! isset($partes['host'])
            && ($partes['path'] ?? '') === $listado;

        if (! $esListado) {
            return $listado;
        }

        return isset($partes['query']) ? "{$listado}?{$partes['query']}" : $listado;
    }
}
