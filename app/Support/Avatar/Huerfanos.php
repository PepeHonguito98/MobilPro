<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\ClienteMovimiento;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\Correcciones;
use App\Support\Finanzas\Caja;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cobros de orden «huérfanos» (MODO AVATAR): movimientos de caja vigentes de una orden que ya no
 * se ve (está en la papelera) o que ya no existe. Siguen sumando en la caja y en la contabilidad
 * aunque nadie pueda operar la orden.
 *
 * Nada se borra ni se edita: revertirlos registra la reversión de la cuenta corriente y de la caja
 * (la contabilidad la asienta sola), con motivo y rastro en el historial del MODO AVATAR.
 * También evita que se generen: eliminar una orden con cobros vigentes exige revertirlos.
 */
final class Huerfanos
{
    /** Dinero que entró o salió por la orden. */
    public const TIPOS = ['cobro_orden', 'devolucion_orden'];

    /** Movimientos vigentes (sin reversión) de órdenes eliminadas o inexistentes. */
    public static function consulta(): Builder
    {
        $orden = (new OrdenReparacion)->getTable();

        return self::vigentes()->where(function (Builder $q) use ($orden) {
            $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from($orden)->whereColumn("{$orden}.id", 'caja_movimientos.origen_id'));
            if (ModoAvatar::migrada()) {
                $q->orWhereExists(fn ($s) => $s->selectRaw('1')->from($orden)->whereColumn("{$orden}.id", 'caja_movimientos.origen_id')->whereNotNull("{$orden}.avatar_eliminada_at"));
            }
        });
    }

    /** Movimientos vigentes de dinero de cualquier orden. */
    public static function vigentes(): Builder
    {
        return CajaMovimiento::query()->whereIn('tipo', self::TIPOS)->where('origen_type', (new OrdenReparacion)->getMorphClass())
            ->whereDoesntHave('reversion');
    }

    /** @return array<int, int> ids de caja huérfanos, como claves (para marcar un listado) */
    public static function ids(): array
    {
        return self::consulta()->pluck('id')->flip()->all();
    }

    /** @return list<array<string, mixed>> */
    public static function listar(): array
    {
        $movimientos = self::consulta()->with('usuario:id,name')->orderByDesc('fecha')->orderByDesc('id')->limit(500)->get();
        $ordenes = OrdenReparacion::query()->withoutGlobalScope(Papelera::ALCANCE)->whereIn('id', $movimientos->pluck('origen_id')->unique())
            ->get(['id', 'numero', 'avatar_eliminada_at'])->keyBy('id');

        return $movimientos->map(fn (CajaMovimiento $m) => [
            'id' => $m->id,
            'fecha' => $m->fecha->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
            'tipo' => $m->textoTipo(),
            'sentido' => $m->sentido,
            'importe' => Dinero::normalizar($m->getRawOriginal('importe')),
            'medio' => $m->medio,
            'concepto' => $m->concepto,
            'usuario' => $m->usuario?->name,
            'orden_id' => $m->origen_id,
            'orden' => $ordenes[$m->origen_id]->numero ?? null,
            'motivo_huerfano' => isset($ordenes[$m->origen_id]) ? 'Orden en la papelera' : 'La orden ya no existe',
        ])->values()->all();
    }

    /** Revierte un ingreso huérfano a pedido expreso. */
    public static function revertir(int $cajaId, Intervencion $i): void
    {
        DB::transaction(function () use ($cajaId, $i) {
            $caja = self::consulta()->whereKey($cajaId)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['movimiento' => 'Ese movimiento no es un ingreso sin orden, o ya fue revertido.']);
            self::revertirMovimiento($caja, $i);
        });
    }

    /**
     * Al mandar una orden a la papelera: sus cobros vigentes no pueden quedar sueltos. Sin la
     * confirmación expresa no se elimina; con ella se revierten en la misma transacción.
     */
    public static function alEliminar(OrdenReparacion $orden, Intervencion $i): void
    {
        $vigentes = self::vigentes()->where('origen_id', $orden->id)->orderBy('id')->lockForUpdate()->get();
        if ($vigentes->isEmpty()) {
            return;
        }
        if (! $i->revertirCobros) {
            $neto = $vigentes->reduce(fn ($s, CajaMovimiento $m) => $m->sentido > 0
                ? Dinero::sumar($s, Dinero::normalizar($m->getRawOriginal('importe'))) : Dinero::restar($s, Dinero::normalizar($m->getRawOriginal('importe'))), '0.00');
            throw ValidationException::withMessages(['cobros' => "{$orden->numero} tiene {$vigentes->count()} movimiento(s) de dinero vigente(s) en la caja (neto ".Dinero::formatear($neto).'). '
                .'Si se eliminara, quedarían como ingresos sin orden. Revertilos antes, o marcá «Revertir también los cobros» para hacerlo junto con la eliminación.']);
        }
        foreach ($vigentes as $caja) {
            self::revertirMovimiento($caja, $i);
        }
    }

    /** Revierte la cuenta corriente (con su recargo) y la caja de un movimiento, y deja el rastro. Dentro de una transacción. */
    private static function revertirMovimiento(CajaMovimiento $caja, Intervencion $i): void
    {
        $motivo = "MODO AVATAR: cobro de una orden eliminada. {$i->motivo}";
        $movimiento = $caja->cliente_movimiento_id ? ClienteMovimiento::query()->with('cliente')->find($caja->cliente_movimiento_id) : null;
        if ($movimiento?->cliente !== null && ! $movimiento->reversion()->exists()) {
            CuentaCorriente::revertir($movimiento->cliente, $movimiento, $motivo, $i->usuario);
            $recargoId = Correcciones::migrada() ? OrdenPago::query()->where('cliente_movimiento_id', $movimiento->id)->value('recargo_movimiento_id') : null;
            $recargo = $recargoId ? ClienteMovimiento::query()->with('cliente')->find($recargoId) : null;
            if ($recargo?->cliente !== null && ! $recargo->reversion()->exists()) {
                CuentaCorriente::revertir($recargo->cliente, $recargo, $motivo, $i->usuario);
            }
        }
        // Sin movimiento de cuenta corriente (o ya revertido), la caja se revierte directamente.
        if (! $caja->reversion()->exists()) {
            Caja::revertir($caja, $motivo, $i->usuario);
        }

        $orden = OrdenReparacion::query()->withoutGlobalScope(Papelera::ALCANCE)->find($caja->origen_id, ['id', 'numero']);
        AvatarIntervencion::create([
            'lote' => $i->lote,
            'user_id' => $i->usuario->id,
            'usuario' => $i->usuario->name,
            'entorno' => Entorno::actual(),
            'modulo' => 'orden',
            'modulo_id' => $caja->origen_id,
            'referencia' => $orden?->numero ?? Str::limit("orden #{$caja->origen_id}", 30, ''),
            'operacion' => 'cobro_huerfano',
            'entidad' => 'caja',
            'registro_id' => $caja->id,
            'campo' => Str::limit($caja->concepto, 190, ''),
            'anterior' => ['importe' => Dinero::normalizar($caja->getRawOriginal('importe')), 'tipo' => $caja->tipo, 'medio' => $caja->medio, 'sentido' => $caja->sentido],
            'nuevo' => ['texto' => 'Revertido'],
            'motivo' => $i->motivo,
            'recupera_id' => null,
            'created_at' => now(),
        ]);
    }
}
