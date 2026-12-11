<?php

namespace App\Support\Demo;

use App\Models\User;
use App\Support\Permisos\Permisos;
use App\Support\Simulacion\Motor\AislamientoViolado;
use App\Support\Simulacion\Motor\GuardiaAislamiento;
use Illuminate\Support\Facades\Log;

/**
 * Entorno de trabajo: PRODUCCIÓN (base real) o DEMO (base de demostración). Lo elige el
 * Programador en Preferencias y vale para toda la aplicación (AplicarModoSimulacion).
 */
final class Entorno
{
    public const PRODUCCION = 'produccion';

    public const DEMO = 'demo';

    /** Encabezado con el entorno que muestra la pestaña que hace el pedido (resources/js/lib/entorno.ts). */
    public const ENCABEZADO = 'X-MobilPro-Entorno';

    /** Entorno elegido por el usuario. */
    public static function de(?User $usuario): string
    {
        return $usuario?->enSimulacion() ? self::DEMO : self::PRODUCCION;
    }

    /** Entorno en el que se está operando en este momento (según la conexión). */
    public static function actual(): string
    {
        return ModoDemo::activo() ? self::DEMO : self::PRODUCCION;
    }

    /** Solo el rol Programador (el verdadero, no la vista elegida), con la cuenta activa. */
    public static function puedeCambiar(?User $usuario): bool
    {
        return $usuario !== null && $usuario->estaActivo() && Permisos::rol($usuario) === 'admin_programador';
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
}
