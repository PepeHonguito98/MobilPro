<?php

namespace App\Support\Inventario;

use App\Models\User;

/**
 * Columnas del listado de módulos (/panel/inventario) que el usuario puede
 * mostrar u ocultar con el menú "Columnas visibles".
 *
 * - "articulo" (el nombre) es obligatoria: siempre se muestra.
 * - "Acciones" (Editar) no es configurable: siempre se muestra.
 * - Ocultar una columna solo cambia la vista; nunca toca los datos.
 *
 * La elección se guarda en users.preferencias["columnas"]["inventario"]
 * para que se recuerde en próximas visitas (y desde cualquier equipo).
 */
class ColumnasInventario
{
    /** Clave => título, en el orden en que aparecen en la tabla. */
    public const COLUMNAS = [
        'articulo' => 'Artículo',
        'modelos_tecnicos' => 'Modelos técnicos',
        'precio' => 'Precio',
        'costo' => 'Costo',
        'ganancia' => 'Ganancia',
        'stock' => 'Stock',
        'stock_minimo' => 'Mínimo',
        'en_camino' => 'En camino',
        'estado' => 'Estado',
        'proveedor' => 'Proveedor',
        'calidad' => 'Calidad',
        'marco' => 'Marco',
        'color' => 'Color',
    ];

    /**
     * Columnas que exigen una capacidad. Sin ella el servidor no envía sus datos y el menú las muestra bloqueadas.
     */
    public const BLOQUEADAS = ['costo' => 'inventario.costos', 'ganancia' => 'inventario.costos'];

    /** Siempre visibles (no se pueden ocultar) para quien ve costos; sin la capacidad, bloqueadas. */
    public const FIJAS_CON_COSTOS = ['costo', 'ganancia'];

    /** Siempre visible (identifica el artículo). */
    public const OBLIGATORIA = 'articulo';

    /**
     * Visibles si el usuario todavía no eligió. Proveedor, calidad, marco y color
     * ya forman parte del nombre, por eso empiezan ocultas.
     */
    public const PREDETERMINADAS = ['articulo', 'modelos_tecnicos', 'precio', 'stock', 'stock_minimo', 'en_camino', 'estado'];

    /** @return list<string> columnas visibles del usuario (o las predeterminadas) */
    public static function de(?User $usuario): array
    {
        $guardadas = $usuario?->preferencias['columnas']['inventario'] ?? null;

        return is_array($guardadas) ? self::limpiar($guardadas) : self::PREDETERMINADAS;
    }

    /**
     * Columnas que se muestran: con costos, las elegidas más costo y ganancia (fijas); sin costos, sin las bloqueadas.
     *
     * @return list<string>
     */
    public static function visibles(?User $usuario, bool $verCostos): array
    {
        return $verCostos
            ? self::limpiar([...self::de($usuario), ...self::FIJAS_CON_COSTOS])
            : array_values(array_diff(self::de($usuario), array_keys(self::BLOQUEADAS)));
    }

    /**
     * Columnas del menú: costo y ganancia, fijas con costos o bloqueadas sin ellos.
     *
     * @return list<array{clave: string, titulo: string, fija?: bool, bloqueada?: bool}>
     */
    public static function disponibles(bool $verCostos): array
    {
        return collect(self::COLUMNAS)->map(fn ($titulo, $clave) => ['clave' => $clave, 'titulo' => $titulo]
            + (isset(self::BLOQUEADAS[$clave]) ? ($verCostos ? ['fija' => true] : ['bloqueada' => true]) : []))->values()->all();
    }

    /** @param  list<string>  $columnas */
    public static function guardar(User $usuario, array $columnas): void
    {
        $preferencias = $usuario->preferencias ?? [];
        $preferencias['columnas']['inventario'] = self::limpiar($columnas);

        // forceFill: "preferencias" no es asignable en masa desde formularios de perfil.
        $usuario->forceFill(['preferencias' => $preferencias])->save();
    }

    /**
     * Solo claves conocidas, sin repetir, en el orden de la tabla y con la obligatoria.
     *
     * @return list<string>
     */
    public static function limpiar(array $columnas): array
    {
        $columnas = [...$columnas, self::OBLIGATORIA];

        return array_values(array_filter(array_keys(self::COLUMNAS), fn ($c) => in_array($c, $columnas, true)));
    }
}
