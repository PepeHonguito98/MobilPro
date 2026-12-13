<?php

namespace App\Support\Avatar;

use App\Models\Asiento;
use App\Models\ClienteMovimiento;
use App\Models\OrdenCotizacion;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Correcciones;
use App\Support\Finanzas\Contabilidad;
use App\Support\Impuestos\Desglose;
use App\Support\Ordenes\PagosOrden;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Importes en MODO AVATAR. Los movimientos existentes nunca se tocan: el cargo del cliente se
 * revierte y se registra de nuevo por el importe nuevo, y la diferencia contable va en un asiento
 * con fecha de hoy. La caja no se mueve: cobrar o devolver dinero es siempre una acción aparte.
 */
final class Importes
{
    /**
     * @param  OrdenCotizacion|Venta  $doc  presupuesto de la orden, o la venta
     * @param  array<int, mixed>  $precios  precio unitario por línea (las que faltan no cambian)
     * @param  ?string  $autorizado  importe aprobado por el cliente (solo al deshacer); por defecto, el total nuevo
     */
    public static function cambiar(OrdenReparacion|Venta $base, OrdenCotizacion|Venta $doc, array $precios, mixed $descuento, Intervencion $i, ?string $autorizado = null): void
    {
        DB::transaction(function () use ($base, $doc, $precios, $descuento, $i, $autorizado) {
            $base = ModoAvatar::bloquear($base);
            $venta = $doc instanceof Venta;
            $doc = $venta ? $base : OrdenCotizacion::query()->where('orden_id', $base->id)->lockForUpdate()->findOrFail($doc->id);
            if ($venta && ($bloqueo = self::bloqueoVenta($doc)) !== null) {
                throw ValidationException::withMessages(['importe' => $bloqueo]);
            }

            $anterior = self::foto($doc);
            $subtotal = '0.00';
            foreach ($doc->detalles()->get() as $d) {
                $precio = array_key_exists($d->id, $precios) ? self::importe($precios[$d->id]) : Dinero::normalizar($d->getRawOriginal('precio_unitario'));
                $linea = Dinero::multiplicar((string) $d->cantidad, $precio);
                $subtotal = Dinero::sumar($subtotal, $linea);
                $d->forceFill(['precio_unitario' => $precio, 'subtotal' => $linea])->save();
            }
            $descuento = self::importe($descuento);
            $total = Dinero::restar($subtotal, $descuento);
            if (Dinero::comparar($total, '0') < 0) {
                throw ValidationException::withMessages(['importe' => 'El descuento no puede superar el subtotal.']);
            }
            $doc->forceFill(['subtotal' => $subtotal, 'descuento' => $descuento, 'total' => $total])->save();
            if (Dinero::comparar($total, $anterior['total']) !== 0) {
                if (! $venta && $doc->estado === 'aprobada') {
                    $doc->autorizacion?->update(['importe_autorizado' => $autorizado ?? $total]);
                }
                if ($venta || $doc->estado === 'aprobada') {
                    self::cambiarCargo($base, $doc, $anterior['total'], $venta ? $total : ($autorizado ?? $total), $i);
                }
            }
            $nuevo = self::foto($doc);
            if ($nuevo === $anterior) {
                throw ValidationException::withMessages(['importe' => 'No hay cambios para guardar.']);
            }

            ModoAvatar::registrar($base, 'importe', 'importes', $anterior, $nuevo, $i, $doc, $venta ? 'venta' : 'cotizacion');
        });
    }

    /** @return array{lineas: array<int, string>, descuento: string, total: string, autorizado: ?string} */
    public static function foto(OrdenCotizacion|Venta $doc): array
    {
        $doc = $doc->fresh();

        return [
            'lineas' => $doc->detalles()->get()->mapWithKeys(fn ($d) => [$d->id => Dinero::normalizar($d->getRawOriginal('precio_unitario'))])->all(),
            'descuento' => Dinero::normalizar($doc->getRawOriginal('descuento')),
            'total' => Dinero::normalizar($doc->getRawOriginal('total')),
            'autorizado' => $doc instanceof OrdenCotizacion && $doc->estado === 'aprobada' && $doc->autorizacion ? Dinero::normalizar($doc->autorizacion->getRawOriginal('importe_autorizado')) : null,
        ];
    }

