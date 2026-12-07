<?php

namespace App\Support\Ordenes;

use App\Models\OrdenReparacion;
use App\Models\OrdenReserva;
use App\Models\User;
use App\Support\Numerador;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Número de orden reservado para la vista previa (etapa 15).
 *
 * - Al abrir la vista previa se reserva un número real: el mismo que va a tener la orden.
 * - Si se vuelve a corregir, el número se libera y lo toma la próxima vista previa (de
 *   quien sea): cancelar no deja huecos en la numeración.
 * - La reserva de alguien que abandonó la pantalla vence a los 30 minutos y vuelve a
 *   quedar disponible.
 * - Confirmar usa la reserva una sola vez: un doble clic o un reintento devuelven la
 *   misma orden en lugar de crear otra.
 * - Un número asignado a una orden nunca se reutiliza (la serie del Numerador solo avanza).
 * - Etapa 16B: la reserva es de la serie del tipo de cliente elegido en la orden (OR-F
 *   minorista, OR-M mayorista). Si se cambia antes de confirmar, la reserva no sirve y hay
 *   que volver a la vista previa.
 */
final class ReservaNumero
{
    public const VENCE_MINUTOS = 30;

    /** @return array{numero: string, token: string} */
    public static function reservar(User $usuario, string $serie): array
    {
        return DB::transaction(function () use ($usuario, $serie) {
            $prefijo = $serie.'-';
            // 1) Su propia reserva sin usar (por ejemplo, volvió a la vista previa).
            $reserva = OrdenReserva::query()->where('estado', 'reservada')->where('user_id', $usuario->id)
                ->where('numero', 'like', $prefijo.'%')->orderBy('numero')->lockForUpdate()->first();
            // 2) El menor número liberado (o reservado y abandonado).
            $reserva ??= OrdenReserva::query()->where('numero', 'like', $prefijo.'%')
                ->where(fn ($q) => $q->where('estado', 'liberada')
                    ->orWhere(fn ($q) => $q->where('estado', 'reservada')->where('updated_at', '<', now()->subMinutes(self::VENCE_MINUTOS))))
                ->orderBy('numero')->lockForUpdate()->first();
            // 3) Uno nuevo de la serie.
            $reserva ??= new OrdenReserva(['numero' => Numerador::siguiente($serie)]);

            $reserva->fill(['estado' => 'reservada', 'user_id' => $usuario->id, 'token' => Str::random(40)]);
            $reserva->updated_at = now();
            $reserva->save();

            return ['numero' => $reserva->numero, 'token' => $reserva->token];
        });
    }

    /** Volver a corregir: el número queda libre para la próxima vista previa. */
    public static function liberar(string $token, User $usuario): void
    {
        OrdenReserva::query()->where('token', $token)->where('user_id', $usuario->id)->where('estado', 'reservada')
            ->update(['estado' => 'liberada', 'token' => null, 'user_id' => null, 'updated_at' => now()]);
    }

    /**
     * Dentro de la transacción del alta. Devuelve el número a usar, o la orden ya creada
     * con esta reserva (doble envío).
     *
     * @return array{numero: string, existente: ?OrdenReparacion, reserva: OrdenReserva}
     */
    public static function tomar(string $token, User $usuario, string $serie): array
    {
        $reserva = OrdenReserva::query()->where('token', $token)->lockForUpdate()->first();
        if ($reserva === null || (int) $reserva->user_id !== $usuario->id) {
            throw ValidationException::withMessages(['reserva_token' => 'La reserva del número venció. Revisá la vista previa de nuevo.']);
        }
        if ($reserva->estado === 'usada') {
            return ['numero' => $reserva->numero, 'existente' => OrdenReparacion::query()->find($reserva->orden_id), 'reserva' => $reserva];
        }
        if ($reserva->estado !== 'reservada') {
            throw ValidationException::withMessages(['reserva_token' => 'La reserva del número venció. Revisá la vista previa de nuevo.']);
        }
        if (! str_starts_with($reserva->numero, $serie.'-')) {
            throw ValidationException::withMessages(['reserva_token' => 'Cambió el tipo de cliente (minorista o mayorista). Revisá la vista previa de nuevo.']);
        }

        return ['numero' => $reserva->numero, 'existente' => null, 'reserva' => $reserva];
    }

    public static function marcarUsada(OrdenReserva $reserva, OrdenReparacion $orden): void
    {
        $reserva->forceFill(['estado' => 'usada', 'orden_id' => $orden->id])->save();
    }
}
