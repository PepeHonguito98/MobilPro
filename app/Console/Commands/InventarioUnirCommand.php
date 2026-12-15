<?php

namespace App\Console\Commands;

use App\Models\ArticuloInventario;
use App\Support\Inventario\Stock;
use App\Support\Inventario\UnirArticulos;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/** Une un producto cargado dos veces (ver UnirArticulos). Con --dry-run solo muestra cómo quedaría. */
#[Signature('inventario:unir
    {queda : Número del artículo que queda}
    {copia : Número del artículo repetido, que queda inactivo}
    {--precio= : Precio de venta que queda (obligatorio si son distintos)}
    {--dry-run : Muestra cómo quedaría, sin cambiar nada}')]
#[Description('Une dos artículos que son el mismo producto, con todos sus proveedores')]
class InventarioUnirCommand extends Command
{
    public function handle(): int
    {
        $articulos = ArticuloInventario::query()->findMany([(int) $this->argument('queda'), (int) $this->argument('copia')])->keyBy('id');
        $queda = $articulos[(int) $this->argument('queda')] ?? null;
        $copia = $articulos[(int) $this->argument('copia')] ?? null;
        if ($queda === null || $copia === null) {
            $this->error('No existe un artículo con ese número.');

            return self::FAILURE;
        }
        $precio = $this->option('precio');
        $plan = UnirArticulos::simular($queda, $copia, $precio);

        foreach (['Queda' => $queda, 'Copia' => $copia] as $texto => $a) {
            $this->line("{$texto}: n.º {$a->id} ".Stock::nombre($a)." · \${$a->precio_venta} · stock {$a->stock} · en camino {$a->en_camino}");
        }
        $this->line('Resultado: '.($plan['precio'] === null ? 'precio sin definir' : "\${$plan['precio']}")." · stock {$plan['stock']} · en camino {$plan['en_camino']}");
        $this->line('Modelos: '.implode(', ', $plan['dispositivos']));
        foreach ($plan['proveedores'] as $id => $p) {
            $this->line("Proveedor: {$p['nombre']} · ".($p['coste_usdt'] ?? 'sin costo').($id === $plan['elegido'] ? ' (elegido)' : ''));
        }
        foreach ($plan['avisos'] as $aviso) {
            $this->warn($aviso);
        }
        if ($plan['impedimentos'] !== []) {
            array_map($this->error(...), $plan['impedimentos']);

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            $this->info('Simulación: no se cambió nada.');

            return self::SUCCESS;
        }
        try {
            UnirArticulos::unir($queda, $copia, $precio);
        } catch (ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Listo: el n.º {$copia->id} quedó inactivo.");

        return self::SUCCESS;
    }
}
