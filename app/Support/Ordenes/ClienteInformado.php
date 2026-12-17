<?php

namespace App\Support\Ordenes;

use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\MejorasOrdenes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Cliente informado»: alguien del taller confirma que ya le avisó al cliente que puede pasar a buscar el equipo.
 * Guarda quién y cuándo. No envía ningún mensaje. Si la orden vuelve al trabajo, la marca se borra.
 */
final class ClienteInformado
{
    public const ESTADOS = ['listo_para_retirar', 'sin_reparacion', 'cancelado'];

    public static function puede(User $usuario): bool
    {
        return $usuario->can('ordenes.editar') || $usuario->can('ordenes.trabajar');
    }

    public static function marcar(OrdenReparacion $orden, bool $informado, User $usuario): void
    {
        MejorasOrdenes::exigir();
        DB::transaction(function () use ($orden, $informado, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if (! in_array($orden->estado, self::ESTADOS, true)) {
                throw ValidationException::withMessages(['orden' => 'Solo se marca «Cliente informado» en una orden lista para retirar o para devolver.']);
            }
            if (($orden->cliente_informado_at !== null) === $informado) {
                return;
            }
            $orden->forceFill(['cliente_informado_at' => $informado ? now() : null, 'cliente_informado_por' => $informado ? $usuario->id : null])->save();
            RegistroActividad::registrar('ordenes', 'cliente_informado', 'info',
                $informado ? "{$orden->numero}: cliente informado" : "{$orden->numero}: se quitó la marca «Cliente informado»", ['sujeto' => $orden, 'usuario' => $usuario]);
        });
    }

    /** La orden volvió al trabajo: el aviso anterior ya no vale. */
    public static function alCambiarEstado(OrdenReparacion $orden, string $nuevo): void
    {
        if (MejorasOrdenes::migrada() && $orden->cliente_informado_at !== null && in_array($nuevo, Tecnicos::ESTADOS_TOMABLES, true)) {
            $orden->forceFill(['cliente_informado_at' => null, 'cliente_informado_por' => null])->save();
        }
    }

    /**
     * @return array{puede: bool, fecha: ?string, usuario: ?string}|null null = no corresponde en este estado
     */
    public static function paraMostrar(OrdenReparacion $orden, User $usuario): ?array
    {
        if (! MejorasOrdenes::migrada() || ! in_array($orden->estado, self::ESTADOS, true)) {
            return null;
        }

        return [
            'puede' => self::puede($usuario),
            'fecha' => $orden->cliente_informado_at?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m H:i'),
            'usuario' => $orden->cliente_informado_por ? $orden->informadoPor?->name : null,
        ];
    }
}
