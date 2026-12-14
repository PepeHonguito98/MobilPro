<?php

namespace App\Console\Commands;

use App\Models\ArticuloInventario;
use App\Models\Proveedor;
use App\Support\Actividad\RegistroActividad;
use App\Support\Esquema\ProveedoresMoneda;
use App\Support\Inventario\SimulacionTerminada;
use App\Support\Proveedores\CostosProveedor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Carga la cotización de un proveedor desde un JSON revisado (database/data/proveedores/*.json).
 *
 * - Crea el proveedor (o lo toma si existe) con su moneda y reemplaza sus gastos por los del archivo.
 * - Cada renglón con articulo_id y precio > 0 vincula ese módulo al proveedor con su precio, como preferido (los
 *   otros vínculos del artículo dejan de ser preferidos). El cruce renglón → artículo está escrito en el archivo y
 *   revisado a mano: no se adivina.
 * - Los módulos que no figuran en el archivo quedan vinculados al proveedor DESCONOCIDO (sin precio); es preferido
 *   solo si el artículo no tenía otro preferido.
 * - No toca stock, precios de venta ni el historial de costos. Es idempotente.
 * - Por defecto simula y deshace todo; con --aplicar guarda.
 */
#[Signature('proveedores:importar-cotizacion
    {archivo=database/data/proveedores/china-2026-12-01.json : Ruta del JSON, relativa a la raíz del proyecto}
    {--aplicar : Guardar los cambios (sin esta opción solo se simula)}')]
#[Description('Carga la cotización de un proveedor (moneda, gastos y precio por módulo) y asigna el resto al proveedor DESCONOCIDO')]
class ProveedorCotizacionCommand extends Command
{
    public const DESCONOCIDO = 'DESCONOCIDO';

    public function handle(): int
    {
        if (! ProveedoresMoneda::migrada()) {
            $this->error('Esta base no tiene la migración de moneda y gastos de proveedores (2026_12_29_150000).');

            return self::FAILURE;
        }
        $archivo = (string) $this->argument('archivo');
        $ruta = is_file($archivo) ? $archivo : base_path($archivo);
        $datos = is_file($ruta) ? json_decode((string) file_get_contents($ruta), true) : null;
        if (! is_array($datos) || ! isset($datos['proveedor'], $datos['lineas'])) {
            $this->error("No se pudo leer el archivo: {$this->argument('archivo')}");

            return self::FAILURE;
        }

        $aplicar = (bool) $this->option('aplicar');
        $resumen = ['vinculados' => 0, 'nuevos' => 0, 'actualizados' => 0, 'desconocido' => 0, 'preferidos_quitados' => 0];
        $avisos = [];

        try {
            DB::transaction(function () use ($datos, $aplicar, &$resumen, &$avisos) {
                $nombre = Str::upper(trim((string) $datos['proveedor']));
                $proveedor = Proveedor::query()->firstOrCreate(['nombre' => $nombre], ['activo' => true]);
                $proveedor->update(['moneda' => $datos['moneda'] ?? null]);
                $proveedor->gastos()->delete();
                foreach (array_values($datos['gastos'] ?? []) as $i => $g) {
                    $proveedor->gastos()->create(['nombre' => $g['nombre'], 'porcentaje' => $g['porcentaje'], 'orden' => $i]);
                }
                $desconocido = Proveedor::query()->firstOrCreate(['nombre' => self::DESCONOCIDO], ['activo' => true]);

                $modulos = ArticuloInventario::query()->where('categoria', 'modulo')->pluck('id')->all();
                $asignados = [];
                foreach ($datos['lineas'] as $linea) {
                    $id = $linea['articulo_id'] ?? null;
                    if ($id === null || bccomp((string) $linea['precio'], '0', 2) <= 0) {
                        continue;
                    }
                    if (! in_array($id, $modulos, true)) {
                        throw new RuntimeException("Renglón {$linea['linea']}: el artículo #{$id} no existe o no es un módulo.");
                    }
                    if (isset($asignados[$id])) {
                        throw new RuntimeException("Renglón {$linea['linea']}: el artículo #{$id} ya está en el renglón {$asignados[$id]}.");
                    }
                    $asignados[$id] = $linea['linea'];

                    $resumen['preferidos_quitados'] += DB::table('articulo_proveedor')->where('articulo_inventario_id', $id)
                        ->where('proveedor_id', '!=', $proveedor->id)->where('preferido', true)->update(['preferido' => false, 'updated_at' => now()]);
                    $pivote = [
                        'coste_usdt' => $linea['precio'],
                        'referencia' => Str::limit("Cotización {$datos['fecha']} · renglón {$linea['linea']}", 100, ''),
                        'observaciones' => trim("{$linea['marca']} {$linea['modelos']} · {$linea['especificacion']}"),
                        'preferido' => true,
                    ];
                    $existe = DB::table('articulo_proveedor')->where('articulo_inventario_id', $id)->where('proveedor_id', $proveedor->id)->exists();
                    $existe ? $proveedor->articulos()->updateExistingPivot($id, $pivote) : $proveedor->articulos()->attach($id, $pivote);
                    $resumen[$existe ? 'actualizados' : 'nuevos']++;
                    $resumen['vinculados']++;
                }

                // Los que ahora tienen precio dejan el vínculo con DESCONOCIDO; los demás módulos lo reciben.
                $desconocido->articulos()->detach(array_keys($asignados));
                foreach (array_diff($modulos, array_keys($asignados)) as $id) {
                    if (DB::table('articulo_proveedor')->where('articulo_inventario_id', $id)->where('proveedor_id', $desconocido->id)->exists()) {
                        continue;
                    }
                    $conPreferido = DB::table('articulo_proveedor')->where('articulo_inventario_id', $id)->where('preferido', true)->exists();
                    $desconocido->articulos()->attach($id, ['preferido' => ! $conPreferido, 'observaciones' => "No figura en la cotización {$datos['fecha']} de {$nombre}"]);
                    $resumen['desconocido']++;
                }

                foreach ($datos['lineas'] as $linea) {
                    if (isset($linea['sin_articulo'])) {
                        $avisos[] = ["{$linea['linea']}", "{$linea['marca']} {$linea['modelos']}", 'Sin artículo: '.$linea['sin_articulo']];
                    } elseif (isset($linea['dudoso'])) {
                        $avisos[] = ["{$linea['linea']}", "{$linea['marca']} {$linea['modelos']} → #{$linea['articulo_id']}", 'Revisar: '.$linea['dudoso']];
                    }
                }

                if (! $aplicar) {
                    throw new SimulacionTerminada;
                }
                RegistroActividad::registrar('inventario', 'proveedor_costos', 'info',
                    "Cotización de {$nombre} ({$datos['fecha']}): {$resumen['vinculados']} módulos con precio, {$resumen['desconocido']} pasaron a ".self::DESCONOCIDO);
            });
        } catch (SimulacionTerminada) {
            // Se informa abajo.
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->controlTotales($datos);
        $this->table(['Concepto', 'Cantidad'], [
            ['Módulos con precio del proveedor', $resumen['vinculados']],
            ['  vínculos nuevos', $resumen['nuevos']],
            ['  vínculos actualizados', $resumen['actualizados']],
            ['Otros vínculos que dejan de ser preferidos', $resumen['preferidos_quitados']],
            ['Módulos asignados a '.self::DESCONOCIDO, $resumen['desconocido']],
        ]);
        if ($avisos !== []) {
            $this->table(['Renglón', 'Producto', 'Aviso'], $avisos);
        }
        $aplicar ? $this->info('Cotización aplicada.') : $this->warn('SIMULACIÓN: no se guardó ningún cambio. Para guardar: --aplicar');

        return self::SUCCESS;
    }

    /** Suma del archivo contra los totales del documento original (producto y total final con los gastos). */
    private function controlTotales(array $datos): void
    {
        $suma = '0';
        $unidades = 0;
        foreach ($datos['lineas'] as $l) {
            $suma = bcadd($suma, bcmul((string) $l['precio'], (string) $l['cantidad'], 2), 2);
            $unidades += (int) $l['cantidad'];
        }
        $final = CostosProveedor::aPesos($suma, '1', CostosProveedor::factor($datos['gastos'] ?? []));
        $this->line('Renglones: '.count($datos['lineas'])." · unidades: {$unidades} · total productos: {$suma} (documento: ".($datos['totales']['productos'] ?? '—').')');
        $this->line("Total con gastos: {$final} (documento: ".($datos['totales']['final'] ?? '—').')');
    }
}
