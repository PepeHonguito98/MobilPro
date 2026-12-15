<?php

namespace App\Console\Commands;

use App\Models\ArticuloFoto;
use App\Models\ArticuloInventario;
use App\Support\Esquema\ArticuloFotos;
use App\Support\Inventario\FotosArticulo;
use App\Support\Inventario\ImportadorHerramientas;
use App\Support\Inventario\Stock;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Suma como foto principal las que guardó la importación de herramientas (hasta ahora no se veían en ningún lado).
 * Copia el archivo: el original queda donde está. Los artículos que ya tienen fotos se saltean, así que se puede repetir.
 */
#[Signature('inventario:fotos-importadas {--dry-run : Muestra qué haría, sin guardar nada}')]
#[Description('Suma al inventario las fotos de la importación de herramientas')]
class InventarioFotosImportadasCommand extends Command
{
    public function handle(): int
    {
        $simular = (bool) $this->option('dry-run');
        $migrada = ArticuloFotos::migrada();
        if (! $migrada && ! $simular) {
            $this->error('Falta la migración de las fotos de artículos (2026_12_29_220000).');

            return self::FAILURE;
        }
        $conFoto = $migrada ? ArticuloFoto::query()->distinct()->pluck('articulo_inventario_id')->flip() : collect();
        $sumadas = $salteadas = 0;
        foreach (ArticuloInventario::query()->orderBy('id')->lazyById() as $articulo) {
            $ruta = ImportadorHerramientas::fotoDeArticulo($articulo->id);
            if ($ruta === null) {
                continue;
            }
            if ($conFoto->has($articulo->id)) {
                $salteadas++;

                continue;
            }
            if (! $simular) {
                FotosArticulo::copiarArchivo($articulo, $ruta);
            }
            $this->line("#{$articulo->id} ".Stock::nombre($articulo));
            $sumadas++;
        }
        $this->info(($simular ? "Se sumarían {$sumadas}" : "Se sumaron {$sumadas}")." fotos; {$salteadas} artículos ya tenían.".($simular ? ' No se guardó nada.' : ''));

        return self::SUCCESS;
    }
}
