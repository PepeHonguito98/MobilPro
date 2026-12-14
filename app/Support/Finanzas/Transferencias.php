<?php

namespace App\Support\Finanzas;

use App\Models\CajaMovimiento;
use App\Models\ClienteMovimiento;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\TransferenciaConfirmacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Correcciones;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Esquema\TransferenciasConfirmacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transferencias cobradas en ventas y órdenes: al cobrar se indica si el dinero ya se vio en la cuenta («Ya llegó») o
 * si llega más tarde. «Llega más tarde» cobra igual (caja, cuenta y cuenta corriente, como siempre) y queda pendiente
 * hasta que alguien la confirma o informa que no llegó; en ese caso se revierte el pago y queda la deuda.
 *
 * El estado vive en transferencias_confirmacion: el movimiento de caja no se edita.
 */
final class Transferencias
{
    public const MEDIO = 'transferencia';

    /** Lo que se elige al cobrar. */
    public const LLEGADAS = ['llego' => 'Ya llegó', 'despues' => 'Llega más tarde'];

    /** ¿Se pide la elección? (base migrada). */
    public static function activa(): bool
    {
        return TransferenciasConfirmacion::migrada();
    }

    /**
     * Cada línea con transferencia tiene que decir si ya llegó o llega más tarde.
     *
     * @param  iterable<int|string, array<string, mixed>>  $pagos
     *
     * @throws ValidationException
     */
    public static function exigirEleccion(iterable $pagos, string $prefijo = 'pagos'): void
    {
        if (! self::activa()) {
            return;
        }
        foreach ($pagos as $i => $p) {
            if (($p['medio'] ?? null) === self::MEDIO && ! isset(self::LLEGADAS[$p['llegada'] ?? ''])) {
                throw ValidationException::withMessages(["{$prefijo}.{$i}.llegada" => 'Indicá si la transferencia ya llegó o llega más tarde.']);
            }
        }
    }

    /** Guarda la elección del cobro (lo llama Caja::registrar; nada si no es transferencia o no se indicó). */
    public static function registrar(CajaMovimiento $m, ?string $llegada, User $u): void
    {
        if ($m->medio !== self::MEDIO || ! isset(self::LLEGADAS[(string) $llegada]) || ! self::activa()) {
            return;
        }
        TransferenciaConfirmacion::query()->create([
            'caja_movimiento_id' => $m->id, 'estado' => $llegada === 'llego' ? 'llego' : 'pendiente', 'registrada_por' => $u->id,
        ]);
    }

    /** MODO AVATAR: el cobro pasó a otro movimiento (otra cuenta); su estado lo acompaña. */
    public static function trasladar(CajaMovimiento $desde, CajaMovimiento $hacia): void
    {
        if (self::activa()) {
            TransferenciaConfirmacion::query()->where('caja_movimiento_id', $desde->id)->update(['caja_movimiento_id' => $hacia->id]);
        }
    }

    /**
     * Transferencias registradas, para mostrar: las pendientes de todo el negocio (Caja del día, Inicio) o todas las de
     * una venta u orden (su detalle). Una pendiente cuyo cobro ya se anuló no se ofrece para confirmar.
     *
     * @return list<array{id: int, estado: string, texto: string, motivo: ?string, vigente: bool, fecha: string, importe: string,
     *     cuenta: ?string, concepto: string, cliente: ?string, origen: ?array{tipo: string, id: int, numero: string}, registrada_por: ?string}>
     */
    public static function lista(?Model $origen = null, bool $soloPendientes = false): array
    {
        if (! self::activa()) {
            return [];
        }
        $filas = TransferenciaConfirmacion::query()
            ->when($soloPendientes, fn ($q) => $q->where('estado', 'pendiente')->whereHas('movimiento', fn ($m) => $m->whereDoesntHave('reversion')))
            ->when($origen, fn ($q) => $q->whereHas('movimiento', fn ($m) => $m->where('origen_type', $origen->getMorphClass())->where('origen_id', $origen->getKey())))
            ->with(['movimiento.origen', 'movimiento.reversion'])->orderBy('id')->get();
        $usuarios = User::query()->whereIn('id', $filas->pluck('registrada_por')->filter())->pluck('name', 'id');
        $cuentas = Etapa1Tesoreria::migrada() ? DB::table('cuentas_financieras')->pluck('nombre', 'id') : collect();

        return $filas->map(function (TransferenciaConfirmacion $t) use ($usuarios, $cuentas) {
            $m = $t->movimiento;
            $o = $m->origen;

            return [
                'id' => $t->id, 'estado' => $t->estado, 'texto' => TransferenciaConfirmacion::ESTADOS[$t->estado] ?? $t->estado, 'motivo' => $t->motivo,
                'vigente' => $m->reversion === null,
                'fecha' => $m->fecha->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'), 'importe' => Dinero::normalizar($m->getRawOriginal('importe')),
                'cuenta' => $cuentas[$m->getAttributes()['cuenta_financiera_id'] ?? 0] ?? null, 'concepto' => $m->concepto,
                'cliente' => $o?->cliente?->nombreCompleto(),
                'origen' => match (true) {
                    $o instanceof Venta => ['tipo' => 'venta', 'id' => $o->id, 'numero' => $o->numero],
                    $o instanceof OrdenReparacion => ['tipo' => 'orden', 'id' => $o->id, 'numero' => $o->numero],
                    default => null,
                },
                'registrada_por' => $usuarios[$t->registrada_por] ?? null,
            ];
        })->values()->all();
    }

