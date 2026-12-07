<?php

namespace App\Console\Commands;

use App\Models\Auditoria;
use App\Models\User;
use App\Models\UsuarioRol;
use App\Support\Permisos\Permisos;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Asigna el rol de una cuenta existente desde la consola (etapa 16A), con controles:
 * - hay que confirmar el nombre exacto de la cuenta (además del id);
 * - no crea usuarios ni cambia contraseñas, permisos ni ninguna otra fila;
 * - queda en la auditoría como hecho por "Consola";
 * - sin --aplicar solo muestra lo que haría.
 *
 * Ej.: php artisan usuarios:rol 1 admin_programador --nombre="Pablo Alejandro Mansilla Ferro" --aplicar
 */
#[Signature('usuarios:rol {usuario : Id de la cuenta} {rol : admin_programador, socio, vendedor, tecnico o asistente} {--nombre= : Nombre exacto de la cuenta, como control} {--aplicar : Guardar el cambio (sin esto solo se muestra)}')]
#[Description('Asigna el rol de una cuenta existente verificando id y nombre (etapa 16A).')]
class UsuarioRolCommand extends Command
{
    public function handle(): int
    {
        $rol = (string) $this->argument('rol');
        if (! isset(Permisos::ROLES[$rol])) {
            $this->error('Rol desconocido. Opciones: '.implode(', ', array_keys(Permisos::ROLES)).'.');

            return self::FAILURE;
        }
        $usuario = User::on(config('database.real'))->find((int) $this->argument('usuario'));
        if ($usuario === null) {
            $this->error('No existe una cuenta con ese id.');

            return self::FAILURE;
        }
        if ($this->option('nombre') === null || $usuario->name !== $this->option('nombre')) {
            $this->error("El nombre no coincide con la cuenta #{$usuario->id}. No se cambió nada.");

            return self::FAILURE;
        }
        if ($rol === 'admin_programador' && ! Permisos::esProtegido($usuario)) {
            $this->error('El rol Admin programador desde la consola solo se asigna a ids de config("permisos.superadministradores").');

            return self::FAILURE;
        }

        $actual = $usuario->rol();
        $this->line("Cuenta #{$usuario->id} ({$usuario->name}): rol actual ".($actual ?? 'ninguno')." → {$rol}.");
        if ($actual === $rol) {
            $this->info('Ya tiene ese rol. No se cambió nada.');

            return self::SUCCESS;
        }
        if (! $this->option('aplicar')) {
            $this->warn('Simulación: agregá --aplicar para guardarlo.');

            return self::SUCCESS;
        }

        DB::connection(config('database.real'))->transaction(function () use ($usuario, $rol, $actual) {
            UsuarioRol::query()->updateOrCreate(['user_id' => $usuario->id], ['rol' => $rol]);
            Auditoria::registrar('usuario.rol', $usuario, ['rol' => $actual], ['rol' => $rol], 'Asignación inicial de la etapa 16A (consola).', null);
        });
        $this->info('Rol asignado y registrado en la auditoría.');

        return self::SUCCESS;
    }
}
