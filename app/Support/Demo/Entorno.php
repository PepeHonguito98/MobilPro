<?php

namespace App\Support\Demo;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\User;
use App\Support\Permisos\Permisos;
use App\Support\Simulacion\Motor\AislamientoViolado;
use App\Support\Simulacion\Motor\GuardiaAislamiento;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Base en la que se trabaja: PRODUCCIÓN (la real), DEMO (datos ficticios) o PRUEBA (copia de la real, CopiaReal).
 *
 * La elige el Programador en Preferencias, para todo el sistema (ajuste «entorno_sistema») o solo para su cuenta
 * (users.preferencias['entorno'], que manda sobre la general). Para sumar otra base: agregarla a ENTORNOS, conexion() y
 * verificada(), con su conexión en config/database.php.
 */
final class Entorno
{
    public const PRODUCCION = 'produccion';

    public const DEMO = 'demo';

    public const PRUEBA = 'prueba';

    /** clave => nombre */
    public const ENTORNOS = [self::PRODUCCION => 'PRODUCCIÓN', self::DEMO => 'DEMO', self::PRUEBA => 'PRUEBA'];

    /** Ajuste con la base de todo el sistema. */
    public const AJUSTE = 'entorno_sistema';

    /** Encabezado con el entorno que muestra la pestaña que hace el pedido (resources/js/lib/entorno.ts). */
    public const ENCABEZADO = 'X-MobilPro-Entorno';

    /** Entorno en el que trabaja el usuario: el propio (Programador) o el de todo el sistema. */
    public static function de(?User $usuario): string
    {
        return $usuario === null ? self::PRODUCCION : (self::propio($usuario) ?? self::delSistema());
    }

    /** El elegido para todo el sistema. */
    public static function delSistema(): string
    {
        return self::valido(Ajuste::leer(self::AJUSTE)) ?? self::PRODUCCION;
    }

    /** El que el Programador eligió solo para su cuenta; null = el del sistema. La preferencia de otra persona no cuenta. */
    public static function propio(User $usuario): ?string
    {
        $preferencias = (array) $usuario->preferencias;
        $elegido = self::valido($preferencias['entorno'] ?? null)
            // Preferencia anterior a la base PRUEBA.
            ?? (($preferencias['simulacion'] ?? false) ? self::DEMO : null);

        return $elegido !== null && self::puedeCambiar($usuario) ? $elegido : null;
    }

    /** Guarda la elección para la cuenta (null = la del sistema). */
    public static function elegirPropio(User $usuario, ?string $entorno): void
    {
        $preferencias = (array) $usuario->preferencias;
        unset($preferencias['simulacion'], $preferencias['entorno']);
        $usuario->forceFill(['preferencias' => $entorno === null ? $preferencias : $preferencias + ['entorno' => $entorno]])->save();
    }

    public static function elegirDelSistema(string $entorno, ?User $usuario): void
    {
        $anterior = self::delSistema();
        if ($anterior === $entorno) {
            return;
        }
        Ajuste::guardar(self::AJUSTE, $entorno, $usuario);
        if ($usuario !== null) {
            Auditoria::registrar('entorno.sistema', $usuario, ['base' => $anterior], ['base' => $entorno]);
        }
    }

    /** Entorno en el que se está operando en este momento (según la conexión). */
    public static function actual(): string
    {
        return match (DB::getDefaultConnection()) {
            ModoDemo::CONEXION => self::DEMO,
            CopiaReal::CONEXION => self::PRUEBA,
            default => self::PRODUCCION,
        };
    }

    /** ¿Se está operando en una base que no es la real? (ModoDemo::activo() es solo la DEMO, con su simulador). */
    public static function dePrueba(): bool
    {
        return self::actual() !== self::PRODUCCION;
    }

    public static function conexion(string $entorno): string
    {
        return match ($entorno) {
            self::DEMO => ModoDemo::CONEXION,
            self::PRUEBA => CopiaReal::CONEXION,
            default => ModoDemo::conexionReal(),
        };
    }

    /** Solo el rol Programador (el verdadero, no la vista elegida), con la cuenta activa. */
    public static function puedeCambiar(?User $usuario): bool
    {
        return $usuario !== null && $usuario->estaActivo() && Permisos::rol($usuario) === 'admin_programador';
    }

    /** ¿La base está preparada y es con certeza una base distinta de la real? */
    public static function verificada(string $entorno): bool
    {
        return match ($entorno) {
            self::PRODUCCION => true,
            self::DEMO => self::demoVerificada(),
            self::PRUEBA => CopiaReal::verificada(),
            default => false,
        };
    }

    /** ¿La base demo está preparada y es con certeza una base distinta de la real? */
    public static function demoVerificada(): bool
    {
        if (! ModoDemo::disponible()) {
            return false;
        }
        try {
            ModoDemo::usar(fn () => GuardiaAislamiento::verificar());

            return true;
        } catch (AislamientoViolado $e) {
            // Sin report(): registraría la alerta en la base real.
            Log::critical('Base DEMO no verificada: '.$e->getMessage());

            return false;
        }
    }

    /** Una cuenta creada después de la copia no está en la otra base: se agregan todas las que falten (la real solo se lee). */
    public static function asegurarCuenta(User $usuario, string $entorno): void
    {
        $destino = DB::connection(self::conexion($entorno));
        if ($destino->table('users')->where('id', $usuario->id)->exists()) {
            return;
        }
        $existentes = $destino->table('users')->pluck('id')->flip();
        $reales = DB::connection(ModoDemo::conexionReal())->table('users')->where('id', '<', PreparadorDemo::ID_ACTORES)->get(['id', 'name', 'email']);
        foreach ($reales->reject(fn ($u) => $existentes->has($u->id)) as $u) {
            // Sin su contraseña: el ingreso es siempre por la real. insertOrIgnore: dos pedidos a la vez pueden agregar la misma.
            $destino->table('users')->insertOrIgnore([
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'password' => Hash::make(Str::random(64)), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private static function valido(mixed $entorno): ?string
    {
        return is_string($entorno) && isset(self::ENTORNOS[$entorno]) ? $entorno : null;
    }
}