    /** Por qué no se puede cambiar el importe de esta venta, o null. */
    public static function bloqueoVenta(Venta $venta): ?string
    {
        return match (true) {
            $venta->estado === 'anulada' => 'La venta está anulada: sus movimientos ya se revirtieron.',
            $venta->devoluciones()->exists() => 'La venta tiene devoluciones calculadas con estos precios.',
            Desglose::tiene($venta) => 'La venta tiene su desglose impositivo (neto, impuesto y total) y el desglose no se modifica: anulala y registrá la venta de nuevo con el importe correcto.',
            $venta->cliente_id === null => 'La venta no tiene cliente: se cobró completa en el mostrador y no hay una cuenta corriente donde registrar la diferencia.',
            $venta->cargo_movimiento_id === null && Dinero::esPositivo(Dinero::normalizar($venta->getRawOriginal('total'))) => 'La venta se registró sin cliente y no tiene un cargo en la cuenta corriente para corregir.',
            default => null,
        };
    }

    /**
     * Lleva el cargo del cliente a $objetivo: revierte el vigente y registra otro. Pide confirmación.
     * (Un presupuesto que el cliente todavía no aprobó no cargó nada y no pasa por acá.)
     */
    private static function cambiarCargo(OrdenReparacion|Venta $base, OrdenCotizacion|Venta $doc, string $totalAnterior, string $objetivo, Intervencion $i): void
    {
        $cargo = $doc->cargo_movimiento_id ? ClienteMovimiento::find($doc->cargo_movimiento_id) : null;
        if ($cargo === null && Dinero::esPositivo($totalAnterior)) {
            throw ValidationException::withMessages(['importe' => 'No se encontró el cargo de esta operación en la cuenta corriente: no se puede corregir el importe.']);
        }
        if ($cargo?->reversion()->exists()) {
            throw ValidationException::withMessages(['importe' => 'El cargo de esta operación en la cuenta corriente ya fue revertido.']);
        }
        $vigente = $cargo ? Dinero::normalizar($cargo->getRawOriginal('importe')) : '0.00';
        $diferencia = Dinero::restar($objetivo, $vigente);
        if (Dinero::comparar($diferencia, '0') === 0) {
            return;
        }
        if (! $i->confirmaCargo) {
            throw ValidationException::withMessages(['cargo' => 'El cargo de '.Dinero::formatear($vigente).' en la cuenta corriente del cliente pasa a ser de '.Dinero::formatear($objetivo).': se revierte el actual y se registra uno nuevo.']);
        }
        $alta = $doc instanceof OrdenCotizacion ? $doc->autorizacion?->created_at : null;
        $reconocido = $base instanceof Venta || self::reconocido($base, $alta ?? $cargo?->created_at);
        if ($cargo) {
            CuentaCorriente::revertir($cargo->cliente, $cargo, "MODO AVATAR: {$i->motivo}", $i->usuario);
        }
        $nuevo = Dinero::esPositivo($objetivo) ? CuentaCorriente::registrar($base->cliente, [
            'tipo' => 'cargo', 'importe' => $objetivo, 'concepto' => ($base instanceof Venta ? 'Venta ' : 'Orden ').$base->numero.' (importe corregido)',
            'observaciones' => "MODO AVATAR: {$i->motivo}",
        ], $i->usuario, $base) : null;
        $doc->forceFill(['cargo_movimiento_id' => $nuevo?->id])->save();
        self::trasladarSaldo($base, $i->usuario);
        if ($reconocido) {
            self::asentar($base, $diferencia, $i->usuario);
        }
        self::actualizarEstado($base);
    }

