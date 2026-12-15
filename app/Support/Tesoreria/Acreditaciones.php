<?php

namespace App\Support\Tesoreria;

use App\Models\Acreditacion;
use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Finanzas\Caja;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Acreditación diferida entre cuentas (plan maestro económico, etapa 1): por ejemplo, lo cobrado con
 * tarjeta («a acreditar») que el procesador acredita en el banco, menos su comisión y retenciones.
 *
 * Sale el bruto de la cuenta de origen y entra el neto en la de destino (dos filas del libro de caja
 * con la misma operación). La comisión y las retenciones se CARGAN A MANO, cada una con la cuenta
 * contable que se elija: no hay porcentajes ni cuentas por defecto (es un criterio del contador).
 * Contabilidad de gestión. Se corrige anulándola (se revierten las dos filas y el asiento).
 */
final class Acreditaciones
{
    /**
     * @param  array{cuenta_origen_id: int, cuenta_destino_id: int, bruto: string, comision?: ?string, retenciones?: ?string,
     *     cuenta_comision_id?: ?int, cuenta_retencion_id?: ?int, fecha?: mixed, observaciones?: ?string}  $d
     */
    public static function registrar(array $d, User $u): Acreditacion
    {
        if (! Etapa1Tesoreria::migrada()) {
            throw ValidationException::withMessages(['cuenta_origen_id' => 'Esta base todavía no tiene la tesorería preparada.']);
        }
        $bruto = Dinero::normalizar((string) ($d['bruto'] ?? '0'));
        $comision = Dinero::normalizar((string) ($d['comision'] ?? '0'));
        $retenciones = Dinero::normalizar((string) ($d['retenciones'] ?? '0'));
        if (! Dinero::esPositivo($bruto)) {
            throw ValidationException::withMessages(['bruto' => 'El importe acreditado tiene que ser mayor que cero.']);
        }
        if (Dinero::comparar($comision, '0') < 0 || Dinero::comparar($retenciones, '0') < 0) {
            throw ValidationException::withMessages(['comision' => 'La comisión y las retenciones no pueden ser negativas.']);
        }
        $neto = Dinero::restar($bruto, Dinero::sumar($comision, $retenciones));
        if (! Dinero::esPositivo($neto)) {
            throw ValidationException::withMessages(['comision' => 'La comisión y las retenciones no pueden igualar o superar el importe acreditado.']);
        }
        $origenId = (int) ($d['cuenta_origen_id'] ?? 0);
        $destinoId = (int) ($d['cuenta_destino_id'] ?? 0);
        if ($origenId === $destinoId) {
            throw ValidationException::withMessages(['cuenta_destino_id' => 'Elegí una cuenta de destino distinta de la de origen.']);
        }
        $cuentas = CuentaFinanciera::query()->where('activa', true)->whereIn('id', [$origenId, $destinoId])->get()->keyBy('id');
        if ($cuentas->count() !== 2) {
            throw ValidationException::withMessages(['cuenta_origen_id' => 'Elegí cuentas financieras activas.']);
        }
        if ($cuentas->contains(fn (CuentaFinanciera $c) => Cuentas::enDivisa($c))) {
            throw ValidationException::withMessages(['cuenta_origen_id' => 'Las acreditaciones son entre cuentas en pesos: para una cuenta en divisa usá una transferencia.']);
        }
        $cuentaComision = self::cuentaContable($d['cuenta_comision_id'] ?? null, $comision, 'cuenta_comision_id', 'la comisión');
        $cuentaRetencion = self::cuentaContable($d['cuenta_retencion_id'] ?? null, $retenciones, 'cuenta_retencion_id', 'las retenciones');
        $origen = $cuentas[$origenId];
        $destino = $cuentas[$destinoId];

        return DB::transaction(function () use ($d, $u, $bruto, $comision, $retenciones, $neto, $origen, $destino, $cuentaComision, $cuentaRetencion) {
            $operacion = Caja::nuevaOperacion();
            $fecha = CuentaCorriente::fecha($d['fecha'] ?? null);
            $concepto = "Acreditación de {$origen->nombre} a {$destino->nombre}";
            Caja::registrar(['tipo' => 'acreditacion', 'sentido' => -1, 'importe' => $bruto, 'medio' => $origen->medio, 'concepto' => $concepto,
                'observaciones' => $d['observaciones'] ?? null, 'operacion' => $operacion, 'fecha' => $fecha, 'cuenta_financiera_id' => $origen->id], $u);
            Caja::registrar(['tipo' => 'acreditacion', 'sentido' => 1, 'importe' => $neto, 'medio' => $destino->medio, 'concepto' => $concepto,
                'observaciones' => $d['observaciones'] ?? null, 'operacion' => $operacion, 'fecha' => $fecha, 'cuenta_financiera_id' => $destino->id], $u);

            return Acreditacion::create([
                'operacion' => $operacion, 'fecha' => $fecha, 'cuenta_origen_id' => $origen->id, 'cuenta_destino_id' => $destino->id,
                'bruto' => $bruto, 'comision' => $comision, 'retenciones' => $retenciones, 'neto' => $neto,
                'cuenta_comision_id' => $cuentaComision, 'cuenta_retencion_id' => $cuentaRetencion,
                'observaciones' => $d['observaciones'] ?? null, 'user_id' => $u->id,
            ]);
        });
    }

    /** La cuenta contable de un cargo es obligatoria si el cargo es mayor que cero; imputable, activa y que no sea de dinero. */
    private static function cuentaContable(mixed $id, string $importe, string $campo, string $texto): ?int
    {
        if (! Dinero::esPositivo($importe)) {
            return null;
        }
        $cuenta = $id === null || $id === '' ? null : CuentaContable::query()->where('imputable', true)->where('activa', true)->find((int) $id);
        if ($cuenta === null) {
            throw ValidationException::withMessages([$campo => "Elegí la cuenta contable de {$texto} (la define el contador)."]);
        }
        if (str_starts_with($cuenta->codigo, '1.1')) {
            throw ValidationException::withMessages([$campo => 'Elegí una cuenta que no sea de caja o bancos.']);
        }

        return $cuenta->id;
    }
}
