<?php

namespace App\Console\Commands;

use App\Support\Actividad\RegistroActividad;
use App\Support\Esquema\StockProveedores;
use App\Support\Inventario\SimulacionTerminada;
use App\Support\Inventario\Stock;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reparto inicial del stock por proveedor (después de la migración 2027_01_06_100000_stock_por_proveedor).
 *
 * - A cada artículo con stock y sin renglones le crea el renglón de su proveedor principal (el preferido o, si tiene uno
 *   solo, ese; si no tiene, «Sin proveedor») con todo su stock. No crea movimientos: el total no cambia.
 * - El precio del artículo pasa a ser el precio de venta de su proveedor principal (si ese proveedor no tenía uno).
 * - No toca el stock total, el precio del artículo, los costos ni otros datos.
 * - Idempotente: un artículo que ya tiene renglones no se toca. Queda en la auditoría con el resumen.
 * - --dry-run: calcula todo, lo informa y deshace los cambios.
 */
#[Signature('inventario:stock-proveedores
    {--dry-run : Simula todo y deshace los cambios al final}
    {--base= : demo o prueba (sin indicarla, la conexión por defecto)}')]
#[Description('Reparte el stock actual de cada artículo en su proveedor principal (o «Sin proveedor»)')]
class StockProveedoresCommand extends Command
{
    public function handle(): int
    {
        $base = $this->option('base');
        if ($base !== null) {
            if (! in_array($base, ['demo', 'prueba'], true)) {
                $this->error('--base solo acepta demo o prueba.');

                return self::FAILURE;
            }
            DB::setDefaultConnection($base);
        }
        if (! StockProveedores::migrada()) {
            $this->error('Esta base todavía no tiene la migración de stock por proveedor.');

            return self::FAILURE;
        }
        $simular = (bool) $this->option('dry-run');
        $this->info(($simular ? 'SIMULACIÓN' : 'REPARTO').' en la base «'.DB::connection()->getDatabaseName().'»');

        $resumen = ['articulos' => 0, 'unidades' => 0, 'a_proveedor' => 0, 'sin_proveedor' => 0, 'ya_repartidos' => 0, 'precios' => 0];
        try {
            DB::transaction(function () use (&$resumen, $simular) {
                $conRenglones = DB::table('stock_proveedor')->distinct()->pluck('articulo_inventario_id')->flip();
                $articulos = DB::table('articulos_inventario')->where('stock', '>', 0)->orderBy('id')->lockForUpdate()->get(['id', 'stock', 'precio_venta']);
                foreach ($articulos as $a) {
                    if ($conRenglones->has($a->id)) {
                        $resumen['ya_repartidos']++;

                        continue;
                    }
                    $principal = Stock::proveedorPrincipal((int) $a->id);
                    DB::table('stock_proveedor')->insert(['articulo_inventario_id' => $a->id, 'proveedor_id' => $principal,
                        'cantidad' => (int) $a->stock, 'created_at' => now(), 'updated_at' => now()]);
                    $resumen['articulos']++;
                    $resumen['unidades'] += (int) $a->stock;
                    $resumen[$principal === null ? 'sin_proveedor' : 'a_proveedor']++;
                }
                // El precio del artículo es el de su proveedor principal: se copia donde ese proveedor no tiene precio.
                foreach (DB::table('articulo_proveedor')->whereNull('precio_venta')->orderBy('id')->get(['id', 'articulo_inventario_id', 'proveedor_id']) as $v) {
                    if (Stock::proveedorPrincipal((int) $v->articulo_inventario_id) !== (int) $v->proveedor_id) {
                        continue;
                    }
                    $precio = DB::table('articulos_inventario')->where('id', $v->articulo_inventario_id)->value('precio_venta');
                    if ($precio !== null) {
                        DB::table('articulo_proveedor')->where('id', $v->id)->update(['precio_venta' => $precio, 'updated_at' => now()]);
                        $resumen['precios']++;
                    }
                }
                // Control: en cada artículo repartido, la suma de los renglones es el total.
                $descuadrados = DB::table('articulos_inventario as a')
                    ->leftJoinSub(DB::table('stock_proveedor')->selectRaw('articulo_inventario_id, SUM(cantidad) AS suma')->groupBy('articulo_inventario_id'), 's', 's.articulo_inventario_id', '=', 'a.id')
                    ->where('a.stock', '>', 0)->whereRaw('COALESCE(s.suma, 0) <> a.stock')->count();
                if ($descuadrados > 0) {
                    throw new RuntimeException("{$descuadrados} artículos quedarían con la suma por proveedor distinta del total. No se cambió nada.");
                }
                if (! $simular) {
                    RegistroActividad::registrar('inventario', 'stock_proveedores_reparto', 'info',
                        "Stock repartido por proveedor: {$resumen['articulos']} artículos ({$resumen['unidades']} unidades), {$resumen['sin_proveedor']} sin proveedor");
                }
                if ($simular) {
                    throw new SimulacionTerminada;
                }
            });
        } catch (SimulacionTerminada) {
            // Simulación: la transacción se deshizo.
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Dato', 'Cantidad'], [
            ['Artículos repartidos', $resumen['articulos']],
            ['Unidades repartidas', $resumen['unidades']],
            ['… al proveedor principal', $resumen['a_proveedor']],
            ['… a «Sin proveedor»', $resumen['sin_proveedor']],
            ['Ya estaban repartidos (sin cambios)', $resumen['ya_repartidos']],
            ['Precios copiados al proveedor principal', $resumen['precios']],
        ]);
        $this->info($simular ? 'Simulación terminada: no se guardó nada.' : 'Reparto guardado.');

        return self::SUCCESS;
    }
}
