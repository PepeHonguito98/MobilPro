<?php

namespace App\Support\Tesoreria;

use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\Socio;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Finanzas\Caja;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Cuenta desconocida»: la cuenta de transferencias donde entran los cobros de ventas y órdenes (señas, pagos,
 * entregas) cuando no se especificó en qué cuenta entró el dinero. Es una cuenta del sistema: se reconoce por la clave
 * de su cuenta contable, no se renombra, no se desactiva ni se elimina.
 *
 * Desde ella, un Programador o un Socio registra los retiros que hizo: un retiro de socio a su nombre, con
 * contrapartida en «Retiros de socios» (patrimonio), que se crea la primera vez.
 */
final class CuentaDesconocida
{
    public const NOMBRE = 'Cuenta desconocida';

    public const TIPO = 'desconocida';

    public const CLAVE = 'caja_desconocida';

    public const CLAVE_RETIROS = 'retiros_socios';

    public const MEDIO = 'transferencia';

    /** Id de la cuenta (null si no existe todavía o la base no tiene tesorería). Sin caché: la base activa puede cambiar. */
    public static function id(): ?int
    {
        if (! Etapa1Tesoreria::migrada()) {
            return null;
        }
        $id = DB::table('cuentas_financieras as f')->join('cuentas_contables as c', 'c.id', '=', 'f.cuenta_contable_id')
            ->where('c.clave', self::CLAVE)->value('f.id');

        return $id === null ? null : (int) $id;
    }

    public static function es(CuentaFinanciera|int|null $cuenta): bool
    {
        $id = $cuenta instanceof CuentaFinanciera ? $cuenta->id : $cuenta;

        return $id !== null && $id === self::id();
    }

    /** Cuenta para un cobro con transferencia sin cuenta indicada (null = como antes: la del medio o sin asignar). */
    public static function paraCobro(string $tipo, ?string $medio): ?int
    {
        return $medio === self::MEDIO && in_array($tipo, ['cobro_venta', 'cobro_orden'], true) ? self::id() : null;
    }

    /** Crea la cuenta (y su cuenta contable 1.1.NN con la clave del sistema) si no existe. */
    public static function crear(User $u): CuentaFinanciera
    {
        if (($id = self::id()) !== null) {
            return CuentaFinanciera::query()->findOrFail($id);
        }

        return DB::transaction(function () use ($u) {
            $c = Cuentas::crearCuenta(['nombre' => self::NOMBRE, 'tipo' => self::TIPO], $u, true);
            CuentaContable::query()->whereKey($c->cuenta_contable_id)->update(['clave' => self::CLAVE, 'sistema' => true]);

            return $c;
        });
    }

    /** Lo que quedó en transferencia sin cuenta asignada (lo anterior a las cuentas financieras). */
    public static function saldoSinAsignar(): string
    {
        $neto = DB::table('caja_movimientos')->where('medio', self::MEDIO)->whereNull('cuenta_financiera_id')
            ->selectRaw('COALESCE(SUM(importe * sentido), 0) AS neto')->value('neto');

        return Dinero::normalizar((string) $neto);
    }

    /**
     * Pasa el saldo de transferencia sin asignar a la cuenta, con una transferencia entre cuentas (dos movimientos de
     * la misma operación, con fecha de hoy). Los cobros y gastos viejos no se tocan. Devuelve el importe pasado.
     */
    public static function traspasarSinAsignar(User $u): string
    {
        return DB::transaction(function () use ($u) {
            $cuenta = self::crear($u);
            DB::table('caja_movimientos')->where('medio', self::MEDIO)->whereNull('cuenta_financiera_id')->lockForUpdate()->get(['id']);
            $saldo = self::saldoSinAsignar();
            if (Dinero::comparar($saldo, '0') === 0) {
                return '0.00';
            }
            $entra = Dinero::comparar($saldo, '0') > 0;
            $importe = $entra ? $saldo : Dinero::restar('0', $saldo);
            $op = Caja::nuevaOperacion();
            $texto = $entra ? 'Transferencia sin asignar → '.self::NOMBRE : self::NOMBRE.' → transferencia sin asignar';
            foreach ([[$entra ? -1 : 1, null], [$entra ? 1 : -1, $cuenta->id]] as [$sentido, $cuentaId]) {
                Caja::registrar(['tipo' => 'transferencia', 'sentido' => $sentido, 'importe' => $importe, 'medio' => self::MEDIO,
                    'concepto' => $texto, 'observaciones' => 'Saldo de transferencias anteriores a las cuentas, sin cuenta indicada.',
                    'operacion' => $op, 'cuenta_financiera_id' => $cuentaId, 'sin_cuenta' => $cuentaId === null], $u);
            }

            return $saldo;
        });
    }

    /**
     * Retiro de un Programador o Socio desde la cuenta: retiro de socio a su nombre (el socio se crea con el nombre del
     * usuario si no existe) con contrapartida en «Retiros de socios». No deja la cuenta en negativo.
     *
     * @param  array{importe: string, observaciones?: ?string, fecha?: ?string}  $d
     */
    public static function retirar(array $d, User $u): void
    {
        $cuentaId = self::id() ?? throw ValidationException::withMessages(['importe' => 'Todavía no existe «'.self::NOMBRE.'».']);
        $importe = Dinero::normalizar((string) $d['importe']);
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'Escribí el importe retirado.']);
        }
        if (mb_strlen(trim((string) ($d['observaciones'] ?? ''))) < 5) {
            throw ValidationException::withMessages(['observaciones' => 'Explicá el motivo del retiro (mínimo 5 caracteres).']);
        }
        DB::transaction(function () use ($d, $u, $cuentaId, $importe) {
            CuentaFinanciera::query()->lockForUpdate()->findOrFail($cuentaId);
            $saldo = Cuentas::saldo($cuentaId);
            if (Dinero::comparar($importe, $saldo) > 0) {
                throw ValidationException::withMessages(['importe' => '«'.self::NOMBRE.'» tiene '.Dinero::formatear($saldo).': no se puede retirar más.']);
            }
            $socio = Socio::query()->where('nombre', $u->name)->first() ?? Socios::crear($u->name, $u);
            if (! $socio->activo) {
                $socio->update(['activo' => true]);
            }
            Socios::mover([
                'tipo' => 'retiro', 'socio_id' => $socio->id, 'cuenta_financiera_id' => $cuentaId, 'cuenta_contrapartida_id' => self::cuentaRetiros(),
                'importe' => $importe, 'concepto' => "Retiro de {$u->name} desde ".self::NOMBRE, 'observaciones' => trim((string) $d['observaciones']),
                'fecha' => $d['fecha'] ?? null,
            ], $u);
        });
    }

    /** Cuenta contable «Retiros de socios» (patrimonio, 3.3.01 o el siguiente libre): se crea la primera vez. */
    private static function cuentaRetiros(): int
    {
        $id = CuentaContable::query()->where('clave', self::CLAVE_RETIROS)->value('id');
        if ($id !== null) {
            return (int) $id;
        }
        $n = 1;
        while (CuentaContable::query()->where('codigo', sprintf('3.3.%02d', $n))->exists()) {
            $n++;
        }

        return CuentaContable::query()->create(['codigo' => sprintf('3.3.%02d', $n), 'nombre' => 'Retiros de socios', 'tipo' => 'patrimonio',
            'imputable' => true, 'activa' => true, 'sistema' => true, 'clave' => self::CLAVE_RETIROS])->id;
    }
}
