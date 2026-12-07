<?php

namespace App\Console\Commands;

use App\Support\Catalogo\ComparadorInventario;
use App\Support\Catalogo\Csv;
use App\Support\Catalogo\Normalizador;
use App\Support\Inventario\ClasificadorModelo;
use App\Support\Inventario\IntegridadInventario;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Compara los artículos del inventario contra el catálogo de importación.
 * Solo hace SELECT del inventario; el resultado es un CSV para revisar.
 */
#[Signature('catalogo:comparar-inventario')]
#[Description('Compara el inventario con el catálogo (segura / probable / no encontrada); solo lectura')]
class CatalogoCompararInventarioCommand extends Command
{
    public function handle(ClasificadorModelo $clasificador): int
    {
        $c = CatalogoNormalizarCommand::CARPETA;
        if (! Storage::exists("{$c}/catalogo-modelos.csv")) {
            $this->error('Primero ejecutá php artisan catalogo:normalizar');

            return self::FAILURE;
        }

        // Huella de los artículos antes de empezar: al final se comprueba que no cambió.
        $huellaAntes = IntegridadInventario::huella();

        $modelos = Csv::leer("{$c}/catalogo-modelos.csv");
        $comparador = new ComparadorInventario($modelos, Csv::leer("{$c}/catalogo-codigos.csv"));

        $articulos = DB::table('articulos_inventario')
            ->select(['id', 'marca', 'modelo', 'descripcion'])
            ->orderBy('marca')->orderBy('id')
            ->get();

        $filas = [];
        $porMarca = [];
        $totales = [ComparadorInventario::SEGURA => 0, ComparadorInventario::PROBABLE => 0, ComparadorInventario::NO_ENCONTRADA => 0];

        // Por cada artículo: separar sus modelos ("A13/A23 OLED" → A13, A23) con el mismo
        // clasificador de la propuesta de compatibilidades, y buscar cada uno en el catálogo.
        foreach ($articulos as $a) {
            $propuesta = $clasificador->clasificar($a->modelo, $a->descripcion);
            $pendiente = $propuesta['estado'] !== 'auto';
            $buscados = $propuesta['dispositivos'] ?: [''];

            $marca = Normalizador::marcaDeInventario($a->marca);
            $porMarca[$marca] ??= ['articulos' => 0, ComparadorInventario::SEGURA => 0, ComparadorInventario::PROBABLE => 0, ComparadorInventario::NO_ENCONTRADA => 0];
            $porMarca[$marca]['articulos']++;

            foreach ($buscados as $modelo) {
                $r = $modelo === ''
                    ? ['categoria' => ComparadorInventario::NO_ENCONTRADA, 'candidatos' => [], 'codigos' => [], 'motivo' => 'no se pudo leer ningún modelo del artículo']
                    : $comparador->comparar($a->marca, $modelo, $pendiente);

                $totales[$r['categoria']]++;
                $porMarca[$marca][$r['categoria']]++;

                $filas[] = [
                    $a->id, $a->marca, $a->modelo, $propuesta['estado'], $modelo,
                    $r['categoria'], implode(' | ', $r['candidatos']), implode(' ', $r['codigos']), $r['motivo'],
                ];
            }
        }

        Csv::escribir("{$c}/comparacion-inventario.csv", [
            'articulo_id', 'marca', 'modelo_inventario', 'estado_propuesta', 'modelo_buscado',
            'categoria', 'candidatos', 'codigos_asociables', 'motivo',
        ], $filas);

        // Cobertura: lo que la fuente tiene por marca y cuánto del inventario se encontró.
        $catalogo = collect($modelos)->groupBy('marca')->map(fn ($m) => [
            'modelos' => $m->count(),
            'codigos' => $m->sum(fn ($x) => (int) $x['cantidad_codigos']),
        ]);
        $marcas = $catalogo->keys()->merge(array_keys($porMarca))->unique()->sort()->values();
        Csv::escribir("{$c}/cobertura-por-marca.csv", ['marca', 'modelos_catalogo', 'codigos_catalogo', 'articulos_inventario', 'seguras', 'probables', 'no_encontradas'],
            $marcas->map(fn ($m) => [
                $m,
                $catalogo[$m]['modelos'] ?? 0,
                $catalogo[$m]['codigos'] ?? 0,
                $porMarca[$m]['articulos'] ?? 0,
                $porMarca[$m][ComparadorInventario::SEGURA] ?? 0,
                $porMarca[$m][ComparadorInventario::PROBABLE] ?? 0,
                $porMarca[$m][ComparadorInventario::NO_ENCONTRADA] ?? 0,
            ]));

        if (IntegridadInventario::huella() !== $huellaAntes) {
            $this->error('La huella del inventario cambió durante la comparación. Revisar.');

            return self::FAILURE;
        }

        $this->line('Artículos leídos: '.$articulos->count().' · modelos buscados: '.count($filas));
        $this->table(['Categoría', 'Modelos'], collect($totales)->map(fn ($v, $k) => [$k, $v])->values()->all());
        $this->info("Archivos: {$c}/comparacion-inventario.csv y {$c}/cobertura-por-marca.csv");

        return self::SUCCESS;
    }
}
