<?php

namespace App\Support\Finanzas\Contabilizadores;

use App\Support\Clientes\Dinero;
use App\Support\Finanzas\Contabilidad;
use Illuminate\Support\Facades\DB;

/**
 * Etapa 21.9: cargos y ajustes manuales de cuenta corriente, solo si el negocio eligió su
 * contrapartida (Contabilidad::cuentaCargosManuales). Cargo (deuda) → Clientes al debe;
 * a favor → Clientes al haber. Su reversión revierte el asiento. Los movimientos nunca se
 * modifican.
 */
final class ContabilizadorCuentaCorriente
{
    public static function ejecutar(ContextoSincronizacion $c): void
    {
        if (($contra = Contabilidad::cuentaCargosManuales()) === null) {
            return;
        }
        $clientes = Contabilidad::cuenta('clientes');
        $manuales = DB::table('cliente_movimientos')->whereNull('origen_type')->orderBy('id')
            ->get(['id', 'tipo', 'signo', 'importe', 'fecha', 'concepto', 'movimiento_revertido_id'])->keyBy('id');
        foreach ($manuales as $m) {
            $imp = Dinero::normalizar((string) $m->importe);
            if (in_array($m->tipo, ['cargo', 'ajuste'], true)) {
                $lineas = (int) $m->signo < 0 ? [[$clientes, $imp, '0'], [$contra, '0', $imp]] : [[$contra, $imp, '0'], [$clientes, '0', $imp]];
                $c->crear("cc_manual:{$m->id}", $c->dia($m->fecha), "Cuenta corriente: {$m->concepto}", $lineas);
            } elseif ($m->tipo === 'reversion' && ($orig = $manuales->get($m->movimiento_revertido_id)) && in_array($orig->tipo, ['cargo', 'ajuste'], true)) {
                $c->revertir("cc_manual:{$orig->id}", "cc_manual:{$m->id}", "Reversión en cuenta corriente: {$m->concepto}", $c->dia($m->fecha));
            }
        }
    }
}
