<?php

namespace App\Support\Finanzas;

use App\Models\Asiento;
use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Asiento de apertura (plan maestro económico, hito H: puesta en marcha contable).
 *
 * Carga los saldos con los que arranca la contabilidad, UNA sola vez y en la fecha de inicio. Todos
 * los importes los ingresa una persona (con respaldo en extractos, inventario o lo que indique el
 * contador): el sistema no inventa ni calcula ningún saldo. El dinero se carga por cuenta
 * financiera (queda también en el libro de caja, para que ambos coincidan); el resto, por cuenta
 * contable. El asiento tiene que cuadrar solo, sin diferencia automática. Es inmutable.
 */
final class Apertura
{
    public const ORIGEN = 'apertura';

    public static function existente(): ?Asiento
    {
        return Asiento::query()->where('origen_clave', self::ORIGEN)->first();
    }

    /**
     * @param  list<array{cuenta_financiera_id: int|string, importe: string}>  $dinero  saldos de cuentas financieras (≥ 0)
     * @param  list<array{cuenta_id: int|string, debe?: ?string, haber?: ?string, detalle?: ?string}>  $otras
     */
    public static function registrar(array $dinero, array $otras, ?string $observaciones, User $u): Asiento
    {
        $inicio = Contabilidad::fechaInicio();
        if ($inicio === null) {
            throw ValidationException::withMessages(['lineas' => 'Primero hay que fijar la fecha de inicio de la contabilidad.']);
        }
        $lineas = [];
        $movimientos = [];
        foreach ($dinero as $i => $d) {
            $importe = Dinero::normalizar((string) ($d['importe'] ?? '0'));
            if (! Dinero::esPositivo($importe)) {
                continue;
            }
            if (! Etapa1Tesoreria::migrada()) {
                throw ValidationException::withMessages(['dinero' => 'Esta base todavía no tiene la tesorería preparada.']);
            }
            $cuenta = CuentaFinanciera::query()->where('activa', true)->find((int) ($d['cuenta_financiera_id'] ?? 0));
            if ($cuenta === null) {
                throw ValidationException::withMessages(["dinero.{$i}" => 'Elegí una cuenta financiera activa.']);
            }
            if (Cuentas::enDivisa($cuenta)) {
                throw ValidationException::withMessages(["dinero.{$i}" => "«{$cuenta->nombre}» es en {$cuenta->moneda}: su saldo inicial se carga como un ingreso en esa divisa."]);
            }
            $lineas[] = [$cuenta->cuenta_contable_id, $importe, '0', "Saldo inicial: {$cuenta->nombre}"];
            $movimientos[] = [$cuenta, $importe];
        }
        foreach ($otras as $i => $l) {
            $cuenta = CuentaContable::query()->where('imputable', true)->where('activa', true)->find((int) ($l['cuenta_id'] ?? 0));
            if ($cuenta === null) {
                throw ValidationException::withMessages(["otras.{$i}" => 'Elegí una cuenta contable imputable y activa.']);
            }
            if (str_starts_with($cuenta->codigo, '1.1')) {
                throw ValidationException::withMessages(["otras.{$i}" => 'El dinero en caja y bancos se carga por cuenta financiera, no por cuenta contable.']);
            }
            $lineas[] = [$cuenta->id, Dinero::normalizar((string) ($l['debe'] ?? '0')), Dinero::normalizar((string) ($l['haber'] ?? '0')), $l['detalle'] ?? 'Saldo inicial'];
        }
        $debe = $haber = '0.00';
        foreach ($lineas as $l) {
            $debe = Dinero::sumar($debe, $l[1]);
            $haber = Dinero::sumar($haber, $l[2]);
        }
        if (Dinero::comparar($debe, $haber) !== 0) {
            throw ValidationException::withMessages(['lineas' => 'El asiento no cuadra: debe '.Dinero::formatear($debe).' y haber '.Dinero::formatear($haber).'. Completá las cuentas de patrimonio o pasivo que correspondan.']);
        }

        return DB::transaction(function () use ($lineas, $movimientos, $inicio, $observaciones, $u) {
            // Bloqueo: dos pedidos a la vez no pueden crear dos aperturas.
            DB::table('contabilidad_inicio')->lockForUpdate()->get();
            if (self::existente() !== null) {
                throw ValidationException::withMessages(['lineas' => 'La contabilidad ya tiene su asiento de apertura: no se modifica ni se repite.']);
            }
            foreach ($movimientos as [$cuenta, $importe]) {
                Caja::registrar(['tipo' => 'apertura', 'importe' => $importe, 'medio' => $cuenta->medio, 'cuenta_financiera_id' => $cuenta->id,
                    'concepto' => "Saldo inicial: {$cuenta->nombre}", 'observaciones' => $observaciones, 'fecha' => $inicio.' 00:00:00'], $u);
            }
            $a = Contabilidad::registrar($lineas, $inicio, 'Asiento de apertura'.($observaciones ? ": {$observaciones}" : ''), 'apertura', $u, self::ORIGEN);
            RegistroActividad::registrar('sistema', 'contabilidad_apertura', 'advertencia', "Asiento de apertura registrado al {$inicio} por ".Dinero::formatear($a->getRawOriginal('total')), ['usuario' => $u, 'solo_admin' => true]);

            return $a;
        });
    }
}
