<?php

namespace App\Support\Clientes;

use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\User;
use App\Support\Finanzas\Caja;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cuenta corriente de los clientes: único lugar donde se registran movimientos.
 *
 * Saldo = SUM(importe × signo) de los movimientos (no se guarda en ningún lado):
 *   saldo > 0 → dinero a favor del cliente · saldo < 0 → deuda pendiente.
 * Así un pago mayor que la deuda deja el excedente a favor, sin cálculos aparte.
 *
 * Cada registro corre en una transacción y bloquea la fila del cliente (SELECT … FOR UPDATE):
 * dos operaciones simultáneas sobre el mismo cliente se hacen una después de la otra,
 * y las validaciones que dependen del saldo (pago, devolución) ven el saldo real.
 *
 * Preparado para integraciones: registrar() acepta una operación de origen (venta,
 * reparación…) que queda en origen_type / origen_id.
 */
final class CuentaCorriente
{
    /** Zona horaria del negocio para la fecha de los movimientos (la app trabaja en UTC). */
    public const ZONA = 'America/Argentina/Buenos_Aires';

    /** Saldo de cada fila de "clientes" (para filtrar y ordenar el listado). */
    public const SALDO_SQL = '(SELECT COALESCE(SUM(cliente_movimientos.importe * cliente_movimientos.signo), 0) FROM cliente_movimientos WHERE cliente_movimientos.cliente_id = clientes.id)';

    public const ESTADOS = [
        'a_favor' => 'Dinero a favor',
        'deuda' => 'Con deuda',
        'al_dia' => 'Al día',
        'sin_movimientos' => 'Sin movimientos',
    ];

    public static function saldo(int $clienteId): string
    {
        return Dinero::normalizar(DB::table('cliente_movimientos')->where('cliente_id', $clienteId)
            ->selectRaw('COALESCE(SUM(importe * signo), 0) AS saldo')->value('saldo'));
    }

    /** Saldo a favor, deuda y estado a partir del saldo y la cantidad de movimientos. */
    public static function resumen(mixed $saldo, int $cantidad): array
    {
        $saldo = Dinero::normalizar($saldo);
        $signo = Dinero::comparar($saldo, '0');

        return [
            'saldo' => $saldo,
            'a_favor' => $signo > 0 ? $saldo : '0.00',
            'deuda' => $signo < 0 ? Dinero::negar($saldo) : '0.00',
            'estado' => $cantidad === 0 ? 'sin_movimientos' : ($signo > 0 ? 'a_favor' : ($signo < 0 ? 'deuda' : 'al_dia')),
            'movimientos' => $cantidad,
        ];
    }

    public static function resumenDe(Cliente $cliente): array
    {
        return self::resumen(self::saldo($cliente->id), $cliente->movimientos()->count());
    }

    /**
     * Registra un movimiento manual (o de una operación de origen).
     *
     * @param  array{tipo: string, importe: string, fecha?: mixed, concepto: string, observaciones?: ?string, sentido?: ?string}  $datos
     *
     * @throws ValidationException si el movimiento no es válido para el saldo actual
     */
    public static function registrar(Cliente $cliente, array $datos, User $usuario, ?Model $origen = null): ClienteMovimiento
    {
        $tipo = $datos['tipo'];
        if (! in_array($tipo, ClienteMovimiento::MANUALES, true)) {
            throw ValidationException::withMessages(['tipo' => 'Tipo de movimiento no válido.']);
        }
        $importe = Dinero::desdeEntrada($datos['importe']);
        if ($importe === null || ! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
        }

        return DB::transaction(function () use ($cliente, $datos, $usuario, $origen, $tipo, $importe) {
            self::bloquear($cliente);
            $saldo = self::saldo($cliente->id);

            if ($tipo === 'pago' && Dinero::comparar($saldo, '0') >= 0) {
                throw ValidationException::withMessages(['importe' => 'El cliente no tiene deuda pendiente. Para dejar dinero a su favor, usá «Dinero a favor».']);
            }
            $aFavor = Dinero::comparar($saldo, '0') > 0 ? $saldo : '0.00';
            if ($tipo === 'devolucion' && Dinero::comparar($importe, $aFavor) > 0) {
                throw ValidationException::withMessages(['importe' => 'La devolución no puede superar el dinero a favor del cliente ('.Dinero::formatear($aFavor).').']);
            }

            $signo = ClienteMovimiento::TIPOS[$tipo]['signo'] ?? match ($datos['sentido'] ?? null) {
                'a_favor' => 1,
                'en_contra' => -1,
                default => throw ValidationException::withMessages(['sentido' => 'Elegí si el ajuste es a favor o en contra del cliente.']),
            };

            $movimiento = new ClienteMovimiento([
                'tipo' => $tipo,
                'importe' => $importe,
                'signo' => $signo,
                'fecha' => self::fecha($datos['fecha'] ?? null),
                'concepto' => $datos['concepto'],
                'observaciones' => $datos['observaciones'] ?? null,
            ]);
            $movimiento->forceFill(['cliente_id' => $cliente->id, 'user_id' => $usuario->id]);
            if ($origen) {
                $movimiento->origen()->associate($origen);
            }
            $movimiento->save();

            return $movimiento;
        });
    }

