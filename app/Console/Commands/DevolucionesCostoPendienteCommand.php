<?php

namespace App\Console\Commands;

use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\Etapa22;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Etapa 22 (D): diferencias de costo heredadas, SOLO LECTURA.
 *
 * Antes de esta etapa, el asiento «cmv_devolucion» devolvía a mercaderías el costo de TODAS
 * las líneas de una devolución, también de las separadas para revisión (que no entraron al
 * stock). Esos asientos no se modifican: cada línea vieja queda marcada
 * (costo_revertido_historico) y se corrige sola al resolverla —si se descarta, la
 * sincronización crea «correccion_cmv_devolucion_detalle:{id}»; si vuelve al stock, el costo
 * ya estaba bien—. Este comando lista las que siguen sin resolver y su costo.
 */
#[Signature('devoluciones:costo-pendiente {--demo : Revisa la base de demostración en lugar de la real}')]
#[Description('Lista los productos devueltos en revisión cuyo costo ya se devolvió a mercaderías (solo lectura)')]
class DevolucionesCostoPendienteCommand extends Command
{
    public function handle(): int
    {
        if ($this->option('demo')) {
            if (! ModoDemo::disponible()) {
                $this->error('La base de demostración no está disponible.');

                return self::FAILURE;
            }

            return ModoDemo::usar(fn () => $this->listar());
        }

        return $this->listar();
    }

    private function listar(): int
    {
        $this->info('Base: '.DB::connection()->getDatabaseName().' (solo lectura)');
        if (! Etapa22::migrada()) {
            $this->warn('Esta base todavía no tiene la etapa 22: no hay nada que revisar.');

            return self::SUCCESS;
        }
        $filas = DB::table('venta_devolucion_detalles as dd')->join('venta_detalles as vd', 'vd.id', '=', 'dd.venta_detalle_id')
            ->join('venta_devoluciones as d', 'd.id', '=', 'dd.devolucion_id')->join('ventas as v', 'v.id', '=', 'd.venta_id')
            ->where('dd.costo_revertido_historico', true)->whereIn('dd.estado', ['pendiente_revision', 'revision_tecnica'])
            ->orderBy('dd.id')->get(['dd.id', 'v.numero', 'vd.descripcion', 'dd.cantidad', 'vd.costo_unitario']);
        $total = '0.00';
        $tabla = $filas->map(function ($f) use (&$total) {
            $costo = $f->costo_unitario === null ? '0.00' : Dinero::normalizar(bcmul((string) $f->costo_unitario, (string) (int) $f->cantidad, 2));
            $total = Dinero::sumar($total, $costo);

            return [$f->id, $f->numero, $f->descripcion, $f->cantidad, Dinero::formatear($costo)];
        })->all();
        if ($tabla === []) {
            $this->info('No hay productos en revisión con costo devuelto de más.');

            return self::SUCCESS;
        }
        $this->table(['Ítem', 'Venta', 'Producto', 'Cant.', 'Costo ya devuelto'], $tabla);
        $this->line('Total: '.Dinero::formatear($total).'. Se corrige al resolver cada producto desde la venta (descartado = corrección contable).');

        return self::SUCCESS;
    }
}
