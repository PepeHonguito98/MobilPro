<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\Socio;
use App\Support\Demo\Entorno;
use App\Support\Esquema\PersonalHoras;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * MODO AVATAR sobre los socios (Finanzas → Cuentas): eliminar un socio. Si tiene aportes o retiros, pasan antes a
 * otro socio (los importes, la caja y los asientos no cambian); después se borra. Queda en el historial de
 * intervenciones con su motivo.
 */
final class Socios
{
    public const MODULO = 'socio';

    /** Cantidad de aportes y retiros registrados a nombre del socio. */
    public static function movimientos(Socio $s): int
    {
        return DB::table('movimientos_socios')->where('socio_id', $s->id)->count();
    }

    /** @return int movimientos pasados al socio destino */
    public static function eliminar(Socio $socio, ?int $destinoId, Intervencion $i): int
    {
        return DB::transaction(function () use ($socio, $destinoId, $i) {
            $s = Socio::query()->lockForUpdate()->findOrFail($socio->id);
            $cantidad = self::movimientos($s);
            $destino = null;
            if ($cantidad > 0) {
                $destino = $destinoId === null ? null : Socio::query()->lockForUpdate()->find($destinoId);
                if ($destino === null || $destino->id === $s->id) {
                    throw ValidationException::withMessages(['destino_id' => "«{$s->nombre}» tiene {$cantidad} aportes o retiros: elegí a qué socio pasarlos."]);
                }
                // El modelo prohíbe editar estos registros: excepción del MODO AVATAR, sin tocar importes ni asientos.
                DB::table('movimientos_socios')->where('socio_id', $s->id)->update(['socio_id' => $destino->id]);
                if (PersonalHoras::migrada()) {
                    DB::table('modulo_apartados')->where('socio_id', $s->id)->update(['socio_id' => $destino->id]);
                }
            }
            try {
                DB::table('socios')->where('id', $s->id)->delete(); // el modelo prohíbe borrar socios: excepción del MODO AVATAR
            } catch (QueryException) {
                throw ValidationException::withMessages(['socio' => "«{$s->nombre}» todavía tiene registros que lo usan: no se eliminó nada."]);
            }
            AvatarIntervencion::create([
                'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
                'modulo_id' => $s->id, 'referencia' => Str::limit("Socio {$s->nombre}", 30, ''), 'operacion' => 'socio_eliminar', 'entidad' => self::MODULO,
                'registro_id' => $s->id, 'campo' => Str::limit($s->nombre, 190, ''), 'anterior' => ['texto' => $s->nombre.($s->activo ? '' : ' (desactivado)')],
                'nuevo' => ['texto' => 'Eliminado'.($destino !== null ? " ({$cantidad} aportes o retiros pasados a «{$destino->nombre}»)" : '')],
                'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
            ]);

            return $cantidad;
        });
    }
}
