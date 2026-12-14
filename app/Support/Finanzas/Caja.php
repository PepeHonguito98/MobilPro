<?php

namespace App\Support\Finanzas;

use App\Models\CajaMovimiento;
use App\Models\ClienteMovimiento;
use App\Models\MedioPago;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Jornadas;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Libro de movimientos de dinero (etapa 17A; base de la caja de la etapa 19).
 *
 * Regla: solo se registra lo que efectivamente entra o sale de la caja. Un cargo en cuenta
 * corriente, un saldo a favor o un trabajo terminado NO son dinero cobrado. Cada fila
 * guarda su medio de pago; una corrección es una reversión enlazada (la original no cambia).
 */
final class Caja
{
    /** tipo => [texto, sentido (+1 entra, −1 sale, null = lo define quien registra)] */
    public const TIPOS = [
        'cobro_venta' => ['texto' => 'Cobro de venta', 'sentido' => 1],
        'cobro_orden' => ['texto' => 'Cobro de orden', 'sentido' => 1],
        'cobro_cuenta' => ['texto' => 'Cobro en cuenta corriente', 'sentido' => 1],
        'devolucion_orden' => ['texto' => 'Devolución de dinero (orden)', 'sentido' => -1],
        'devolucion_cuenta' => ['texto' => 'Devolución de dinero (cuenta corriente)', 'sentido' => -1],
        'reintegro_venta' => ['texto' => 'Reintegro de venta', 'sentido' => -1],
        'ingreso' => ['texto' => 'Otro ingreso', 'sentido' => 1],
        'gasto' => ['texto' => 'Gasto', 'sentido' => -1],
        'pago_proveedor' => ['texto' => 'Pago a proveedor', 'sentido' => -1],
        'cobro_proveedor' => ['texto' => 'Reintegro de proveedor', 'sentido' => 1],
        'transferencia' => ['texto' => 'Transferencia entre cuentas o medios', 'sentido' => null],
        // Etapa 1: tesorería. La acreditación pasa dinero de una cuenta a otra con comisión y retenciones;
        // aportes y retiros son del propietario (la contrapartida contable se elige a mano).
        'acreditacion' => ['texto' => 'Acreditación entre cuentas', 'sentido' => null],
        // Hito H: saldo inicial de una cuenta financiera (lo genera el asiento de apertura; no se carga a mano).
        'apertura' => ['texto' => 'Saldo inicial', 'sentido' => 1],
        'aporte' => ['texto' => 'Aporte de socio', 'sentido' => 1],
        'retiro' => ['texto' => 'Retiro de socio', 'sentido' => -1],
        'ajuste' => ['texto' => 'Ajuste de caja', 'sentido' => null],
        // Caja, etapa B: retiro de efectivo del personal (contra «Fondos a rendir») y devolución al rendirlo.
        'retiro_personal' => ['texto' => 'Retiro de caja del personal', 'sentido' => -1],
        'rendicion_fondos' => ['texto' => 'Devolución de un retiro', 'sentido' => 1],
        'reversion' => ['texto' => 'Reversión', 'sentido' => null],
    ];

    /** Cobros a clientes (ingreso de dinero por ventas, órdenes y cuentas). */
    public const COBROS = ['cobro_venta', 'cobro_orden', 'cobro_cuenta'];

    /** Dinero devuelto a clientes. */
    public const DEVOLUCIONES = ['devolucion_orden', 'devolucion_cuenta', 'reintegro_venta'];

    /**
     * @param  array{tipo: string, importe: string, medio: ?string, concepto: string, observaciones?: ?string, sentido?: int,
     *     origen?: ?Model, referencia?: ?Model, cliente_movimiento_id?: ?int, operacion?: ?string, fecha?: mixed, autorizado_por?: ?int,
     *     cuenta_financiera_id?: ?int, llegada?: ?string}  $d  llegada: con transferencia, «llego» o «despues» (Transferencias)
     */
    public static function registrar(array $d, User $usuario): CajaMovimiento
    {
        $tipo = $d['tipo'];
        if (! isset(self::TIPOS[$tipo]) || $tipo === 'reversion') {
            throw new \InvalidArgumentException("Tipo de movimiento de caja no válido: {$tipo}");
        }
        $sentido = self::TIPOS[$tipo]['sentido'] ?? ($d['sentido'] ?? null);
        if (! in_array($sentido, [1, -1], true)) {
            throw ValidationException::withMessages(['sentido' => 'Indicá si el dinero entra o sale.']);
        }
        $importe = Dinero::normalizar((string) $d['importe']);
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
        }
        self::exigirMedio($d['medio'] ?? null);
        // Etapa 1: la cuenta financiera indicada o la que el medio tenga por defecto (null = sin asignar).
        // Un movimiento de efectivo o transferencia sin cuenta (ni elegida ni por defecto) va a la cuenta del sistema del
        // medio: «Efectivo desconocido» o «Cuenta desconocida» (se crea la primera vez).
        // sin_cuenta: el movimiento queda sin cuenta a propósito (traspaso del saldo sin asignar).
        $cuenta = Etapa1Tesoreria::migrada() && ! ($d['sin_cuenta'] ?? false) ? Cuentas::resolver($d['cuenta_financiera_id'] ?? null, $d['medio']) : null;
        if ($cuenta === null && ! ($d['sin_cuenta'] ?? false)) {
            $cuenta = CuentaDesconocida::para($d['medio'] ?? null, $usuario);
        }

        $fecha = CuentaCorriente::fecha($d['fecha'] ?? null);

