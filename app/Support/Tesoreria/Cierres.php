<?php

namespace App\Support\Tesoreria;

use App\Models\CierreCaja;
use App\Models\CuentaFinanciera;
use App\Models\Divisa;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Divisas;
use App\Support\Finanzas\Tesoreria;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cierre (arqueo) de una cuenta financiera (plan maestro económico, etapa 1): se compara el saldo
 * que dice el sistema con lo que hay realmente. La diferencia exige motivo y, si se pide, se corrige
 * con un ajuste de caja (sobrante o faltante); nada se modifica ni se borra. El cierre es un registro
 * de control: no bloquea ni cierra períodos contables.
 */
final class Cierres
{
    public static function registrar(CuentaFinanciera $cuenta, string $contado, ?string $observaciones, bool $ajustar, User $u): CierreCaja
    {
        if (! Etapa1Tesoreria::migrada()) {
            throw ValidationException::withMessages(['saldo_contado' => 'Esta base todavía no tiene la tesorería preparada.']);
        }
        $contado = Dinero::normalizar($contado);
        if (Dinero::comparar($contado, '0') < 0) {
            throw ValidationException::withMessages(['saldo_contado' => 'Lo contado no puede ser negativo.']);
        }

        return DB::transaction(function () use ($cuenta, $contado, $observaciones, $ajustar, $u) {
            $cuenta = CuentaFinanciera::query()->lockForUpdate()->findOrFail($cuenta->id);
            if (! $cuenta->activa) {
                throw ValidationException::withMessages(['cuenta_financiera_id' => 'La cuenta está desactivada.']);
            }
            $ahora = now(CuentaCorriente::ZONA)->format('Y-m-d H:i:s');
            $sistema = Cuentas::saldo($cuenta->id, $ahora);
            $diferencia = Dinero::restar($contado, $sistema);
            $motivo = trim((string) $observaciones);
            if (Dinero::comparar($diferencia, '0') !== 0 && mb_strlen($motivo) < 5) {
                throw ValidationException::withMessages(['observaciones' => 'Hay una diferencia de '.Dinero::formatear($diferencia).': explicá el motivo.']);
            }
            $ajuste = null;
            if ($ajustar && Dinero::comparar($diferencia, '0') !== 0) {
                $positivo = Dinero::esPositivo($diferencia);
                $cantidad = $positivo ? $diferencia : Dinero::negar($diferencia);
                // Cuenta en divisa: lo contado y la diferencia van en la divisa; el ajuste se valúa al promedio de la cuenta
                // (o al valor cargado en Divisas si la cuenta no tenía nada).
                $divisa = Cuentas::enDivisa($cuenta) ? ['importe_moneda' => $cantidad, 'cotizacion' => self::cotizacion($cuenta)] : [];
                $ajuste = Tesoreria::ajuste(['sentido' => $positivo ? 1 : -1, 'importe' => $cantidad, 'medio' => $cuenta->medio,
                    'cuenta_financiera_id' => $cuenta->id, 'concepto' => "Cierre de caja: {$cuenta->nombre}", 'observaciones' => $motivo] + $divisa, $u);
            }

            return CierreCaja::create([
                'cuenta_financiera_id' => $cuenta->id, 'fecha' => $ahora, 'saldo_sistema' => $sistema, 'saldo_contado' => $contado, 'diferencia' => $diferencia,
                'observaciones' => $motivo !== '' ? $motivo : null, 'ajuste_movimiento_id' => $ajuste?->id, 'user_id' => $u->id,
            ]);
        });
    }

    /** Pesos por unidad para el ajuste de una cuenta en divisa: el promedio de su libro o, sin saldo, el valor cargado. */
    private static function cotizacion(CuentaFinanciera $cuenta): string
    {
        [$unidades, $pesos] = Caja::saldoDivisa($cuenta->id);
        if (Dinero::esPositivo($unidades)) {
            return Dinero::prorratear($pesos, '1', $unidades);
        }
        $divisa = Divisa::query()->where('codigo', $cuenta->moneda)->first();
        $valor = $divisa ? Divisas::valorActual($divisa) : null;
        if ($valor === null) {
            throw ValidationException::withMessages(['saldo_contado' => "Cargá el valor de {$cuenta->moneda} en Divisas para registrar el ajuste."]);
        }

        return $valor;
    }
}
