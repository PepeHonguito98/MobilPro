<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\Cliente;
use App\Models\ClienteMovimiento;
use App\Models\Gasto;
use App\Models\OrdenReparacion;
use App\Models\ProveedorMovimiento;
use App\Models\Venta;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Tesoreria;
use App\Support\Ordenes\PagosOrden;
use App\Support\Tesoreria\Bolsillo;
use App\Support\Ventas\RegistroVentas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * MODO AVATAR sobre los movimientos de la caja. «Eliminar» no borra nada: revierte el movimiento con el
 * servicio de su módulo (gasto, proveedor, cuenta corriente de la orden o venta, o caja manual), así la
 * caja, la cuenta corriente y la contabilidad quedan consistentes. «Recuperar» registra otro movimiento
 * igual por el mismo camino. El original y su reversión quedan a la vista; cada paso queda en el
 * historial de intervenciones.
 */
final class MovimientosCaja
{
    public const MODULO = 'caja';

    /** Tipos que se pueden recuperar desde la caja (los demás se registran de nuevo en su módulo). */
    public const RECUPERABLES = ['ingreso', 'ajuste', 'transferencia', 'gasto', 'pago_proveedor', 'cobro_orden', 'cobro_venta'];

    /** Por qué un movimiento no se elimina desde la caja, o null. */
    public static function bloqueoEliminar(CajaMovimiento $m): ?string
    {
        return match (true) {
            $m->tipo === 'reversion' => 'Una reversión no se elimina: recuperá el movimiento original.',
            in_array($m->tipo, ['retiro_personal', 'rendicion_fondos'], true) => 'Los retiros del personal se anulan desde Caja del día (así el retiro y su rendición quedan parejos).',
            $m->tipo === 'apertura' => 'El saldo inicial es parte del asiento de apertura: se corrige con un asiento en Contabilidad.',
            in_array($m->tipo, [...Caja::COBROS, ...Caja::DEVOLUCIONES], true) && $m->cliente_movimiento_id === null => 'Este movimiento no tiene cuenta corriente: se corrige desde su venta u orden (anulación o devolución).',
            ($socio = Bolsillo::bloqueo($m)) !== null => $socio,
            $m->tipo === 'gasto' && self::gasto($m) === null => 'No se encontró el gasto de este movimiento.',
            ($baja = self::clienteDeBaja($m)) !== null => "El cliente {$baja} está dado de baja y su cuenta corriente no admite movimientos: restauralo en Clientes para eliminar este cobro.",
            default => null,
        };
    }

    /** Nombre del cliente dado de baja del movimiento de cuenta corriente, o null. */
    private static function clienteDeBaja(CajaMovimiento $m): ?string
    {
        if ($m->cliente_movimiento_id === null) {
            return null;
        }
        $clienteId = ClienteMovimiento::query()->whereKey($m->cliente_movimiento_id)->value('cliente_id');
        $cliente = $clienteId ? Cliente::withTrashed()->find($clienteId) : null;

        return $cliente?->trashed() ? $cliente->nombreCompleto() : null;
    }

    /** Elimina (revierte) un movimiento vigente. */
    public static function eliminar(CajaMovimiento $movimiento, Intervencion $i): void
    {
        DB::transaction(function () use ($movimiento, $i) {
            $m = CajaMovimiento::query()->lockForUpdate()->findOrFail($movimiento->id);
            if ($bloqueo = self::bloqueoEliminar($m)) {
                throw ValidationException::withMessages(['movimiento' => $bloqueo]);
            }
            if ($m->reversion()->exists()) {
                throw ValidationException::withMessages(['movimiento' => 'Este movimiento ya está anulado o eliminado.']);
            }
            $motivo = "MODO AVATAR: {$i->motivo}";
            $proveedor = $m->tipo === 'pago_proveedor' ? self::proveedor($m) : null;
            match (true) {
                $m->tipo === 'gasto' => Gastos::anular(self::gasto($m), $i),
                $proveedor !== null => Tesoreria::revertirProveedor($proveedor, $i->motivo, $i->usuario),
                $m->cliente_movimiento_id !== null => self::revertirCuenta($m, $i),
                in_array($m->tipo, Tesoreria::MANUALES, true) => Tesoreria::anularManual($m, $motivo, $i->usuario),
                default => Caja::revertir($m, $motivo, $i->usuario),
            };
            $reversion = $m->reversion()->first()
                ?? throw ValidationException::withMessages(['movimiento' => 'No se pudo revertir el movimiento en la caja.']);
            self::registrar($m, 'caja_eliminar', ['importe' => Dinero::normalizar($m->getRawOriginal('importe')), 'texto' => 'Vigente'],
                ['texto' => "Eliminado (reversión #{$reversion->id})"], $i);
        });
    }

