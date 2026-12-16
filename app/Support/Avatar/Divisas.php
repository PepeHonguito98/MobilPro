<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\Divisa;
use App\Models\DivisaCotizacion;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Finanzas\Divisas as DivisasFinanzas;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * MODO AVATAR sobre las divisas: eliminar una divisa (con todo su historial de valores) o un valor del historial.
 * Una divisa que usan cuentas, movimientos de caja o proveedores no se elimina: sus saldos quedarían sin valor. Cada acción queda en el historial de intervenciones con su motivo.
 */
final class Divisas
{
    public const MODULO = 'divisa';

    /** @return int valores del historial que se borraron con la divisa */
    public static function eliminar(Divisa $divisa, Intervencion $i): int
    {
        return DB::transaction(function () use ($divisa, $i) {
            $d = Divisa::query()->lockForUpdate()->findOrFail($divisa->id);
            if ($uso = DivisasFinanzas::enUso($d->codigo)) {
                throw ValidationException::withMessages(['motivo' => "{$d->codigo} no se puede eliminar: {$uso} y quedarían sin valor en pesos (desactivala)."]);
            }
            $valores = DB::table('divisa_cotizaciones')->where('divisa_id', $d->id)->count();
            DB::table('divisa_cotizaciones')->where('divisa_id', $d->id)->delete();
            DB::table('divisas')->where('id', $d->id)->delete();
            self::registrar($i, 'divisa_eliminar', $d->id, $d->codigo, "{$d->codigo} {$d->nombre}",
                $d->nombre.($d->activa ? '' : ' (desactivada)'), 'Eliminada'.($valores > 0 ? " con {$valores} valores del historial" : ''));

            return $valores;
        });
    }

    public static function eliminarValor(DivisaCotizacion $valor, Intervencion $i): void
    {
        DB::transaction(function () use ($valor, $i) {
            $c = DivisaCotizacion::query()->with('divisa')->lockForUpdate()->findOrFail($valor->id);
            DB::table('divisa_cotizaciones')->where('id', $c->id)->delete();
            $importe = Dinero::normalizar($c->getRawOriginal('valor'));
            self::registrar($i, 'cotizacion_eliminar', $c->divisa_id, $c->divisa->codigo, "Valor de {$c->divisa->codigo} del {$c->vigente_desde->toDateString()}",
                "\$ {$importe} desde {$c->vigente_desde->toDateString()}", 'Eliminado');
        });
    }

    private static function registrar(Intervencion $i, string $operacion, int $id, string $codigo, string $campo, string $anterior, string $nuevo): void
    {
        AvatarIntervencion::create([
            'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
            'modulo_id' => $id, 'referencia' => Str::limit("Divisa {$codigo}", 30, ''), 'operacion' => $operacion, 'entidad' => self::MODULO,
            'registro_id' => $id, 'campo' => Str::limit($campo, 190, ''), 'anterior' => ['texto' => $anterior], 'nuevo' => ['texto' => $nuevo],
            'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
        ]);
    }
}
