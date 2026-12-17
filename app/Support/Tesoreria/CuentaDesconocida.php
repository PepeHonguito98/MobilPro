<?php

namespace App\Support\Tesoreria;

use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\MedioPago;
use App\Models\Socio;
use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Finanzas\Caja;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cuentas del sistema para el dinero sin cuenta indicada, una por medio: «Cuenta desconocida» (transferencia) y
 * «Efectivo desconocido» (efectivo). Todo movimiento de esos medios sin cuenta elegida ni cuenta por defecto del medio
 * entra en la del sistema, que se crea la primera vez. Se reconocen por la clave de su cuenta contable: no se
 * renombran, no se desactivan ni se eliminan; se transfiere desde ellas como desde cualquier cuenta.
 *
 * Desde ellas, un Programador o un Socio registra los retiros que hizo: un retiro de socio a su nombre, con
 * contrapartida en «Retiros de socios» (patrimonio), que se crea la primera vez.
 */
final class CuentaDesconocida
{
    public const NOMBRE = 'Cuenta desconocida';

    public const TIPO = 'desconocida';

    public const CLAVE = 'caja_desconocida';

    public const CLAVE_RETIROS = 'retiros_socios';

    public const MEDIO = 'transferencia';

    /** Cuentas del sistema por medio: medio => [nombre, clave de la cuenta contable]. */
    public const SISTEMA = [
        'transferencia' => [self::NOMBRE, self::CLAVE],
        'efectivo' => ['Efectivo desconocido', 'caja_efectivo_desconocido'],
    ];

    /** Id de la cuenta del medio (null si no existe todavía o la base no tiene tesorería). Sin caché: la base activa puede cambiar. */
    public static function id(string $medio = self::MEDIO): ?int
    {
        if (! Etapa1Tesoreria::migrada() || ! isset(self::SISTEMA[$medio])) {
            return null;
        }
        $id = DB::table('cuentas_financieras as f')->join('cuentas_contables as c', 'c.id', '=', 'f.cuenta_contable_id')
            ->where('c.clave', self::SISTEMA[$medio][1])->value('f.id');

        return $id === null ? null : (int) $id;
    }

    /** Ids de las cuentas del sistema que existen. @return list<int> */
    public static function ids(): array
    {
        if (! Etapa1Tesoreria::migrada()) {
            return [];
        }

        return DB::table('cuentas_financieras as f')->join('cuentas_contables as c', 'c.id', '=', 'f.cuenta_contable_id')
            ->whereIn('c.clave', array_column(self::SISTEMA, 1))->pluck('f.id')->map(fn ($id) => (int) $id)->all();
    }

    /** ¿Es una cuenta del sistema (de cualquier medio, o la interna de lo que ponen los socios)? */
    public static function es(CuentaFinanciera|int|null $cuenta): bool
    {
        $id = $cuenta instanceof CuentaFinanciera ? $cuenta->id : $cuenta;

        return $id !== null && (in_array($id, self::ids(), true) || $id === Bolsillo::id());
    }

    /**
     * Cuenta para un movimiento sin cuenta elegida ni cuenta por defecto del medio: la del sistema de ese medio, que se
     * crea la primera vez (null para los otros medios: queda sin asignar).
     */
    public static function para(?string $medio, User $u): ?int
    {
        if ($medio === null || ! isset(self::SISTEMA[$medio]) || ! Etapa1Tesoreria::migrada()) {
            return null;
        }

        return self::id($medio) ?? self::crear($u, $medio)->id;
    }

    /** Crea la cuenta del medio (y su cuenta contable 1.1.NN con la clave del sistema) si no existe. */
    public static function crear(User $u, string $medio = self::MEDIO): CuentaFinanciera
    {
        if (($id = self::id($medio)) !== null) {
            return CuentaFinanciera::query()->findOrFail($id);
        }
        [$nombre, $clave] = self::SISTEMA[$medio] ?? throw ValidationException::withMessages(['medio' => 'Ese medio no tiene cuenta del sistema.']);

        // Si ya hay una cuenta propia con ese nombre, la del sistema se distingue (no frena el cobro que la necesita).
        if (CuentaFinanciera::query()->where('nombre', $nombre)->exists()) {
            $nombre .= ' (sistema)';
        }

        return DB::transaction(function () use ($u, $medio, $nombre, $clave) {
            $c = Cuentas::crearCuenta(['nombre' => $nombre, 'tipo' => self::TIPO, 'medio' => $medio], $u, true);
            CuentaContable::query()->whereKey($c->cuenta_contable_id)->update(['clave' => $clave, 'sistema' => true]);

            return $c;
        });
    }

    /** Lo que quedó sin cuenta asignada en el medio (movimientos anteriores a las cuentas del sistema). */
    public static function saldoSinAsignar(string $medio = self::MEDIO): string
    {
        $neto = DB::table('caja_movimientos')->where('medio', $medio)->whereNull('cuenta_financiera_id')
            ->selectRaw('COALESCE(SUM(importe * sentido), 0) AS neto')->value('neto');

        return Dinero::normalizar((string) $neto);
    }

