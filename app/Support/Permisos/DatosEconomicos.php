<?php

namespace App\Support\Permisos;

use App\Models\User;

/**
 * Protección de información económica (etapa 16B). Los importes se quitan en el servidor,
 * antes de armar la respuesta: lo que no se envía no se puede ver ni con las herramientas
 * del navegador. El frontend solo adapta la pantalla.
 *
 * - "inventario.precios": precios de venta de módulos y equipos (inventario, equipos,
 *   buscador de productos).
 * - "ordenes.importes": precio informado, presupuestos, pagos, saldos e importes de entrega
 *   de las órdenes (listado, ficha, comprobantes y alta).
 *
 * El técnico ve los importes de la orden, no los del inventario; el asistente, ninguno de los dos.
 */
final class DatosEconomicos
{
    public static function verPrecios(?User $usuario): bool
    {
        return (bool) $usuario?->can('inventario.precios');
    }

    public static function verImportes(?User $usuario): bool
    {
        return (bool) $usuario?->can('ordenes.importes');
    }

    /** ¿La pantalla muestra precios? Como verPrecios(), pero respeta la vista de trabajo elegida. */
    public static function mostrarPrecios(?User $usuario): bool
    {
        return VistaPreviaRol::muestra($usuario, 'inventario.precios');
    }

    /** ¿La pantalla muestra costo y ganancia de los módulos? Respeta la vista de trabajo elegida. */
    public static function mostrarCostos(?User $usuario): bool
    {
        return VistaPreviaRol::muestra($usuario, 'inventario.costos');
    }

    /** ¿La pantalla muestra importes de órdenes? Como verImportes(), pero respeta la vista de trabajo elegida. */
    public static function mostrarImportes(?User $usuario): bool
    {
        return VistaPreviaRol::muestra($usuario, 'ordenes.importes');
    }

    /**
     * Quita una columna de las preferencias de una tabla (disponibles y visibles), para que
     * no aparezca ni se pueda elegir.
     *
     * @param  array{disponibles: iterable, obligatoria: string, visibles: list<string>}  $columnas
     */
    public static function sinColumna(array $columnas, string $clave): array
    {
        $columnas['disponibles'] = collect($columnas['disponibles'])->reject(fn ($c) => ($c['clave'] ?? null) === $clave)->values();
        $columnas['visibles'] = array_values(array_filter($columnas['visibles'], fn ($c) => $c !== $clave));

        return $columnas;
    }
}
