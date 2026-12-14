<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Tesoreria\CuentaDesconocida;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pasa el saldo sin cuenta asignada a las cuentas del sistema: «Cuenta desconocida» (transferencia) y «Efectivo
 * desconocido» (efectivo). Cada una se crea si falta. Usa una transferencia entre cuentas con fecha de hoy; los cobros y
 * gastos viejos no se tocan.
 *
 * - Sin opciones: solo muestra lo que haría (simulación, no escribe nada).
 * - --aplicar: crea las cuentas que falten con saldo para pasar y registra el traspaso. Repetirlo no duplica.
 * - --usuario=ID: quién queda como autor (por defecto, el primer superadministrador).
 */
#[Signature('tesoreria:cuenta-desconocida {--aplicar : Guardar (sin esto solo se muestra)} {--usuario= : Id del usuario autor}')]
#[Description('Pasa el saldo sin cuenta asignada (efectivo y transferencia) a las cuentas del sistema.')]
class CuentaDesconocidaCommand extends Command
{
    public function handle(): int
    {
        $this->line('Base: '.DB::connection()->getDatabaseName());
        $usuario = User::query()->find((int) ($this->option('usuario') ?: (config('permisos.superadministradores')[0] ?? 0)));
        if ($usuario === null) {
            $this->error('No encontré el usuario autor. Indicalo con --usuario=ID.');

            return self::FAILURE;
        }
        foreach (CuentaDesconocida::SISTEMA as $medio => [$nombre]) {
            $id = CuentaDesconocida::id($medio);
            $this->line("«{$nombre}» ({$medio}): ".($id === null ? 'no existe' : "existe (#{$id})")
                .'. Sin asignar: '.Dinero::formatear(CuentaDesconocida::saldoSinAsignar($medio))
                .' en '.DB::table('caja_movimientos')->where('medio', $medio)->whereNull('cuenta_financiera_id')->count().' movimientos.');
        }

        if (! $this->option('aplicar')) {
            $this->info('Simulación: no se guardó nada. Para aplicar: --aplicar');

            return self::SUCCESS;
        }
        foreach (CuentaDesconocida::traspasarSinAsignar($usuario) as $medio => $pasado) {
            $this->info('Listo. '.CuentaDesconocida::SISTEMA[$medio][0].': traspasado '.Dinero::formatear($pasado).'.');
        }

        return self::SUCCESS;
    }
}
