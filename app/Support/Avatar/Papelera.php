<?php

namespace App\Support\Avatar;

use App\Models\CajaMovimiento;
use App\Models\ClienteMovimiento;
use App\Models\InventarioMovimiento;
use App\Models\OrdenReingreso;
use App\Models\OrdenReparacion;
use App\Models\Venta;
use App\Support\Clientes\Dinero;
use App\Support\Ordenes\Cronometro;
use Closure;
use Illuminate\Database\Eloquent\Builder as Consulta;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Papelera del MODO AVATAR. Lo eliminado deja de verse y de operarse, pero no se borra nada:
 * caja, cuenta corriente, stock y asientos quedan como están. Una orden con cobros vigentes solo se
 * elimina revirtiéndolos antes (Huerfanos::alEliminar), para no dejar ingresos sin orden.
 */
final class Papelera
{
    public const ALCANCE = 'papelera';

    /** Alcance global de OrdenReparacion y Venta. */
    public static function alcance(): Closure
    {
        return function (Consulta $q): void {
            $modelo = $q->getModel();
            if (ModoAvatar::migrada($modelo->getConnection()->getName())) {
                $q->whereNull($modelo->getTable().'.avatar_eliminada_at');
            }
        };
    }

    /** Para las consultas directas: ->tap(Papelera::sin('ordenes_reparacion')). */
    public static function sin(string $tabla): Closure
    {
        return function (Builder $q) use ($tabla): void {
            if (ModoAvatar::migrada()) {
                $q->whereNull("{$tabla}.avatar_eliminada_at");
            }
        };
    }

    public static function eliminar(OrdenReparacion|Venta $base, Intervencion $i): void
    {
        DB::transaction(function () use ($base, $i) {
            $base = ModoAvatar::bloquear($base);
            if ($base instanceof OrdenReparacion) {
                Huerfanos::alEliminar($base, $i);
                Cronometro::cerrarDeOrden($base);
            }
            $base->forceFill(['avatar_eliminada_at' => now(), 'avatar_eliminada_por' => $i->usuario->id])->save();
            ModoAvatar::registrar($base, 'eliminar', null, null, ['dependencias' => self::dependencias($base)], $i);
        });
    }

    public static function restaurar(OrdenReparacion|Venta $base, Intervencion $i): void
    {
        DB::transaction(function () use ($base, $i) {
            $base = $base::query()->withoutGlobalScope(self::ALCANCE)->lockForUpdate()->findOrFail($base->getKey());
            if ($base->avatar_eliminada_at === null) {
                throw ValidationException::withMessages(['motivo' => 'Ya fue recuperada de la papelera.']);
            }
            $base->forceFill(['avatar_eliminada_at' => null, 'avatar_eliminada_por' => null])->save();
            ModoAvatar::registrar($base, 'restaurar', null, null, null, $i);
        });
    }

    /**
     * Todo lo que depende del registro y seguirá existiendo si se elimina.
     *
     * @return list<array{texto: string, cantidad: int, importe: ?string}>
     */
    public static function dependencias(OrdenReparacion|Venta $base): array
    {
        $orden = $base instanceof OrdenReparacion;
        $cc = ClienteMovimiento::query()->where('origen_type', $base->getMorphClass())->where('origen_id', $base->id)->get();
        $caja = self::caja($base, $cc);
        [$tipoHijo, $idsHijos] = $orden ? ['orden_repuesto', $base->repuestos()->pluck('id')] : ['venta_devolucion', $base->devoluciones()->pluck('id')];
        $stock = InventarioMovimiento::query()
            ->where(fn ($q) => $q->where('origen_type', $base->getMorphClass())->where('origen_id', $base->id))
            ->orWhere(fn ($q) => $q->where('origen_type', $tipoHijo)->whereIn('origen_id', $idsHijos))
            ->count();

        $claves = $caja->map(fn ($c) => "caja:{$c->id}")->all();
        if ($orden) {
            $entrega = (int) $base->entrega()->value('id');
            array_push($claves, "entrega:{$entrega}", "cmv_orden:{$entrega}");
        } else {
            array_push($claves, "venta:{$base->id}", "cmv_venta:{$base->id}", "venta_anulada:{$base->id}", "cmv_anulada:{$base->id}");
            foreach ($idsHijos as $id) {
                array_push($claves, "venta_devolucion:{$id}", "cmv_devolucion:{$id}", "venta_devolucion_anulada:{$id}", "cmv_devolucion_anulada:{$id}");
            }
        }
        $asientos = DB::table('asientos')->whereIn('origen_clave', $claves)
            ->orWhere('origen_clave', 'like', 'avatar_'.ModoAvatar::modulo($base).":{$base->id}:%")->count();

        $neto = fn (Collection $m, string $signo) => $m->reduce(function ($s, $x) use ($signo) {
            $importe = Dinero::normalizar($x->getRawOriginal('importe'));

            return $x->{$signo} > 0 ? Dinero::sumar($s, $importe) : Dinero::restar($s, $importe);
        }, '0.00');

        $filas = [
            ['Movimientos de caja (neto cobrado)', $caja->count(), $neto($caja, 'sentido')],
            ['Movimientos en la cuenta corriente (efecto en el saldo)', $cc->count(), $neto($cc, 'signo')],
            ['Movimientos de stock', $stock, null],
            ['Asientos contables', $asientos, null],
        ];
        if ($orden) {
            $filas[] = ['Presupuestos', $base->cotizaciones()->count(), null];
            $filas[] = ['Repuestos', $base->repuestos()->count(), null];
            $filas[] = ['Fotos y adjuntos', $base->adjuntos()->count(), null];
            $filas[] = ['Entrega registrada', $base->entrega()->count(), null];
            $filas[] = ['Reingresos por garantía', $base->getConnection()->getSchemaBuilder()->hasTable('orden_reingresos')
                ? OrdenReingreso::query()->where('orden_id', $base->id)->count() : 0, null];
        } else {
            $filas[] = ['Cobros', $base->pagos()->count(), null];
            $filas[] = ['Devoluciones y cambios', $base->devoluciones()->count(), null];
        }

        return collect($filas)->filter(fn ($f) => $f[1] > 0)
            ->map(fn ($f) => ['texto' => $f[0], 'cantidad' => $f[1], 'importe' => $f[2]])->values()->all();
    }

    /** @return Collection<int, CajaMovimiento> */
    private static function caja(OrdenReparacion|Venta $base, Collection $cc): Collection
    {
        return CajaMovimiento::query()
            ->where(fn ($q) => $q->where('origen_type', $base->getMorphClass())->where('origen_id', $base->id))
            ->orWhereIn('cliente_movimiento_id', $cc->pluck('id'))
            ->when($base instanceof Venta, fn ($q) => $q->orWhere(fn ($w) => $w->where('referencia_type', 'venta_pago')->whereIn('referencia_id', $base->pagos()->pluck('id'))))
            ->get();
    }
}
