<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\EntidadFinanciera;
use App\Support\Demo\Entorno;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * MODO AVATAR sobre las entidades financieras (Finanzas → Cuentas): eliminar una entidad. Las cuentas que la tenían
 * quedan sin entidad (es solo un dato descriptivo: los movimientos, saldos y asientos no cambian). Queda en el
 * historial de intervenciones con su motivo.
 */
final class Entidades
{
    public const MODULO = 'entidad';

    /** @return int cuentas que quedaron sin entidad */
    public static function eliminar(EntidadFinanciera $entidad, Intervencion $i): int
    {
        return DB::transaction(function () use ($entidad, $i) {
            $e = EntidadFinanciera::query()->lockForUpdate()->findOrFail($entidad->id);
            $cuentas = DB::table('cuentas_financieras')->where('entidad_id', $e->id)->pluck('nombre');
            DB::table('cuentas_financieras')->where('entidad_id', $e->id)->update(['entidad_id' => null, 'updated_at' => now()]);
            try {
                DB::table('entidades_financieras')->where('id', $e->id)->delete(); // el modelo prohíbe borrar: excepción del MODO AVATAR
            } catch (QueryException) {
                throw ValidationException::withMessages(['entidad' => "«{$e->nombre}» todavía tiene registros que la usan: no se eliminó nada."]);
            }
            AvatarIntervencion::create([
                'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
                'modulo_id' => $e->id, 'referencia' => Str::limit("Entidad {$e->nombre}", 30, ''), 'operacion' => 'entidad_eliminar', 'entidad' => self::MODULO,
                'registro_id' => $e->id, 'campo' => Str::limit($e->nombre, 190, ''), 'anterior' => ['texto' => $e->nombre.($e->activa ? '' : ' (desactivada)')],
                'nuevo' => ['texto' => 'Eliminada'.($cuentas->isNotEmpty() ? ' (quedaron sin entidad: '.Str::limit($cuentas->implode(', '), 300).')' : '')],
                'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
            ]);

            return $cuentas->count();
        });
    }
}
