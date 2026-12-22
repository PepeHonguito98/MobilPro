<?php

namespace App\Console\Commands;

use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\InventarioMovimiento;
use App\Models\OrdenReparacion;
use App\Models\Pedido;
use App\Models\Venta;
use App\Support\Avatar\Papelera;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa22;
use App\Support\Esquema\Pedidos as EsquemaPedidos;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Quita los datos de demostración (ClientesYOrdenesDemoSeeder): SOLO los registros
 * anotados en datos_demo. Nunca toca clientes ni órdenes reales.
 *
 * Por seguridad conserva (y avisa) lo que ya tiene operaciones reales encima:
 * - una orden demo con movimientos de cuenta corriente o de stock;
 * - un cliente demo con movimientos, ventas u órdenes que no son de la demo.
 *
 *   php artisan demo:retirar --dry-run     muestra qué se quitaría
 *   php artisan demo:retirar --confirmar   lo quita
 */
#[Signature('demo:retirar
    {--dry-run : Mostrar qué se quitaría sin tocar la base}
    {--confirmar : Necesario para quitar los datos}')]
#[Description('Quita los clientes y órdenes de demostración (solo los creados por la demo)')]
class RetirarDemoCommand extends Command
{
    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('No se usa en producción.');

            return self::FAILURE;
        }

        $ordenes = [];
        $conservar = [];
        foreach (DB::table('datos_demo')->where('tipo', 'orden')->orderBy('ref')->get() as $d) {
            $o = OrdenReparacion::withoutGlobalScope(Papelera::ALCANCE)->find($d->registro_id);
            if ($o === null) {
                $ordenes[] = [$d, null];

                continue;
            }
            $dinero = ClienteMovimiento::where('origen_type', 'orden')->where('origen_id', $o->id)->exists();
            $stock = InventarioMovimiento::where('origen_type', 'orden_repuesto')->whereIn('origen_id', $o->repuestos()->pluck('id'))->exists();
            if ($dinero || $stock) {
                $conservar[] = "{$o->numero} ({$d->ref}): tiene ".($dinero ? 'movimientos de cuenta corriente' : 'movimientos de stock');
            } else {
                $ordenes[] = [$d, $o];
            }
        }

        $idsOrdenesDemo = collect($ordenes)->map(fn ($x) => $x[1]?->id)->filter()->all();
        $clientes = [];
        foreach (DB::table('datos_demo')->where('tipo', 'cliente')->orderBy('ref')->get() as $d) {
            $c = Cliente::withTrashed()->find($d->registro_id);
            if ($c === null) {
                $clientes[] = [$d, null];

                continue;
            }
            $motivo = match (true) {
                ClienteMovimiento::where('cliente_id', $c->id)->exists() => 'tiene movimientos de cuenta corriente',
                Venta::withoutGlobalScope(Papelera::ALCANCE)->where('cliente_id', $c->id)->exists() => 'tiene ventas',
                EsquemaPedidos::migrada() && Pedido::where('cliente_id', $c->id)->exists() => 'tiene pedidos',
                OrdenReparacion::withoutGlobalScope(Papelera::ALCANCE)->where('cliente_id', $c->id)->whereNotIn('id', $idsOrdenesDemo)->exists() => 'tiene órdenes que no se quitan',
                default => null,
            };
            if ($motivo) {
                $conservar[] = "{$c->nombreCompleto()} ({$d->ref}): {$motivo}";
            } else {
                $clientes[] = [$d, $c];
            }
        }

        $this->table(['Concepto', 'Cantidad'], [
            ['órdenes demo a quitar', count(array_filter($ordenes, fn ($x) => $x[1]))],
            ['clientes demo a quitar', count(array_filter($clientes, fn ($x) => $x[1]))],
            ['registros demo que se conservan', count($conservar)],
        ]);
        foreach ($conservar as $c) {
            $this->warn("Se conserva: {$c}");
        }

        if ($this->option('dry-run') || ! $this->option('confirmar')) {
            $this->line($this->option('dry-run') ? 'Simulación: no se modificó nada.' : 'Para quitarlos, repetí con --confirmar.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($ordenes, $clientes) {
            foreach ($ordenes as [$d, $o]) {
                // Las tablas de la orden (historial, checklist, cotizaciones…) se borran en cascada.
                // Correcciones funcionales: verificación del equipo y control de calidad no tienen
                // cascada (se protegen en las órdenes reales): las de la orden demo se quitan antes.
                if ($o !== null && Correcciones::migrada($o->getConnectionName())) {
                    $db = $o->getConnection();
                    $controles = $db->table('orden_controles_calidad')->where('orden_id', $o->id)->pluck('id');
                    $db->table('orden_control_items')->whereIn('control_id', $controles)->delete();
                    $db->table('orden_controles_calidad')->whereIn('id', $controles)->delete();
                    $db->table('orden_equipo_cambios')->where('orden_id', $o->id)->delete();
                    // Tramos del reloj automático de la orden demo (sin dinero ni stock).
                    $db->table('orden_tiempos')->where('orden_id', $o->id)->delete();
                }
                // Etapa 22: cambios, autoría de datos, notas y fallas de la orden no tienen cascada
                // (protegen el historial de las órdenes reales): los de la orden demo se quitan antes.
                if ($o !== null && Etapa22::migrada($o->getConnectionName())) {
                    $db = $o->getConnection();
                    foreach (['orden_cambios', 'orden_campo_autoria', 'orden_notas', 'orden_fallas'] as $tabla) {
                        $db->table($tabla)->where('orden_id', $o->id)->delete();
                    }
                }
                // O3: equipos prestados al cliente de la orden demo (sin cascada).
                if ($o !== null && $o->getConnection()->getSchemaBuilder()->hasTable('prestamos_equipo')) {
                    $o->getConnection()->table('prestamos_equipo')->where('orden_id', $o->id)->delete();
                }
                // P01 v3: mensajes al cliente de la orden demo (sin cascada, como las notas).
                if ($o !== null && $o->getConnection()->getSchemaBuilder()->hasTable('orden_mensajes_cliente')) {
                    $o->getConnection()->table('orden_mensajes_cliente')->where('orden_id', $o->id)->delete();
                }
                $o?->delete();
                DB::table('datos_demo')->where('id', $d->id)->delete();
            }
            foreach ($clientes as [$d, $c]) {
                if ($c !== null && Correcciones::migrada($c->getConnectionName())) {
                    $c->getConnection()->table('cliente_categoria_cambios')->where('cliente_id', $c->id)->delete();
                }
                $c?->forceDelete(); // contactos y datos fiscales en cascada
                DB::table('datos_demo')->where('id', $d->id)->delete();
            }
        });
        $this->info('Datos de demostración quitados. Los números de orden usados no se reutilizan.');

        return self::SUCCESS;
    }
}
