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
 * Crea «Cuenta desconocida» y le pasa el saldo de transferencias sin cuenta asignada (una transferencia entre cuentas,
 * con fecha de hoy; los cobros y gastos viejos no se tocan).
 *
 * - Sin opciones: solo muestra lo que haría (simulación, no escribe nada).
 * - --aplicar: crea la cuenta (si falta) y registra el traspaso. Repetirlo no duplica: el saldo sin asignar queda en 0.
 * - --usuario=ID: quién queda como autor (por defecto, el primer superadministrador).
 */
#[Signature('tesoreria:cuenta-desconocida {--aplicar : Guardar (sin esto solo se muestra)} {--usuario= : Id del usuario autor}')]
#[Description('Crea «Cuenta desconocida» y le pasa el saldo de transferencias sin cuenta asignada.')]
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
        $id = CuentaDesconocida::id();
        $saldo = CuentaDesconocida::saldoSinAsignar();
        $this->line('Cuenta: '.($id === null ? 'no existe (se crea)' : "existe (#{$id})"));
        $this->line('Saldo de transferencia sin asignar: '.Dinero::formatear($saldo)
            .' en '.DB::table('caja_movimientos')->where('medio', CuentaDesconocida::MEDIO)->whereNull('cuenta_financiera_id')->count().' movimientos.');

        if (! $this->option('aplicar')) {
            $this->info('Simulación: no se guardó nada. Para aplicar: --aplicar');

            return self::SUCCESS;
        }
        $pasado = CuentaDesconocida::traspasarSinAsignar($usuario);
        $this->info('Listo. Cuenta #'.CuentaDesconocida::id().'; traspasado: '.Dinero::formatear($pasado).'.');

        return self::SUCCESS;
    }
}