    /**
     * Dinero que entrega el cliente por una operación (seña, pago de venta u orden).
     * Si tiene deuda se registra como «pago» (el excedente queda a favor); si no, como
     * «dinero a favor». Se decide con el saldo bloqueado, dentro de la transacción.
     */
    public static function registrarIngreso(Cliente $cliente, string $importe, string $concepto, ?string $observaciones, User $usuario, ?Model $origen = null): ClienteMovimiento
    {
        return DB::transaction(function () use ($cliente, $importe, $concepto, $observaciones, $usuario, $origen) {
            self::bloquear($cliente);
            $tipo = Dinero::comparar(self::saldo($cliente->id), '0') < 0 ? 'pago' : 'credito';

            return self::registrar($cliente, ['tipo' => $tipo, 'importe' => $importe, 'concepto' => $concepto, 'observaciones' => $observaciones], $usuario, $origen);
        });
    }

    /** Etapa 22: mitad de un par «aplicacion» (saldo a favor usado en una venta). Solo lo llama RegistroVentas. */
    public static function aplicacion(Cliente $cliente, string $importe, int $signo, string $concepto, User $usuario, Model $origen): ClienteMovimiento
    {
        return DB::transaction(function () use ($cliente, $importe, $signo, $concepto, $usuario, $origen) {
            self::bloquear($cliente);
            $m = new ClienteMovimiento(['tipo' => 'aplicacion', 'importe' => Dinero::normalizar($importe), 'signo' => $signo,
                'fecha' => self::fecha(null), 'concepto' => Str::limit($concepto, 157)]);
            $m->forceFill(['cliente_id' => $cliente->id, 'user_id' => $usuario->id]);
            $m->origen()->associate($origen);
            $m->save();

            return $m;
        });
    }

    /**
     * Resumen de una operación (orden o venta) a partir de SUS movimientos en el libro:
     * cargado (cargos − sus reversiones) y pagado (pagos y créditos − devoluciones y reversiones).
     * Los ajustes cuentan según su signo (+ pagado, − cargado).
     *
     * @return array{cargado: string, pagado: string, pendiente: string, a_favor: string}
     */
    public static function totalesDeOrigen(Model $origen): array
    {
        $movimientos = ClienteMovimiento::query()
            ->where('origen_type', $origen->getMorphClass())->where('origen_id', $origen->getKey())
            ->with('revertido:id,tipo,signo')->get();

        return self::sumarMovimientos($movimientos);
    }

