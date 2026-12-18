<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\Marca;

/**
 * Arma el texto del cartel de éxito que se ve al volver al listado,
 * describiendo QUÉ cambió en el artículo. Ejemplo:
 *
 *   «SAMSUNG A13 OLED» actualizado: stock 4 → 5 · precio $ 28.000,00 → $ 35.600,00
 */
class ResumenCambios
{
    /** Campo del artículo => cómo se lo nombra en el mensaje. */
    public const ETIQUETAS = [
        'marca_id' => 'marca',
        'descripcion' => 'descripción',
        'precio_venta' => 'precio',
        'stock' => 'stock',
        'stock_minimo' => 'stock mínimo',
        'en_camino' => 'en camino',
        'activo' => 'activo',
        'con_marco' => 'con marco',
        'color' => 'color',
        'calidad' => 'calidad',
        'categoria' => 'categoría', // complemento P01
        'codigo_caja' => 'código de caja',
    ];

    /**
     * @param  string  $nombre  cómo se identifica el artículo en el mensaje (nombre armado con el catálogo)
     * @param  array<string, mixed>  $antes  valores anteriores de los campos (solo los de ETIQUETAS)
     * @param  array<string, mixed>  $cambios  lo que devolvió $articulo->getChanges() después de guardar
     * @param  array{attached: array, detached: array, updated: array}  $dispositivos  resultado de sync()
     * @param  array{attached: array, detached: array, updated: array}  $proveedores  resultado de sync()
     */
    public static function mensaje(string $nombre, array $antes, array $cambios, array $dispositivos, array $proveedores): string
    {
        $partes = [];

        foreach (self::ETIQUETAS as $campo => $etiqueta) {
            if (! array_key_exists($campo, $cambios)) {
                continue;
            }
            // La descripción puede ser larga: solo se avisa que cambió.
            $partes[] = $campo === 'descripcion'
                ? 'descripción modificada'
                : "{$etiqueta} ".self::valor($campo, $antes[$campo] ?? null).' → '.self::valor($campo, $cambios[$campo]);
        }

        // Compatibilidades: cuántas se agregaron y cuántas se quitaron.
        $agregadas = count($dispositivos['attached']);
        $quitadas = count($dispositivos['detached']);
        if ($agregadas || $quitadas) {
            $partes[] = 'compatibilidades'.($agregadas ? " +{$agregadas}" : '').($quitadas ? " −{$quitadas}" : '');
        }
        if ($dispositivos['updated'] ?? []) {
            $partes[] = 'modelo principal cambiado';
        }

        // Proveedores: cualquier alta, baja o cambio de coste/preferido.
        if ($proveedores['attached'] || $proveedores['detached'] || $proveedores['updated']) {
            $partes[] = 'proveedores actualizados';
        }

        return $partes === []
            ? "«{$nombre}»: no había cambios para guardar."
            : "«{$nombre}» actualizado: ".implode(' · ', $partes);
    }

    /** Muestra un valor en formato legible (precio con separadores, sí/no, vacío como "—"). */
    private static function valor(string $campo, mixed $valor): string
    {
        return match (true) {
            $valor === null || $valor === '' => '—',
            $campo === 'precio_venta' => '$ '.number_format((float) $valor, 2, ',', '.'),
            $campo === 'marca_id' => (string) Marca::whereKey($valor)->value('nombre'),
            $campo === 'categoria' => ArticuloInventario::CATEGORIAS[$valor] ?? (string) $valor,
            is_bool($valor) || in_array($campo, ['activo', 'con_marco'], true) => $valor ? 'sí' : 'no',
            default => (string) $valor,
        };
    }
}
