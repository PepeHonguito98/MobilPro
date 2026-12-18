<?php

namespace App\Console\Commands;

use App\Models\Marca;
use App\Support\Esquema\CodigosCaja;
use App\Support\Inventario\Cajas\AsignadorCodigos;
use App\Support\Inventario\Cajas\EtiquetasCajas;
use App\Support\Inventario\IntegridadInventario;
use App\Support\Inventario\SimulacionTerminada;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Numera los módulos del inventario con su código de caja (SAM-001, SAM-001/OM…), por marca y por modelo en orden
 * natural. Solo los que todavía no tienen código: correrlo de nuevo no cambia los ya asignados.
 *
 * - Escribe únicamente articulos_inventario.codigo_caja, marcas.prefijo_caja y los contadores CAJA-* de numeradores.
 * - Todo en una transacción; si la huella de los datos originales del inventario cambia, se deshace.
 * - --dry-run muestra lo que haría y deshace todo.
 */
#[Signature('inventario:codigos-caja
    {--prefijo=* : Prefijo de una marca, ej. --prefijo=LG:LGE (solo marcas sin códigos todavía)}
    {--detalle : Lista cada código asignado}
    {--dry-run : Simula todo y deshace los cambios al final}')]
#[Description('Asigna los códigos de caja de los módulos (por marca y modelo)')]
class CodigosCajaCommand extends Command
{
    public function handle(): int
    {
        if (! CodigosCaja::migrada()) {
            $this->error('La base en uso no tiene la migración 2027_01_03_100000_codigos_caja.');

            return self::FAILURE;
        }

        $prefijos = [];
        foreach ($this->option('prefijo') as $par) {
            if (! str_contains($par, ':')) {
                $this->error("Prefijo mal escrito: «{$par}». Usá MARCA:PRE, ej. LG:LGE.");

                return self::FAILURE;
            }
            [$marca, $prefijo] = explode(':', $par, 2);
            $prefijos[trim($marca)] = trim($prefijo);
        }

        $this->info('Base: '.DB::connection()->getDatabaseName().($this->option('dry-run') ? ' (simulación)' : ''));
        $antes = IntegridadInventario::huella();
        $resultado = null;

        try {
            DB::transaction(function () use ($prefijos, $antes, &$resultado) {
                $resultado = AsignadorCodigos::numerarTodo($prefijos);
                $resultado['prefijos'] = Marca::whereNotNull('prefijo_caja')->orderBy('nombre')->pluck('prefijo_caja', 'nombre')->all();
                $resultado['cajas'] = EtiquetasCajas::cajas();

                if (IntegridadInventario::huella() !== $antes) {
                    throw new RuntimeException('Cambió la huella de los datos originales del inventario: no se aplica nada.');
                }
                if ($this->option('dry-run')) {
                    throw new SimulacionTerminada;
                }
            });
        } catch (SimulacionTerminada) {
            // Simulación: la transacción ya se deshizo.
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($resultado === null) {
            return self::FAILURE;
        }
        $this->informe($resultado);

        return self::SUCCESS;
    }

    /** @param  array{asignados: list<array<string, mixed>>, sin_modelo: list<array<string, mixed>>, prefijos: array<string, string>, cajas: list<array<string, mixed>>}  $r */
    private function informe(array $r): void
    {
        $porMarca = collect($r['asignados'])->groupBy('marca');
        $cajas = collect($r['cajas'])->groupBy('marca');

        $this->table(['Marca', 'Prefijo', 'Artículos', 'Números', 'Desde', 'Hasta', 'Cajas', 'Compartidas'],
            $porMarca->map(function ($filas, $marca) use ($r, $cajas) {
                $codigos = $filas->pluck('codigo')->sort(SORT_NATURAL)->values();
                $numeros = $codigos->map(fn ($c) => explode('/', explode('-', $c)[1] ?? '')[0])->unique();

                return [$marca, $r['prefijos'][$marca] ?? '?', $filas->count(), $numeros->count(), $codigos->first(), $codigos->last(),
                    ($cajas[$marca] ?? collect())->count(), ($cajas[$marca] ?? collect())->filter(fn ($c) => count($c['codigos']) > 1)->count()];
            })->values()->all());

        $total = count($r['cajas']);
        $this->line('Asignados: '.count($r['asignados']).' · Cajas con stock: '.$total.' · Hojas A4 (6 etiquetas): '.(int) ceil($total / 6));

        // Mismo modelo y variante con otro color (o repetidos): el código lleva un agregado.
        $agregados = collect($r['asignados'])->filter(fn ($a) => preg_match('/-\d{3,4}(\/[A-Z]{1,2})?-/', $a['codigo']) === 1);
        if ($agregados->isNotEmpty()) {
            $this->warn('Códigos con agregado (mismo modelo y variante): revisar.');
            $this->table(['Id', 'Código', 'Modelo'], $agregados->map(fn ($a) => [$a['id'], $a['codigo'], $a['modelo']])->values()->all());
        }

        if ($r['sin_modelo'] !== []) {
            $this->warn('Sin marca o sin modelo principal (no se numeraron: asignar a mano desde el formulario):');
            $this->table(['Id', 'Marca', 'Texto original'], array_map(fn ($a) => [$a['id'], $a['marca'], $a['texto']], $r['sin_modelo']));
        }

        if ($this->option('detalle')) {
            $this->table(['Código', 'Modelo', 'Stock'], collect($r['asignados'])->map(fn ($a) => [$a['codigo'], $a['modelo'], $a['stock']])->all());
        }
    }
}