    /**
     * totalesDeOrigen() de varias operaciones del mismo tipo en una sola consulta (listados).
     *
     * @param  Collection<int, covariant Model>  $origenes
     * @return array<int, array{cargado: string, pagado: string, pendiente: string, a_favor: string}> id => totales
     */
    public static function totalesDeOrigenes(Collection $origenes): array
    {
        if ($origenes->isEmpty()) {
            return [];
        }
        $movimientos = ClienteMovimiento::query()
            ->where('origen_type', $origenes->first()->getMorphClass())->whereIn('origen_id', $origenes->map->getKey()->all())
            ->with('revertido:id,tipo,signo')->get()->groupBy('origen_id');

        return $origenes->mapWithKeys(fn (Model $o) => [$o->getKey() => self::sumarMovimientos($movimientos->get($o->getKey()) ?? collect())])->all();
    }

    /**
     * @param  Collection<int, ClienteMovimiento>  $movimientos
     * @return array{cargado: string, pagado: string, pendiente: string, a_favor: string}
     */
    public static function sumarMovimientos(Collection $movimientos): array
    {
        $cargado = '0.00';
        $pagado = '0.00';
        foreach ($movimientos as $m) {
            $importe = Dinero::normalizar($m->getRawOriginal('importe'));
            $base = $m->tipo === 'reversion' ? $m->revertido : $m;
            $esCargo = $base->tipo === 'cargo' || ($base->tipo === 'ajuste' && $base->signo < 0);
            $efecto = $m->signo > 0 ? $importe : Dinero::negar($importe);
            if ($esCargo) {
                $cargado = Dinero::restar($cargado, $efecto); // un cargo (−) suma a lo cargado
            } else {
                $pagado = Dinero::sumar($pagado, $efecto);
            }
        }
        $diferencia = Dinero::restar($cargado, $pagado);

        return [
            'cargado' => $cargado,
            'pagado' => $pagado,
            'pendiente' => Dinero::comparar($diferencia, '0') > 0 ? $diferencia : '0.00',
            'a_favor' => Dinero::comparar($diferencia, '0') < 0 ? Dinero::negar($diferencia) : '0.00',
        ];
    }

    /**
     * Revierte un movimiento: registra uno nuevo con el mismo importe y el efecto opuesto,
     * enlazado al original. El original queda intacto. Cada movimiento se revierte una sola vez.
     */
    public static function revertir(Cliente $cliente, ClienteMovimiento $original, string $motivo, User $usuario): ClienteMovimiento
    {
        return DB::transaction(function () use ($cliente, $original, $motivo, $usuario) {
            $reversion = self::revertirUno($cliente, $original, $motivo, $usuario);
            // Billetera: un «aplicacion» va de a pares (+ en la operación pagada, − en el pago). Se revierten juntos:
            // si no, quedaría la billetera consumida sin pago, o el pago sin descontarse de la billetera.
            if ($original->tipo === 'aplicacion' && ($par = Billetera::contrapartida($original)) && ! $par->reversion()->exists()) {
                self::revertirUno($cliente, $par, $motivo, $usuario);
            }

            return $reversion;
        });
    }

    private static function revertirUno(Cliente $cliente, ClienteMovimiento $original, string $motivo, User $usuario): ClienteMovimiento
    {
        return DB::transaction(function () use ($cliente, $original, $motivo, $usuario) {
            self::bloquear($cliente);
            $original = ClienteMovimiento::query()->where('cliente_id', $cliente->id)->lockForUpdate()->findOrFail($original->id);

            if ($original->tipo === 'reversion') {
                throw ValidationException::withMessages(['motivo' => 'Una reversión no se revierte: si hace falta, registrá un ajuste.']);
            }
            if ($original->reversion()->exists()) {
                throw ValidationException::withMessages(['motivo' => 'Este movimiento ya fue revertido.']);
            }

            $reversion = new ClienteMovimiento([
                'tipo' => 'reversion',
                'importe' => Dinero::normalizar($original->getRawOriginal('importe')),
                'signo' => -$original->signo,
                'fecha' => self::fecha(null),
                'concepto' => Str::limit("Reversión del movimiento #{$original->id}: {$original->concepto}", 157),
                'observaciones' => $motivo,
            ]);
            // La reversión conserva la operación de origen (orden, venta…) para que sus totales la descuenten.
            $reversion->forceFill([
                'cliente_id' => $cliente->id,
                'user_id' => $usuario->id,
                'movimiento_revertido_id' => $original->id,
                'origen_type' => $original->origen_type,
                'origen_id' => $original->origen_id,
            ])->save();
            // Etapa 17A: si el movimiento movió dinero (un pago, una devolución), su caja también se revierte.
            Caja::alRevertirCuenta($original, $reversion, $motivo, $usuario);

            return $reversion;
        });
    }