    /** Vuelve a registrar un movimiento eliminado. */
    public static function recuperar(CajaMovimiento $movimiento, Intervencion $i): void
    {
        DB::transaction(function () use ($movimiento, $i) {
            $m = CajaMovimiento::query()->lockForUpdate()->findOrFail($movimiento->id);
            if ($bloqueo = self::bloqueoRecuperar($m)) {
                throw ValidationException::withMessages(['movimiento' => $bloqueo]);
            }
            $importe = Dinero::normalizar($m->getRawOriginal('importe'));
            $nota = "Recupera el movimiento #{$m->id} (MODO AVATAR)";
            $texto = match ($m->tipo) {
                'gasto' => 'Gasto #'.Gastos::recuperar(self::gasto($m), $i)->id,
                'pago_proveedor' => 'Pago #'.self::repetirPago(self::proveedor($m), $i)->id,
                'cobro_orden' => 'Cobro #'.PagosOrden::registrar(self::origen($m), null, [['medio' => $m->medio, 'importe' => $importe]], $i->usuario, null, $nota)[0]->id,
                'cobro_venta' => self::cobrarVenta(self::origen($m), $m, $importe, $i),
                default => self::copiar($m, $i),
            };
            self::registrar($m, 'caja_recuperar', ['texto' => 'Eliminado'], ['texto' => "Recuperado como {$texto}"], $i);
        });
    }

    /** Por qué un movimiento no se recupera, o null. */
    public static function bloqueoRecuperar(CajaMovimiento $m): ?string
    {
        if ($m->tipo === 'reversion' || ! $m->reversion()->exists()) {
            return 'Solo se recupera un movimiento anulado o eliminado.';
        }
        if (self::recuperado($m)) {
            return 'Este movimiento ya fue recuperado.';
        }
        if (! in_array($m->tipo, self::RECUPERABLES, true)) {
            return 'Este tipo de movimiento no se recupera desde la caja: registralo de nuevo desde su módulo.';
        }
        // Un gasto anulado se recupera igual que desde Gastos (Gastos::recuperable detecta si ya se reemplazó). El resto,
        // solo si se eliminó desde acá: una reversión hecha en su módulo puede tener ya su reemplazo (p. ej. un cobro corregido).
        if ($m->tipo !== 'gasto' && ! self::eliminado($m)) {
            return 'Se anuló fuera del MODO AVATAR de la caja (quizá ya tiene su reemplazo): registralo de nuevo desde su módulo.';
        }

        return match ($m->tipo) {
            'gasto' => ($g = self::gasto($m)) === null || ! Gastos::recuperable($g) ? 'El gasto no se puede recuperar (ya fue corregido o recuperado, o tiene vínculos que lo impiden).' : null,
            'pago_proveedor' => self::proveedor($m) === null ? 'No se encontró el pago al proveedor.' : null,
            'cobro_orden', 'cobro_venta' => self::origen($m) === null ? 'La orden o la venta está eliminada o ya no existe: recuperala antes.' : null,
            default => null,
        };
    }

    /**
     * Estado de MODO AVATAR de varios movimientos (para el listado de la caja).
     *
     * @param  Collection<int, CajaMovimiento>  $movimientos
     * @return array<int, array{eliminado: bool, bloqueo_eliminar: ?string, bloqueo_recuperar: ?string}>
     */
    public static function estados(Collection $movimientos): array
    {
        $ops = AvatarIntervencion::query()->where('modulo', self::MODULO)->whereIn('modulo_id', $movimientos->pluck('id'))
            ->get(['modulo_id', 'operacion'])->groupBy('modulo_id');
        $res = [];
        foreach ($movimientos as $m) {
            $hechas = ($ops[$m->id] ?? collect())->pluck('operacion');
            $res[$m->id] = [
                'eliminado' => $hechas->contains('caja_eliminar') && ! $hechas->contains('caja_recuperar'),
                'bloqueo_eliminar' => $m->estado() === 'vigente' ? self::bloqueoEliminar($m) : 'No está vigente.',
                'bloqueo_recuperar' => $m->estado() === 'revertido' ? self::bloqueoRecuperar($m) : 'No está anulado.',
            ];
        }

        return $res;
    }

    private static function eliminado(CajaMovimiento $m): bool
    {
        return AvatarIntervencion::query()->where('modulo', self::MODULO)->where('modulo_id', $m->id)->where('operacion', 'caja_eliminar')->exists();
    }

    private static function recuperado(CajaMovimiento $m): bool
    {
        return AvatarIntervencion::query()->where('modulo', self::MODULO)->where('modulo_id', $m->id)->where('operacion', 'caja_recuperar')->exists();
    }

    private static function gasto(CajaMovimiento $m): ?Gasto
    {
        return Gasto::query()->where('caja_movimiento_id', $m->id)->first();
    }

