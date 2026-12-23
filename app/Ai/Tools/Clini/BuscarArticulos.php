<?php

namespace App\Ai\Tools\Clini;

use App\Models\ArticuloInventario;
use App\Support\Inventario\ListadoInventario;
use App\Support\Permisos\DatosEconomicos;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Stringable;

/** Busca artículos del inventario con el mismo buscador de la página Inventario. Precios y costos según quién pregunta. */
class BuscarArticulos extends Herramienta
{
    private const MAXIMO = 40;

    protected function capacidad(): string
    {
        return 'inventario.ver';
    }

    public function description(): Stringable|string
    {
        return 'Busca artículos del inventario (módulos, baterías, glass, accesorios…) por modelo, marca, código, color o calidad, '
            .'como el buscador de la página Inventario. Devuelve id, nombre, stock y, si la persona puede verlos, precio de venta y costo. '
            .'Sirve también para listar los que no tienen stock o tienen stock bajo.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'buscar' => $schema->string()->description('Texto a buscar, ej. "A13", "samsung a20 oled", "SAM-001". Vacío = todos.'),
            'estado' => $schema->string()->enum(['', 'sin_stock', 'bajo', 'disponible', 'inactivo'])->description('Filtrar por stock. Vacío = todos los activos.'),
            'clasificacion' => $schema->string()->enum(['repuestos', 'insumos', 'accesorios', 'otros'])->description('Por defecto, repuestos.'),
        ];
    }

    protected function ejecutar(array $datos): string
    {
        $estado = in_array($datos['estado'] ?? '', ['sin_stock', 'bajo', 'disponible', 'inactivo'], true) ? $datos['estado'] : '';
        $clasificacion = array_key_exists((string) ($datos['clasificacion'] ?? ''), ArticuloInventario::CLASIFICACIONES) ? $datos['clasificacion'] : 'repuestos';
        $filtros = ['buscar' => trim((string) ($datos['buscar'] ?? '')), 'marca' => '', 'estado' => $estado, 'recuento' => '', 'categoria' => '',
            'clasificacion' => $clasificacion, 'compatibilidad' => '', 'orden' => 'marca', 'dir' => 'asc', 'por_pagina' => self::MAXIMO];
        ['articulos' => $pagina] = ListadoInventario::para($filtros, $this->usuario);
        if ($pagina->total() === 0) {
            return 'No hay artículos que coincidan.';
        }
        $precios = DatosEconomicos::mostrarPrecios($this->usuario);
        $renglones = collect($pagina->items())->map(function (array $a) use ($precios) {
            $modelos = array_column($a['nombre']['compatibles'] ?? [], 'modelo');
            $nombre = trim($a['marca'].' '.($modelos === [] ? $a['modelo'] : implode(' / ', array_slice($modelos, 0, 4))));
            $extra = array_filter([$a['calidad'] ?? null, $a['color'] ?? null, isset($a['codigo_caja']) ? "caja {$a['codigo_caja']}" : null]);

            return "- id {$a['id']}: {$nombre}".($extra === [] ? '' : ' ('.implode(', ', $extra).')')." · stock {$a['stock']}"
                .($precios && $a['precio'] !== null ? ' · precio $'.number_format($a['precio'], 0, ',', '.') : '')
                .(isset($a['costo']) && $a['costo'] !== null ? ' · costo $'.number_format((float) $a['costo'], 0, ',', '.') : '');
        })->implode("\n");
        $mas = $pagina->total() > self::MAXIMO ? "\n(Hay {$pagina->total()} en total; se muestran los primeros ".self::MAXIMO.'. Pedí una búsqueda más precisa.)' : '';

        return "Artículos encontrados ({$pagina->total()}):\n{$renglones}{$mas}";
    }
}