    /**
     * Historial con el saldo resultante después de cada movimiento (orden fecha, id),
     * calculado sobre TODOS los movimientos del cliente aunque se filtre un período o un tipo.
     *
     * @param  array{desde?: string, hasta?: string, tipo?: string}  $filtros
     */
    public static function historial(Cliente $cliente, array $filtros, int $porPagina = 25): LengthAwarePaginator
    {
        $movimientos = DB::table('cliente_movimientos as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.cliente_id', $cliente->id)
            ->select(['m.id', 'm.tipo', 'm.importe', 'm.signo', 'm.fecha', 'm.concepto', 'm.observaciones',
                'm.movimiento_revertido_id', 'm.origen_type', 'm.origen_id', 'm.created_at', 'u.name as usuario'])
            ->selectRaw('SUM(m.importe * m.signo) OVER (ORDER BY m.fecha, m.id) AS saldo_resultante')
            ->selectRaw('(SELECT r.id FROM cliente_movimientos r WHERE r.movimiento_revertido_id = m.id) AS revertido_por');

        return DB::query()->fromSub($movimientos, 'h')
            ->when(! empty($filtros['desde']), fn ($q) => $q->where('fecha', '>=', $filtros['desde'].' 00:00:00'))
            ->when(! empty($filtros['hasta']), fn ($q) => $q->where('fecha', '<', Carbon::parse($filtros['hasta'])->addDay()->format('Y-m-d').' 00:00:00'))
            ->when(! empty($filtros['tipo']), fn ($q) => $q->where('tipo', $filtros['tipo']))
            ->orderByDesc('fecha')->orderByDesc('id')
            ->paginate($porPagina)
            ->withQueryString()
            ->through(fn ($m) => [
                'id' => $m->id,
                'fecha' => Carbon::parse($m->fecha)->format('d/m/Y H:i'),
                'tipo' => $m->tipo,
                'tipo_texto' => ClienteMovimiento::textoTipo($m->tipo),
                'concepto' => $m->concepto,
                'observaciones' => $m->observaciones,
                'importe' => Dinero::normalizar($m->importe),
                'signo' => (int) $m->signo,
                'saldo_resultante' => Dinero::normalizar($m->saldo_resultante),
                'usuario' => $m->usuario,
                'registrado' => Carbon::parse($m->created_at)->setTimezone(self::ZONA)->format('d/m/Y H:i'),
                'revierte_a' => $m->movimiento_revertido_id,
                'revertido_por' => $m->revertido_por,
                'origen' => $m->origen_type ? class_basename($m->origen_type)." #{$m->origen_id}" : null,
                // Para enlazar el origen en la ficha (HistorialCliente::enlazarOrigenes).
                'origen_tipo' => $m->origen_type,
                'origen_id' => $m->origen_id === null ? null : (int) $m->origen_id,
                'puede_revertir' => $m->tipo !== 'reversion' && $m->revertido_por === null,
            ]);
    }

    /** Fecha del movimiento en la hora del negocio (por defecto, ahora). */
    public static function fecha(mixed $valor): Carbon
    {
        return $valor ? Carbon::parse($valor, self::ZONA) : Carbon::now(self::ZONA)->startOfMinute();
    }

    /** Bloquea la fila del cliente hasta el final de la transacción (no admite clientes dados de baja). */
    private static function bloquear(Cliente $cliente): void
    {
        if (Cliente::query()->whereKey($cliente->id)->lockForUpdate()->first(['id']) === null) {
            throw ValidationException::withMessages(['importe' => 'El cliente está dado de baja: restauralo para registrar movimientos.']);
        }
    }
}
