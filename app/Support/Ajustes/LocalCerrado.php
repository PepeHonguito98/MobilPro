<?php

namespace App\Support\Ajustes;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Permisos\Permisos;
use Illuminate\Support\Carbon;

/**
 * «Local cerrado» (Preferencias): mientras está puesto, solo socios y programadores usan el sistema
 * (middleware LocalAbierto). Se guarda en la base real y rige también para quien ya tenía la sesión abierta.
 *
 * Se controla por rol y no por capacidad a propósito: un permiso individual no puede abrirle la puerta a otra persona.
 */
final class LocalCerrado
{
    public const CLAVE = 'local_cerrado';

    private const ROLES = ['admin_programador', 'socio'];

    public static function activo(): bool
    {
        return (bool) (self::leer()['cerrado'] ?? false);
    }

    /** ¿Entra con el local cerrado (y puede abrirlo o cerrarlo)? */
    public static function puedePasar(?User $usuario): bool
    {
        return $usuario !== null && $usuario->estaActivo()
            && (Permisos::esSuperadmin($usuario) || in_array(Permisos::rol($usuario), self::ROLES, true));
    }

    /** @return array{cerrado: bool, por: ?string, desde: ?string}|null null si la persona no lo administra */
    public static function paraFrontend(?User $usuario): ?array
    {
        if (! self::puedePasar($usuario)) {
            return null;
        }
        $v = self::leer();
        $cerrado = (bool) ($v['cerrado'] ?? false);

        return [
            'cerrado' => $cerrado,
            'por' => $cerrado ? ($v['por'] ?? null) : null,
            'desde' => $cerrado && isset($v['desde']) ? Carbon::parse($v['desde'])->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i') : null,
        ];
    }

    /** Devuelve false si ya estaba así (dos personas a la vez). */
    public static function cambiar(bool $cerrar, User $usuario): bool
    {
        if (self::activo() === $cerrar) {
            return false;
        }
        Ajuste::guardar(self::CLAVE, $cerrar ? ['cerrado' => true, 'por' => $usuario->name, 'desde' => now()->toIso8601String()] : ['cerrado' => false], $usuario);
        Auditoria::registrar($cerrar ? 'local.cerrado' : 'local.abierto', $usuario);

        return true;
    }

    private static function leer(): array
    {
        return (array) Ajuste::leer(self::CLAVE, []);
    }
}