    private static function proveedor(CajaMovimiento $m): ?ProveedorMovimiento
    {
        return $m->referencia_type === (new ProveedorMovimiento)->getMorphClass() ? ProveedorMovimiento::query()->with('proveedor')->find($m->referencia_id) : null;
    }

    /** Orden o venta del cobro, si existe y no está en la papelera. */
    private static function origen(CajaMovimiento $m): OrdenReparacion|Venta|null
    {
        return match ($m->origen_type) {
            (new OrdenReparacion)->getMorphClass() => OrdenReparacion::query()->find($m->origen_id),
            (new Venta)->getMorphClass() => Venta::query()->find($m->origen_id),
            default => null,
        };
    }

    /**
     * Cobro o devolución con cuenta corriente: se revierte el movimiento del cliente (que revierte su caja).
     * De una orden o venta vigente, por Importes (estado y contabilidad); de una orden eliminada, por Huerfanos.
     */
    private static function revertirCuenta(CajaMovimiento $m, Intervencion $i): void
    {
        $cuenta = ClienteMovimiento::query()->with('cliente')->find($m->cliente_movimiento_id);
        $base = self::origen($m);
        if ($cuenta?->cliente !== null && ! $cuenta->reversion()->exists()) {
            match (true) {
                Huerfanos::consulta()->whereKey($m->id)->exists() => Huerfanos::revertir($m->id, $i),
                $base !== null && Importes::reversibles($base)->contains('id', $cuenta->id) => Importes::revertir($base, $cuenta->id, $i),
                default => CuentaCorriente::revertir($cuenta->cliente, $cuenta, "MODO AVATAR: {$i->motivo}", $i->usuario),
            };
        }
        // Sin cuenta corriente vigente, la caja se revierte directamente.
        if (! $m->reversion()->exists()) {
            Caja::revertir($m, "MODO AVATAR: {$i->motivo}", $i->usuario);
        }
    }

    private static function repetirPago(ProveedorMovimiento $p, Intervencion $i): ProveedorMovimiento
    {
        return Tesoreria::movimientoProveedor($p->proveedor, [
            'tipo' => 'pago', 'importe' => Dinero::normalizar($p->getRawOriginal('importe')), 'medio' => $p->medio, 'fecha' => $p->fecha->format('Y-m-d H:i:s'),
            'descripcion' => Str::limit("{$p->descripcion} (recuperado en MODO AVATAR)", 190, ''), 'comprobante_tipo' => $p->comprobante_tipo, 'comprobante_numero' => $p->comprobante_numero,
        ], $i->usuario);
    }

    private static function cobrarVenta(Venta $venta, CajaMovimiento $m, string $importe, Intervencion $i): string
    {
        RegistroVentas::registrarPago($venta, (string) $m->medio, $importe, $i->usuario);

        return "cobro de {$venta->numero}";
    }

    /** Ingreso, ajuste o transferencia (las dos filas): se registran de nuevo con los mismos datos y la fecha original. */
    private static function copiar(CajaMovimiento $m, Intervencion $i): string
    {
        $filas = $m->tipo === 'transferencia' && $m->operacion
            ? CajaMovimiento::query()->where('operacion', $m->operacion)->where('tipo', 'transferencia')->orderBy('id')->get()
            : collect([$m]);
        $operacion = $filas->count() > 1 ? Caja::nuevaOperacion() : null;
        $ids = [];
        foreach ($filas as $f) {
            $ids[] = Caja::registrar([
                'tipo' => $f->tipo, 'sentido' => $f->sentido, 'importe' => Dinero::normalizar($f->getRawOriginal('importe')), 'medio' => $f->medio,
                'concepto' => $f->concepto, 'observaciones' => trim("MODO AVATAR: recupera el #{$f->id}. {$i->motivo}"), 'operacion' => $operacion,
                'fecha' => $f->fecha->format('Y-m-d H:i:s'), 'cuenta_financiera_id' => $f->getAttributes()['cuenta_financiera_id'] ?? null,
            ], $i->usuario)->id;
        }

        return 'movimiento #'.implode(' y #', $ids);
    }

    /**
     * @param  array<string, mixed>|null  $anterior
     * @param  array<string, mixed>|null  $nuevo
     */
    private static function registrar(CajaMovimiento $m, string $operacion, ?array $anterior, ?array $nuevo, Intervencion $i): void
    {
        AvatarIntervencion::create([
            'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
            'modulo_id' => $m->id, 'referencia' => "Caja #{$m->id}", 'operacion' => $operacion, 'entidad' => self::MODULO, 'registro_id' => $m->id,
            'campo' => Str::limit("{$m->textoTipo()}: {$m->concepto}", 190, ''), 'anterior' => $anterior, 'nuevo' => $nuevo, 'motivo' => $i->motivo,
            'recupera_id' => $i->recuperaId, 'created_at' => now(),
        ]);
    }
}