    /** Cuántas esperan confirmación (aviso de Inicio). */
    public static function cantidadPendientes(): int
    {
        return self::activa() ? TransferenciaConfirmacion::query()->where('estado', 'pendiente')
            ->whereHas('movimiento', fn ($m) => $m->whereDoesntHave('reversion'))->count() : 0;
    }

    /** ¿Quién puede confirmar o informar? El que cobra ese tipo de operación. */
    public static function puedeConfirmar(TransferenciaConfirmacion $t, User $u): bool
    {
        $o = $t->movimiento?->origen;

        return match (true) {
            $o instanceof Venta => $u->can('ventas.cobrar'),
            $o instanceof OrdenReparacion => $u->can('ordenes.cobrar'),
            default => $u->can('ventas.cobrar') || $u->can('ordenes.cobrar'),
        };
    }

    /** Llegó: queda confirmada. No mueve dinero (el cobro ya estaba registrado). */
    public static function confirmar(TransferenciaConfirmacion $t, User $u): void
    {
        DB::transaction(function () use ($t, $u) {
            $t = TransferenciaConfirmacion::query()->lockForUpdate()->findOrFail($t->id);
            self::exigirPendiente($t);
            $t->update(['estado' => 'confirmada', 'confirmada_por' => $u->id, 'confirmada_at' => now()]);
        });
    }

    /**
     * No llegó: se revierte el pago (caja y cuenta corriente, y el recargo del medio en una orden) y la venta u orden
     * vuelve a tener ese saldo pendiente. Una venta sin cliente no puede quedar con deuda: se anula la venta.
     */
    public static function noLlego(TransferenciaConfirmacion $t, string $motivo, User $u): void
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá qué pasó con la transferencia (mínimo 5 caracteres).']);
        }
        DB::transaction(function () use ($t, $motivo, $u) {
            $t = TransferenciaConfirmacion::query()->lockForUpdate()->findOrFail($t->id);
            self::exigirPendiente($t);
            $m = $t->movimiento;
            $ingreso = $m->cliente_movimiento_id ? ClienteMovimiento::query()->find($m->cliente_movimiento_id) : null;
            if ($ingreso === null || $ingreso->cliente === null) {
                throw ValidationException::withMessages(['motivo' => 'Es una venta sin cliente: no puede quedar con deuda. Si la transferencia no llegó, anulá la venta.']);
            }
            $texto = "La transferencia no llegó: {$motivo}";
            CuentaCorriente::revertir($ingreso->cliente, $ingreso, $texto, $u);
            // Orden: el recargo del medio se cobró junto con el pago; sin pago, no corresponde.
            if (Correcciones::migrada() && ($pago = OrdenPago::query()->where('cliente_movimiento_id', $ingreso->id)->first()) && $pago->recargo_movimiento_id) {
                $recargo = ClienteMovimiento::query()->find($pago->recargo_movimiento_id);
                if ($recargo && ! $recargo->reversion()->exists()) {
                    CuentaCorriente::revertir($ingreso->cliente, $recargo, $texto, $u);
                }
            }
            $origen = $m->origen;
            if ($origen instanceof Venta) {
                $origen->update(['estado' => Dinero::esPositivo(CuentaCorriente::totalesDeOrigen($origen)['pendiente']) ? 'pendiente' : 'pagada']);
            }
            $t->update(['estado' => 'no_llego', 'confirmada_por' => $u->id, 'confirmada_at' => now(), 'motivo' => mb_substr($motivo, 0, 255)]);
        });
    }

    private static function exigirPendiente(TransferenciaConfirmacion $t): void
    {
        if ($t->estado !== 'pendiente') {
            throw ValidationException::withMessages(['transferencia' => 'Esta transferencia ya fue '.mb_strtolower(TransferenciaConfirmacion::ESTADOS[$t->estado] ?? $t->estado).'.']);
        }
        if ($t->movimiento === null || $t->movimiento->reversion()->exists()) {
            throw ValidationException::withMessages(['transferencia' => 'El cobro de esta transferencia ya se anuló.']);
        }
    }
}
