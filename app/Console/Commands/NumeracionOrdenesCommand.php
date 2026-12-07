<?php

namespace App\Console\Commands;

use App\Support\Numeracion\RenumeracionHistorica;
use App\Support\Numerador;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Numeración comercial (etapa 16B): muestra los contadores, las órdenes y ventas que todavía
 * tienen número viejo y las órdenes pendientes de clasificar (sin evidencia de si el
 * cliente era minorista o mayorista).
 *
 * - Sin opciones: solo muestra (no escribe nada).
 * - --clasificar=ID:minorista (o :mayorista): registra la categoría de una orden pendiente,
 *   decidida por una persona. Solo para órdenes con número viejo y sin categoría.
 * - --aplicar: guarda las clasificaciones y renumera lo que tenga evidencia (idempotente).
 * - --database=demo: trabaja sobre la base de demostración (por defecto, la real).
 *
 * Ej.: php artisan ordenes:numeracion --clasificar=7:minorista --aplicar
 */
#[Signature('ordenes:numeracion {--clasificar=* : ID:minorista o ID:mayorista} {--aplicar : Guardar (sin esto solo se muestra)} {--database= : Conexión (por defecto la real)}')]
#[Description('Estado de la numeración OR-F / OR-M / VT y renumeración de documentos viejos (etapa 16B).')]
class NumeracionOrdenesCommand extends Command
{
    public function handle(): int
    {
        $db = DB::connection($this->option('database') ?: config('database.real'));
        $this->line("Base: {$db->getDatabaseName()} (conexión {$db->getName()})");

        $clasificar = [];
        foreach ((array) $this->option('clasificar') as $c) {
            if (! preg_match('/^(\d+):(minorista|mayorista)$/', (string) $c, $m)) {
                $this->error("Formato inválido: «{$c}». Usá ID:minorista o ID:mayorista.");

                return self::FAILURE;
            }
            $orden = $db->table('ordenes_reparacion')->where('id', (int) $m[1])->first(); // todas las columnas: sirve antes y después de migrar
            if ($orden === null || ($orden->numero_anterior ?? null) !== null || Numerador::categoriaValida($orden->categoria_cliente ?? null)
                || str_starts_with($orden->numero, Numerador::ORDEN_MINORISTA.'-') || str_starts_with($orden->numero, Numerador::ORDEN_MAYORISTA.'-')) {
                $this->error("La orden #{$m[1]} no está pendiente de clasificación. No se cambió nada.");

                return self::FAILURE;
            }
            $clasificar[(int) $m[1]] = $m[2];
        }

        $this->table(['Contador', 'Último'], $db->table('numeradores')->orderBy('clave')->get(['clave', 'ultimo'])->map(fn ($n) => [$n->clave, $n->ultimo])->all());

        if (! $this->option('aplicar')) {
            $plan = RenumeracionHistorica::planificar($db, $clasificar);
            $this->info('Órdenes a renumerar: '.count($plan['ordenes']).' · ventas: '.count($plan['ventas']).' · pendientes de clasificar: '.count($plan['pendientes']));
            foreach ($plan['ordenes'] as $o) {
                $this->line("  #{$o['id']} {$o['numero']} → serie ".Numerador::serieDeOrden($o['categoria'])." ({$o['evidencia']})");
            }
            foreach ($plan['pendientes'] as $p) {
                $this->warn("  pendiente #{$p['id']} {$p['numero']}: {$p['motivo']}. Indicios: {$p['indicios']}");
            }
            $this->line('Sin --aplicar no se guardó nada.');

            return self::SUCCESS;
        }

        $resultado = RenumeracionHistorica::aplicar($db, $clasificar);
        foreach ($resultado['ordenes'] as $o) {
            $this->line("  orden #{$o['id']}: {$o['anterior']} → {$o['nuevo']} ({$o['categoria']}; {$o['evidencia']})");
        }
        foreach ($resultado['ventas'] as $v) {
            $this->line("  venta #{$v['id']}: {$v['anterior']} → {$v['nuevo']}");
        }
        foreach ($resultado['pendientes'] as $p) {
            $this->warn("  pendiente #{$p['id']} {$p['numero']}: {$p['motivo']}. Indicios: {$p['indicios']}");
        }
        $this->info('Renumeradas: '.count($resultado['ordenes']).' órdenes y '.count($resultado['ventas']).' ventas. Pendientes: '.count($resultado['pendientes']).'.');

        return self::SUCCESS;
    }
}
