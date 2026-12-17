<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\OrdenRepuesto;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Finanzas\FondoModulos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * MODO AVATAR sobre «Módulos por reponer»: corregir cuánto se apartó (se deshace el movimiento y se hace otro por el
 * importe correcto) o cuánto se pagó al reponer. Queda en el historial de intervenciones con su motivo.
 */
final class Modulos
{
    public const MODULO = 'modulo_fondo';

    public static function corregir(OrdenRepuesto $repuesto, string $importe, Intervencion $i): void
    {
        DB::transaction(function () use ($repuesto, $importe, $i) {
            $r = OrdenRepuesto::query()->with('orden')->lockForUpdate()->findOrFail($repuesto->id);
            $campo = FondoModulos::situacion($r) === 'repuesto' ? 'repuesto_importe' : 'apartado_importe';
            $antes = Dinero::normalizar($r->getAttributes()[$campo] ?? null);
            FondoModulos::corregir($r, $importe, $i->usuario);
            AvatarIntervencion::create([
                'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
                'modulo_id' => $r->id, 'referencia' => Str::limit((string) $r->orden?->numero, 30, ''), 'operacion' => 'modulo_importe', 'entidad' => 'orden_repuestos',
                'registro_id' => $r->id, 'campo' => $campo === 'repuesto_importe' ? 'Pagado al reponer' : 'Plata apartada', 'anterior' => ['importe' => $antes],
                'nuevo' => ['importe' => $importe], 'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
            ]);
        });
    }
}
