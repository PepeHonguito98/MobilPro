<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\CostoLaboral;
use App\Models\Gasto;
use App\Models\Personal;
use App\Models\PersonalHora;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\PersonalHoras;
use App\Support\Finanzas\CostoLaboralGestion;
use App\Support\Finanzas\HorasPersonal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * MODO AVATAR sobre Finanzas → Personal: lo que los bloqueos normales no dejan hacer.
 *
 * - Eliminar una persona: si tiene costos u horas, pasan antes a otra ficha (los importes y la caja no cambian).
 * - Corregir o quitar horas ya pagadas: primero se anula su pago (reversión) y las demás horas de ese pago quedan
 *   pendientes.
 * - Corregir un costo laboral: se anula y se registra otro con los datos correctos.
 *
 * Cada acción queda en el historial de intervenciones con su motivo.
 */
final class Personas
{
    public const MODULO = 'personal';

    /** Costos y horas cargados a nombre de la persona. */
    public static function registros(Personal $p): int
    {
        return DB::table('costos_laborales')->where('personal_id', $p->id)->count()
            + (PersonalHoras::migrada() ? DB::table('personal_horas')->where('personal_id', $p->id)->count() : 0);
    }

    /** @return int registros pasados a la otra ficha */
    public static function eliminar(Personal $persona, ?int $destinoId, Intervencion $i): int
    {
        return DB::transaction(function () use ($persona, $destinoId, $i) {
            $p = Personal::query()->lockForUpdate()->findOrFail($persona->id);
            $cantidad = self::registros($p);
            $destino = null;
            if ($cantidad > 0) {
                $destino = $destinoId === null ? null : Personal::query()->lockForUpdate()->find($destinoId);
                if ($destino === null || $destino->id === $p->id) {
                    throw ValidationException::withMessages(['destino_id' => "«{$p->nombre}» tiene {$cantidad} costos u horas: elegí a qué persona pasarlos."]);
                }
                // Los modelos no dejan editar un costo: excepción del MODO AVATAR, sin tocar importes ni asientos.
                DB::table('costos_laborales')->where('personal_id', $p->id)->update(['personal_id' => $destino->id]);
                if (PersonalHoras::migrada()) {
                    DB::table('personal_horas')->where('personal_id', $p->id)->update(['personal_id' => $destino->id]);
                }
            }
            try {
                DB::table('personal')->where('id', $p->id)->delete(); // el modelo prohíbe borrar fichas: excepción del MODO AVATAR
            } catch (QueryException) {
                throw ValidationException::withMessages(['persona' => "«{$p->nombre}» todavía tiene registros que la usan: no se eliminó nada."]);
            }
            self::registrar('persona_eliminar', 'personal', $p->id, $p->nombre, $p->nombre, $p->nombre.($p->activo ? '' : ' (desactivada)'),
                'Eliminada'.($destino !== null ? " ({$cantidad} costos u horas pasados a «{$destino->nombre}»)" : ''), $i);

            return $cantidad;
        });
    }

    /** @param  array{fecha?: mixed, horas?: mixed, nota?: mixed, precio_hora?: mixed}  $d */
    public static function corregirHoras(PersonalHora $hora, array $d, Intervencion $i): void
    {
        DB::transaction(function () use ($hora, $d, $i) {
            $h = PersonalHora::query()->with('persona')->lockForUpdate()->findOrFail($hora->id);
            $antes = self::textoHoras($h);
            $pago = self::anularPago($h, $i);
            $h = HorasPersonal::corregir($h, $d, true);
            $despues = self::textoHoras($h);
            if ($antes === $despues) {
                throw ValidationException::withMessages(['horas' => 'No hay cambios para guardar.']);
            }
            self::registrar('horas_editar', 'personal_horas', $h->id, (string) $h->persona?->nombre, (string) $h->persona?->nombre, $antes, $despues.$pago, $i);
        });
    }

    public static function quitarHoras(PersonalHora $hora, Intervencion $i): void
    {
        DB::transaction(function () use ($hora, $i) {
            $h = PersonalHora::query()->with('persona')->lockForUpdate()->findOrFail($hora->id);
            $antes = self::textoHoras($h);
            $pago = self::anularPago($h, $i);
            HorasPersonal::anular($h, $i->usuario);
            self::registrar('horas_eliminar', 'personal_horas', $h->id, (string) $h->persona?->nombre, (string) $h->persona?->nombre, $antes, 'Eliminadas'.$pago, $i);
        });
    }