    /**
     * ¿El importe final de la entrega (y su asiento) ya incluye un cargo dado de alta en $alta? Lo
     * aprobado después de entregar recién se reconoce al volver a entregar.
     */
    private static function reconocido(OrdenReparacion $orden, ?CarbonInterface $alta): bool
    {
        $entrega = $orden->entrega()->first();
        if ($entrega === null) {
            return false;
        }
        $cargado = CuentaCorriente::totalesDeOrigen($orden)['cargado'];

        return Dinero::comparar(Dinero::normalizar($entrega->getRawOriginal('importe_final')), $cargado) >= 0 || (bool) $alta?->lte($entrega->created_at);
    }

    /** Al volver a entregar una orden reabierta: reconoce lo que se cargó (o se quitó) desde la entrega original. */
    public static function reconocerEntrega(OrdenReparacion $orden, User $usuario): void
    {
        $entrega = $orden->entrega()->firstOrFail();
        $diferencia = Dinero::restar(CuentaCorriente::totalesDeOrigen($orden)['cargado'], Dinero::normalizar($entrega->getRawOriginal('importe_final')));
        if (Dinero::comparar($diferencia, '0') !== 0) {
            self::asentar($orden, $diferencia, $usuario);
        }
    }

    /** Diferencia contable del importe ya reconocido (venta registrada u orden entregada), con fecha de hoy. */
    private static function asentar(OrdenReparacion|Venta $base, string $diferencia, User $usuario): void
    {
        if ($base instanceof Venta) {
            $clave = "venta:{$base->id}";
            $fecha = $base->fecha->format('Y-m-d');
            $final = Dinero::normalizar($base->getRawOriginal('total'));
        } else {
            $entrega = $base->entrega()->firstOrFail();
            $clave = "entrega:{$entrega->id}";
            $fecha = Carbon::parse($entrega->getRawOriginal('fecha'), 'UTC')->setTimezone(CuentaCorriente::ZONA)->format('Y-m-d');
            $final = Dinero::sumar(Dinero::normalizar($entrega->getRawOriginal('importe_final')), $diferencia);
            if (Dinero::comparar($final, '0') < 0) {
                throw ValidationException::withMessages(['importe' => 'El importe final de la entrega quedaría por debajo de cero.']);
            }
            $entrega->update(['importe_final' => $final, 'saldo_pendiente' => CuentaCorriente::totalesDeOrigen($base)['pendiente']]);
        }
        $claveNueva = 'avatar_'.ModoAvatar::modulo($base).":{$base->id}:".Str::lower(Str::random(10));
        if (! Asiento::query()->where('origen_clave', $clave)->exists()) {
            if (! Contabilidad::periodoCerrado(substr($fecha, 0, 7))) {
                return; // todavía no se asentó: la sincronización toma el importe nuevo
            }
            if (Dinero::comparar($final, $diferencia) !== 0) {
                throw ValidationException::withMessages(['importe' => 'La operación es de un período contable cerrado y no tiene asiento: no se puede corregir.']);
            }
            $claveNueva = $clave; // no había nada que asentar hasta ahora: este es su asiento, con fecha de hoy
        }
        $sube = Dinero::comparar($diferencia, '0') > 0;
        $importe = $sube ? $diferencia : Dinero::negar($diferencia);
        $clientes = Contabilidad::cuenta('clientes');
        $ingreso = Contabilidad::cuenta($base instanceof Venta ? 'ventas' : 'servicios');
        Contabilidad::registrar(
            [[$sube ? $clientes : $ingreso, $importe, '0'], [$sube ? $ingreso : $clientes, '0', $importe]],
            now(CuentaCorriente::ZONA)->format('Y-m-d'), "Diferencia de importe en {$base->numero}", 'automatico', $usuario, $claveNueva,
        );
    }

