<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\User;
use App\Support\Esquema\CodigosCaja;
use App\Support\Permisos\DatosEconomicos;
use App\Support\Proveedores\CostosProveedor;

/**
 * Exportación del inventario filtrado (todas las páginas) para imprimir, guardar como PDF o abrir en Excel.
 * Usa la misma consulta que la tabla (ListadoInventario::consulta) y las columnas visibles de quien exporta.
 * Precio solo con «inventario.precios»; costo y ganancia solo con «inventario.costos».
 */
final class ExportacionInventario
{
    /** Máximo de artículos por exportación (más que esto: pedir algún filtro). */
    public const TOPE = 5000;

    private const ESTADOS = ['sin_stock' => 'Sin stock', 'bajo' => 'Stock bajo', 'disponible' => 'Disponible'];

    /** Columnas con números (se alinean a la derecha al imprimir). */
    private const NUMERICAS = ['precio', 'costo', 'ganancia', 'stock', 'stock_minimo', 'en_camino'];

    /**
     * @param  array<string, mixed>  $filtros  ya validados por InventarioController
     * @return array{columnas: list<array{clave: string, titulo: string, numero: bool}>, filas: list<array<string, string>>, totales: array<string, mixed>}|null null si pasa el tope
     */
    public static function armar(array $filtros, ?User $usuario): ?array
    {
        $verPrecios = DatosEconomicos::mostrarPrecios($usuario);
        $verCostos = DatosEconomicos::mostrarCostos($usuario);
        $consulta = ListadoInventario::consulta($filtros);
        $cantidad = (clone $consulta)->setEagerLoads([])->reorder()->count();
        if ($cantidad > self::TOPE) {
            return null;
        }

        $claves = ColumnasInventario::visibles($usuario, $verCostos);
        if (! $verPrecios) {
            $claves = array_values(array_diff($claves, ['precio']));
        }
        if (CodigosCaja::migrada()) {
            array_unshift($claves, 'caja');
        }
        $titulos = ['caja' => 'Caja'] + ColumnasInventario::COLUMNAS;
        $columnas = array_map(fn ($c) => ['clave' => $c, 'titulo' => $titulos[$c], 'numero' => in_array($c, self::NUMERICAS, true)], $claves);

        $articulos = $consulta->get();
        $costos = $verCostos ? CostosProveedor::actuales($articulos->pluck('id')->all()) : [];
        $filas = $articulos->map(function (ArticuloInventario $a) use ($claves, $verCostos, $costos) {
            $nombre = NombreArticulo::para($a);
            $valores = $verCostos ? ValoresArticulo::ganancia($a->getRawOriginal('precio_venta'), $costos[$a->id] ?? null) : [];

            return collect($claves)->mapWithKeys(fn ($c) => [$c => match ($c) {
                'caja' => (string) $a->codigo_caja,
                'articulo' => $nombre['texto'],
                'modelos_tecnicos' => implode(', ', CodigosTecnicos::de($a, array_column($nombre['compatibles'], 'id'))),
                'precio' => (string) $a->getRawOriginal('precio_venta'),
                'costo' => (string) ($valores['costo'] ?? ''),
                'ganancia' => (string) ($valores['ganancia'] ?? ''),
                'stock' => (string) $a->stock,
                'stock_minimo' => (string) $a->stock_minimo,
                'en_camino' => (string) $a->en_camino,
                'estado' => self::ESTADOS[ListadoInventario::estadoDe($a)],
                'proveedor' => (string) $nombre['proveedor'],
                'calidad' => (string) $a->calidad,
                'marco' => $a->con_marco ? 'Sí' : 'No',
                'color' => (string) $a->color,
                default => '',
            }])->all();
        })->values()->all();

        return [
            'columnas' => $columnas,
            'filas' => $filas,
            // Cantidad de artículos y unidades; costo, venta y ganancia esperada solo con «inventario.costos».
            'totales' => ['articulos' => count($filas), 'unidades' => $articulos->sum(fn ($a) => max(0, (int) $a->stock))]
                + ($verCostos ? array_intersect_key(ListadoInventario::totales(clone $consulta), array_flip(['costo', 'venta', 'ganancia', 'sin_costo'])) : []),
        ];
    }

    /**
     * Filtros elegidos, en palabras, para el encabezado de la hoja.
     *
     * @param  array<string, mixed>  $filtros
     * @return list<string>
     */
    public static function filtrosAplicados(array $filtros, ?string $proveedor): array
    {
        $estados = self::ESTADOS + ['inactivo' => 'Inactivos'];

        return array_values(array_filter([
            'Clasificación: '.(ArticuloInventario::CLASIFICACIONES[$filtros['clasificacion']]['texto'] ?? $filtros['clasificacion']),
            $filtros['categoria'] !== '' ? 'Categoría: '.(ArticuloInventario::CATEGORIAS[$filtros['categoria']] ?? $filtros['categoria']) : null,
            $proveedor !== null ? 'Proveedor: '.$proveedor : null,
            $filtros['marca'] !== '' ? 'Marca: '.$filtros['marca'] : null,
            $filtros['estado'] !== '' ? 'Estado: '.($estados[$filtros['estado']] ?? $filtros['estado']) : null,
            $filtros['compatibilidad'] === 'sin' ? 'Sin compatibilidades' : null,
            ($filtros['recuento'] ?? '') !== '' ? 'Recuento: '.($filtros['recuento'] === 'contado' ? 'contados' : 'sin contar') : null,
            $filtros['buscar'] !== '' ? 'Búsqueda: «'.$filtros['buscar'].'»' : null,
        ]));
    }

    /**
     * CSV para Excel: UTF-8 con BOM, separado por «;» (como el libro de impuestos).
     *
     * @param  array{columnas: list<array{clave: string, titulo: string}>, filas: list<array<string, string>>}  $datos
     */
    public static function csv(array $datos): string
    {
        $linea = fn (array $celdas) => implode(';', array_map(fn ($c) => '"'.str_replace('"', '""', (string) $c).'"', $celdas));
        $lineas = [$linea(array_column($datos['columnas'], 'titulo'))];
        foreach ($datos['filas'] as $fila) {
            $lineas[] = $linea(array_values($fila));
        }

        return "\xEF\xBB\xBF".implode("\n", $lineas);
    }
}