        return DB::transaction(function () use ($d, $usuario, $tipo, $sentido, $importe, $cuenta, $fecha) {
            // Caja, etapa B: no se registra dinero en un día cerrado ni durante el cierre que inició otra persona.
            Jornadas::exigirOperable($fecha, $usuario);

            $m = CajaMovimiento::create([
                'fecha' => $fecha,
                'tipo' => $tipo,
                'sentido' => $sentido,
                'importe' => $importe,
                'medio' => $d['medio'],
                'concepto' => Str::limit($d['concepto'], 197),
                'observaciones' => $d['observaciones'] ?? null,
                'user_id' => $usuario->id,
                'autorizado_por' => $d['autorizado_por'] ?? null,
                'origen_type' => isset($d['origen']) ? $d['origen']->getMorphClass() : null,
                'origen_id' => isset($d['origen']) ? $d['origen']->getKey() : null,
                'referencia_type' => isset($d['referencia']) ? $d['referencia']->getMorphClass() : null,
                'referencia_id' => isset($d['referencia']) ? $d['referencia']->getKey() : null,
                'cliente_movimiento_id' => $d['cliente_movimiento_id'] ?? null,
                'operacion' => $d['operacion'] ?? null,
            ] + ($cuenta === null ? [] : ['cuenta_financiera_id' => $cuenta]));
            Transferencias::registrar($m, $d['llegada'] ?? null, $usuario);

            return $m;
        });
    }

    /** Revierte un movimiento (una sola vez): otra fila con el sentido opuesto. */
    public static function revertir(CajaMovimiento $original, string $motivo, User $usuario, ?Model $referencia = null, ?int $clienteMovimientoId = null): CajaMovimiento
    {
        return DB::transaction(function () use ($original, $motivo, $usuario, $referencia, $clienteMovimientoId) {
            $original = CajaMovimiento::query()->lockForUpdate()->findOrFail($original->id);
            if ($original->tipo === 'reversion') {
                throw ValidationException::withMessages(['motivo' => 'Una reversión no se revierte: registrá un ajuste.']);
            }
            if ($original->reversion()->exists()) {
                throw ValidationException::withMessages(['motivo' => 'Este movimiento de caja ya fue revertido.']);
            }
            // Caja, etapa B: la reversión entra en la jornada de hoy (bloqueada durante un cierre ajeno o cerrada).
            Jornadas::exigirOperable(CuentaCorriente::fecha(null), $usuario);

            return CajaMovimiento::create([
                'fecha' => CuentaCorriente::fecha(null),
                'tipo' => 'reversion',
                'sentido' => -$original->sentido,
                'importe' => Dinero::normalizar($original->getRawOriginal('importe')),
                'medio' => $original->medio,
                'concepto' => Str::limit("Reversión de #{$original->id}: {$original->concepto}", 197),
                'observaciones' => $motivo,
                'user_id' => $usuario->id,
                'origen_type' => $original->origen_type,
                'origen_id' => $original->origen_id,
                'referencia_type' => $referencia?->getMorphClass(),
                'referencia_id' => $referencia?->getKey(),
                'cliente_movimiento_id' => $clienteMovimientoId,
                'revierte_id' => $original->id,
            ] + (($original->getAttributes()['cuenta_financiera_id'] ?? null) === null ? [] : ['cuenta_financiera_id' => $original->getAttributes()['cuenta_financiera_id']]));
        });
    }

    /**
     * Al revertir un movimiento de cuenta corriente que movió dinero (un pago, una
     * devolución), se revierte también su movimiento de caja. Si no movió dinero, nada.
     */
    public static function alRevertirCuenta(ClienteMovimiento $original, ClienteMovimiento $reversion, string $motivo, User $usuario): void
    {
        // El vigente: si el MODO AVATAR movió el cobro de cuenta, el primero ya está revertido.
        $caja = CajaMovimiento::query()->where('cliente_movimiento_id', $original->id)->where('tipo', '!=', 'reversion')
            ->whereDoesntHave('reversion')->orderByDesc('id')->first();
        if ($caja && ! $caja->reversion()->exists()) {
            self::revertir($caja, $motivo, $usuario, $reversion, $reversion->id);
        }
    }

    /**
     * Revierte el movimiento de caja generado por un registro (p. ej. un pago de venta), si existe y está vigente.
     * Si el MODO AVATAR lo pasó a otra cuenta, el vigente es el que lo reemplazó (su referencia es el movimiento
     * anterior): se sigue esa cadena.
     */
    public static function revertirDe(Model $referencia, string $tipo, string $motivo, User $usuario): void
    {
        $caja = CajaMovimiento::query()->where('referencia_type', $referencia->getMorphClass())->where('referencia_id', $referencia->getKey())
            ->where('tipo', $tipo)->first();
        for ($i = 0; $caja !== null && $i < 20 && $caja->reversion()->exists(); $i++) {
            $caja = CajaMovimiento::query()->where('referencia_type', $caja->getMorphClass())->where('referencia_id', $caja->id)->where('tipo', $tipo)->first();
        }
        if ($caja && ! $caja->reversion()->exists()) {
            self::revertir($caja, $motivo, $usuario);
        }
    }

    public static function exigirMedio(?string $medio): void
    {
        if ($medio === null || ! in_array($medio, MedioPago::claves(), true)) {
            throw ValidationException::withMessages(['medio' => 'Elegí un medio de pago válido.']);
        }
    }

    public static function nuevaOperacion(): string
    {
        return (string) Str::uuid();
    }
}