    /**
     * Lo que la operación dejó en las cuentas de otros clientes.
     *
     * @return list<array{cliente_id: int, saldo: string}> saldo > 0: a favor; < 0: deuda
     */
    public static function saldosAjenos(OrdenReparacion|Venta $base, ?int $clienteId): array
    {
        return ClienteMovimiento::query()->where('origen_type', $base->getMorphClass())->where('origen_id', $base->id)->get()
            ->groupBy('cliente_id')
            ->map(fn ($g, $id) => ['cliente_id' => (int) $id, 'saldo' => $g->reduce(function ($s, $m) {
                $importe = Dinero::normalizar($m->getRawOriginal('importe'));

                return $m->signo > 0 ? Dinero::sumar($s, $importe) : Dinero::restar($s, $importe);
            }, '0.00')])
            ->filter(fn ($x) => $x['cliente_id'] !== $clienteId && Dinero::comparar($x['saldo'], '0') !== 0)->values()->all();
    }

    /** Pasa a la cuenta del cliente actual lo que la operación dejó en otras (pares que se compensan). */
    public static function trasladarSaldo(OrdenReparacion|Venta $base, User $usuario): void
    {
        foreach ($base->cliente_id === null ? [] : self::saldosAjenos($base, $base->cliente_id) as $x) {
            $viejo = ClienteMovimiento::query()->where('cliente_id', $x['cliente_id'])->firstOrFail()->cliente;
            $aFavor = Dinero::comparar($x['saldo'], '0') > 0;
            $importe = $aFavor ? $x['saldo'] : Dinero::negar($x['saldo']);
            $concepto = "Cambio de cliente de {$base->numero}";
            CuentaCorriente::aplicacion($viejo, $importe, $aFavor ? -1 : 1, $concepto, $usuario, $base);
            CuentaCorriente::aplicacion($base->cliente, $importe, $aFavor ? 1 : -1, $concepto, $usuario, $base);
        }
    }