    /**
     * Saldo sin asignar de cada medio con cuenta del sistema, solo los distintos de cero (para el aviso de Cuentas).
     *
     * @return list<array{medio: string, texto: string, cuenta: string, saldo: string, movimientos: int}>
     */
    public static function sinAsignar(): array
    {
        if (! Etapa1Tesoreria::migrada()) {
            return [];
        }
        $filas = [];
        foreach (self::SISTEMA as $medio => [$nombre]) {
            $saldo = self::saldoSinAsignar($medio);
            if (Dinero::comparar($saldo, '0') !== 0) {
                $filas[] = ['medio' => $medio, 'texto' => MedioPago::nombre($medio), 'cuenta' => $nombre, 'saldo' => $saldo,
                    'movimientos' => DB::table('caja_movimientos')->where('medio', $medio)->whereNull('cuenta_financiera_id')->count()];
            }
        }

        return $filas;
    }

    /**
     * Pasa el saldo sin asignar de cada medio (o solo del indicado) a su cuenta del sistema, con una transferencia
     * entre cuentas (dos movimientos de la misma operación, con fecha de hoy). Los movimientos viejos no se tocan.
     * Repetirlo no duplica: el saldo sin asignar queda en 0.
     *
     * @return array<string, string> medio => importe pasado (con signo: negativo si faltaba dinero)
     */
    public static function traspasarSinAsignar(User $u, ?string $medio = null): array
    {
        $medios = $medio === null ? array_keys(self::SISTEMA) : [$medio];

        return DB::transaction(function () use ($u, $medios) {
            $pasado = [];
            foreach ($medios as $m) {
                $nombre = self::SISTEMA[$m][0];
                DB::table('caja_movimientos')->where('medio', $m)->whereNull('cuenta_financiera_id')->lockForUpdate()->get(['id']);
                $saldo = self::saldoSinAsignar($m);
                $pasado[$m] = $saldo;
                if (Dinero::comparar($saldo, '0') === 0) {
                    continue;
                }
                $cuenta = self::crear($u, $m);
                $entra = Dinero::comparar($saldo, '0') > 0;
                $importe = $entra ? $saldo : Dinero::restar('0', $saldo);
                $op = Caja::nuevaOperacion();
                $sin = 'sin asignar ('.MedioPago::nombre($m).')';
                $texto = $entra ? "Saldo {$sin} → {$nombre}" : "{$nombre} → saldo {$sin}";
                foreach ([[$entra ? -1 : 1, null], [$entra ? 1 : -1, $cuenta->id]] as [$sentido, $cuentaId]) {
                    Caja::registrar(['tipo' => 'transferencia', 'sentido' => $sentido, 'importe' => $importe, 'medio' => $m,
                        'concepto' => $texto, 'observaciones' => 'Saldo de movimientos sin cuenta indicada.',
                        'operacion' => $op, 'cuenta_financiera_id' => $cuentaId, 'sin_cuenta' => $cuentaId === null, 'interno' => true], $u);
                }
            }

            return $pasado;
        });
    }

    /**
     * Retiro de un Programador o Socio desde la cuenta: retiro de socio a su nombre (el socio se crea con el nombre del
     * usuario si no existe) con contrapartida en «Retiros de socios». No deja la cuenta en negativo.
     *
     * @param  array{importe: string, observaciones?: ?string, fecha?: ?string, cuenta_financiera_id?: ?int}  $d
     */
    public static function retirar(array $d, User $u): void
    {
        // La cuenta del sistema elegida; sin indicar, «Cuenta desconocida» (como antes).
        $cuentaId = isset($d['cuenta_financiera_id']) ? (int) $d['cuenta_financiera_id'] : self::id();
        if ($cuentaId === null || ! self::es($cuentaId)) {
            throw ValidationException::withMessages(['importe' => 'Elegí una cuenta del sistema que exista.']);
        }
        $nombreCuenta = (string) CuentaFinanciera::query()->whereKey($cuentaId)->value('nombre');
        $importe = Dinero::normalizar((string) $d['importe']);
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'Escribí el importe retirado.']);
        }
        if (mb_strlen(trim((string) ($d['observaciones'] ?? ''))) < 5) {
            throw ValidationException::withMessages(['observaciones' => 'Explicá el motivo del retiro (mínimo 5 caracteres).']);
        }
        DB::transaction(function () use ($d, $u, $cuentaId, $importe, $nombreCuenta) {
            CuentaFinanciera::query()->lockForUpdate()->findOrFail($cuentaId);
            $saldo = Cuentas::saldo($cuentaId);
            if (Dinero::comparar($importe, $saldo) > 0) {
                throw ValidationException::withMessages(['importe' => "«{$nombreCuenta}» tiene ".Dinero::formatear($saldo).': no se puede retirar más.']);
            }
            $socio = Socio::query()->where('nombre', $u->name)->first() ?? Socios::crear($u->name, $u);
            if (! $socio->activo) {
                $socio->update(['activo' => true]);
            }
            Socios::mover([
                'tipo' => 'retiro', 'socio_id' => $socio->id, 'cuenta_financiera_id' => $cuentaId, 'cuenta_contrapartida_id' => self::cuentaRetiros(),
                'importe' => $importe, 'concepto' => "Retiro de {$u->name} desde {$nombreCuenta}", 'observaciones' => trim((string) $d['observaciones']),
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