    /**
     * Corrige un costo laboral vigente: lo anula y registra otro, pagado desde la misma cuenta.
     *
     * @param  array{personal_id?: mixed, periodo?: mixed, concepto?: mixed, importe?: mixed}  $d
     */
    public static function corregirCosto(CostoLaboral $costo, array $d, Intervencion $i): CostoLaboral
    {
        return DB::transaction(function () use ($costo, $d, $i) {
            $c = CostoLaboral::query()->with('persona')->lockForUpdate()->findOrFail($costo->id);
            if ($c->anulado_at !== null) {
                throw ValidationException::withMessages(['costo' => 'El costo está anulado.']);
            }
            if (PersonalHoras::migrada() && ($c->bolsillo_movimiento_id !== null || PersonalHora::query()->where('costo_laboral_id', $c->id)->exists())) {
                throw ValidationException::withMessages(['costo' => 'Este costo es el pago de horas: corregí las horas y volvé a pagarlas.']);
            }
            $gasto = Gasto::query()->find($c->gasto_id);
            $caja = $gasto?->caja_movimiento_id === null ? null : CajaMovimiento::query()->find($gasto->caja_movimiento_id);
            if ($gasto === null || ($gasto->getAttributes()['moneda'] ?? null) !== null) {
                throw ValidationException::withMessages(['costo' => 'Este costo se pagó en divisa: anulalo y registralo de nuevo.']);
            }
            $importe = Dinero::desdeEntrada($d['importe'] ?? null);
            if ($importe === null || ! Dinero::esPositivo($importe)) {
                throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
            }
            CostoLaboralGestion::anular($c, "MODO AVATAR: corregido. {$i->motivo}", $i->usuario);
            $nuevo = CostoLaboralGestion::registrar([
                'personal_id' => (int) ($d['personal_id'] ?? $c->personal_id), 'periodo' => $d['periodo'] ?? $c->periodo, 'concepto' => $d['concepto'] ?? $c->concepto, 'importe' => $importe,
                'categoria_id' => $gasto->categoria_id, 'medio' => $gasto->medio, 'cuenta_financiera_id' => $caja?->getAttributes()['cuenta_financiera_id'] ?? null,
                'fecha' => $gasto->fecha, 'observaciones' => $c->observaciones,
            ], $i->usuario, true)->load('persona');
            self::registrar('costo_editar', 'costos_laborales', $nuevo->id, "Costo #{$c->id}", "Reemplazado por el costo #{$nuevo->id}", self::textoCosto($c), self::textoCosto($nuevo), $i);

            return $nuevo;
        });
    }

    /** Si las horas están pagadas, anula ese pago y avisa en el historial. */
    private static function anularPago(PersonalHora $h, Intervencion $i): string
    {
        if ($h->costo_laboral_id === null) {
            return '';
        }
        $costo = CostoLaboral::query()->findOrFail($h->costo_laboral_id);
        CostoLaboralGestion::anular($costo, "MODO AVATAR: se corrigieron sus horas. {$i->motivo}", $i->usuario);
        $h->refresh();

        return " (se anuló su pago, costo #{$costo->id})";
    }

    private static function textoHoras(PersonalHora $h): string
    {
        return implode(' · ', array_filter([substr((string) $h->fecha, 0, 10), HorasPersonal::texto(Dinero::normalizar($h->getRawOriginal('horas'))).' h',
            Dinero::formatear(Dinero::normalizar($h->getRawOriginal('precio_hora'))).' la hora', $h->nota]));
    }

    private static function textoCosto(CostoLaboral $c): string
    {
        return "{$c->persona?->nombre} · {$c->periodo} · {$c->concepto} · ".Dinero::formatear(Dinero::normalizar($c->getRawOriginal('importe')));
    }

    private static function registrar(string $operacion, string $entidad, int $id, string $referencia, string $campo, string $anterior, string $nuevo, Intervencion $i): void
    {
        AvatarIntervencion::create([
            'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
            'modulo_id' => $id, 'referencia' => Str::limit($referencia, 30, ''), 'operacion' => $operacion, 'entidad' => $entidad,
            'registro_id' => $id, 'campo' => Str::limit($campo, 190, ''), 'anterior' => ['texto' => $anterior], 'nuevo' => ['texto' => $nuevo],
            'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
        ]);
    }
}