    /**
     * Cobros de la orden que se pueden corregir: los que siguen vigentes (su movimiento de cuenta corriente no se revirtió).
     *
     * @return Collection<int, OrdenPago>
     */
    public static function cobrosCorregibles(OrdenReparacion $orden): Collection
    {
        if (! Correcciones::migrada()) {
            return new Collection;
        }

        return OrdenPago::query()->where('orden_id', $orden->id)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cliente_movimientos as r')
            ->whereColumn('r.movimiento_revertido_id', 'orden_pagos.cliente_movimiento_id'))->orderBy('fecha')->orderBy('id')->get();
    }

    /**
     * Corrige el importe de un cobro de una orden (por ejemplo, un cobro de $1 que era de $28.000). El cobro original no se edita:
     * se revierte (con su caja y su recargo) y se registra otro, con el mismo medio, por el importe nuevo y con fecha de hoy, todo
     * en una sola transacción. El saldo y el estado de pago se recalculan solos desde la cuenta corriente. El importe nuevo no puede
     * superar el saldo que queda al deshacer el original.
     */
    public static function corregirCobro(OrdenReparacion $base, int $pagoId, mixed $importeNuevo, Intervencion $i): OrdenPago
    {
        Correcciones::exigir();

        return DB::transaction(function () use ($base, $pagoId, $importeNuevo, $i) {
            $base = ModoAvatar::bloquear($base);
            $pago = self::cobrosCorregibles($base)->firstWhere('id', $pagoId)
                ?? throw ValidationException::withMessages(['pago' => 'Ese cobro no se puede corregir (no es de esta orden o ya fue revertido).']);
            $nuevo = self::importe($importeNuevo);
            $anterior = Dinero::normalizar($pago->getRawOriginal('importe'));
            if (! Dinero::esPositivo($nuevo)) {
                throw ValidationException::withMessages(['importe' => 'El importe del cobro tiene que ser mayor que cero. Para dejarlo sin cobro, revertí el movimiento.']);
            }
            if (Dinero::comparar($nuevo, $anterior) === 0) {
                throw ValidationException::withMessages(['importe' => 'No hay cambios para guardar.']);
            }
            $motivo = "MODO AVATAR: corrección del cobro #{$pago->id}. {$i->motivo}";
            foreach (array_filter([$pago->cliente_movimiento_id, $pago->recargo_movimiento_id]) as $movimientoId) {
                $m = ClienteMovimiento::query()->with('cliente')->findOrFail($movimientoId);
                CuentaCorriente::revertir($m->cliente, $m, $motivo, $i->usuario);
            }
            [$nuevoPago] = PagosOrden::registrar($base->fresh(), null, [['medio' => $pago->medio, 'importe' => $nuevo]], $i->usuario, null, "Corrige el cobro #{$pago->id} (MODO AVATAR)");
            $base = $base->fresh();
            if ($entrega = $base->entrega()->first()) {
                $t = CuentaCorriente::totalesDeOrigen($base);
                $entrega->update(['importe_pagado' => $t['pagado'], 'saldo_pendiente' => $t['pendiente']]);
            }
            ModoAvatar::registrar($base, 'cobro', 'importe', ['importe' => $anterior, 'medio' => $pago->medio, 'pago' => $pago->id], ['importe' => $nuevo, 'medio' => $pago->medio, 'pago' => $nuevoPago->id],
                $i, $pago, 'pago');

            return $nuevoPago;
        });
    }

    /** Revierte UN movimiento de cuenta corriente de la operación (y su caja, si movió dinero), a pedido expreso. */
    public static function revertir(OrdenReparacion|Venta $base, int $movimientoId, Intervencion $i): void
    {
        DB::transaction(function () use ($base, $movimientoId, $i) {
            $base = ModoAvatar::bloquear($base);
            $m = self::reversibles($base)->firstWhere('id', $movimientoId)
                ?? throw ValidationException::withMessages(['movimiento' => 'Ese movimiento no se puede revertir.']);
            $importe = Dinero::normalizar($m->getRawOriginal('importe'));
            $reconocido = $base instanceof OrdenReparacion && self::reconocidoAlEntregar($base, $m);
            CuentaCorriente::revertir($m->cliente, $m, "MODO AVATAR: {$i->motivo}", $i->usuario);
            self::trasladarSaldo($base, $i->usuario);
            if ($reconocido) {
                self::asentar($base, Dinero::negar($importe), $i->usuario);
            }
            self::actualizarEstado($base);
            ModoAvatar::registrar($base, 'reversion', $m->concepto, ['importe' => $importe, 'signo' => $m->signo], ['revertido' => true], $i, $m, 'movimiento');
        });
    }

    /**
     * Movimientos vigentes que se pueden revertir de a uno. El cargo de una venta solo se deshace
     * anulándola.
     *
     * @return Collection<int, ClienteMovimiento>
     */
    public static function reversibles(OrdenReparacion|Venta $base): Collection
    {
        return ClienteMovimiento::query()->where('origen_type', $base->getMorphClass())->where('origen_id', $base->id)
            ->whereNotIn('tipo', $base instanceof Venta ? ['reversion', 'aplicacion', 'cargo'] : ['reversion', 'aplicacion'])
            ->whereDoesntHave('reversion')->with('cliente')->orderBy('id')->get();
    }

    /** ¿Es un cargo que el importe final de la entrega (y su asiento) incluye? Una devolución de dinero no lo es. */
    private static function reconocidoAlEntregar(OrdenReparacion $orden, ClienteMovimiento $m): bool
    {
        $esCargo = $m->tipo === 'cargo' || ($m->tipo === 'ajuste' && $m->signo < 0);

        return $esCargo && self::reconocido($orden, $orden->cotizaciones()->where('cargo_movimiento_id', $m->id)->first()?->autorizacion?->created_at ?? $m->created_at);
    }

    private static function actualizarEstado(OrdenReparacion|Venta $base): void
    {
        if ($base instanceof Venta && $base->estado !== 'anulada' && $base->cliente_id !== null) {
            $base->update(['estado' => Dinero::esPositivo(CuentaCorriente::totalesDeOrigen($base)['pendiente']) ? 'pendiente' : 'pagada']);
        }
    }

    private static function importe(mixed $valor): string
    {
        return Dinero::desdeEntrada($valor) ?? throw ValidationException::withMessages(['importe' => 'Escribí importes válidos.']);
    }
}
