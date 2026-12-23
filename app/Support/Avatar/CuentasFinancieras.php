<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\CajaMovimiento;
use App\Models\CuentaContable;
use App\Models\CuentaFinanciera;
use App\Models\MedioPago;
use App\Support\Clientes\Dinero;
use App\Support\Demo\Entorno;
use App\Support\Esquema\CuentaPorCategoria;
use App\Support\Esquema\PersonalHoras;
use App\Support\Finanzas\Caja;
use App\Support\Finanzas\Contabilidad;
use App\Support\Finanzas\Transferencias;
use App\Support\Tesoreria\CuentaDesconocida;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * MODO AVATAR sobre las cuentas financieras (Finanzas → Cuentas).
 *
 * - Eliminar: cualquier cuenta. Si tiene uso, todo lo suyo pasa antes a otra cuenta del mismo medio (o queda
 *   «sin asignar»); después se borra junto con su cuenta contable.
 * - Cambiar tipo y medio: también solo sin uso, para corregir una cuenta mal creada.
 * - Desactivar con saldo: sin el bloqueo de saldo cero; el saldo sigue en los balances.
 * - Mover un cobro o una devolución de cliente: revierte el movimiento de caja y registra uno igual en otra
 *   cuenta del mismo medio.
 *   No borra nada y no toca la cuenta corriente del cliente.
 *
 * Cada paso queda en el historial de intervenciones con su motivo.
 */
final class CuentasFinancieras
{
    public const MODULO = 'cuenta';

    /** Por qué una cuenta no se puede eliminar (ni cambiar de tipo o medio), o null si nunca se usó. */
    public static function enUso(CuentaFinanciera $c): ?string
    {
        $id = $c->id;

        return match (true) {
            DB::table('caja_movimientos')->where('cuenta_financiera_id', $id)->exists() => 'Tiene movimientos de caja.',
            DB::table('acreditaciones')->where('cuenta_origen_id', $id)->orWhere('cuenta_destino_id', $id)->exists() => 'Tiene acreditaciones.',
            DB::table('extractos')->where('cuenta_financiera_id', $id)->exists() => 'Tiene extractos bancarios importados.',
            DB::table('extracto_lineas')->where('cuenta_financiera_id', $id)->exists() => 'Tiene líneas de extracto.',
            DB::table('cierres_caja')->where('cuenta_financiera_id', $id)->exists() => 'Tiene cierres de caja.',
            DB::table('asiento_lineas')->where('cuenta_id', $c->cuenta_contable_id)->exists() => 'Su cuenta contable tiene asientos.',
            DB::table('gasto_categorias')->where('cuenta_id', $c->cuenta_contable_id)->exists() => 'Su cuenta contable está asignada a una categoría de gastos.',
            default => null,
        };
    }

    /**
     * Elimina una cuenta y su cuenta contable. Si tiene uso, antes pasa todo lo suyo a la cuenta destino (del mismo
     * medio) o, sin destino, deja sus movimientos de caja «sin asignar» y sus asientos en la cuenta contable del medio.
     * Los importes no cambian: la caja, los saldos por medio y la contabilidad siguen cuadrando.
     *
     * @return array<string, int> cantidad de registros pasados, por tipo
     */
    public static function eliminar(CuentaFinanciera $cuenta, ?int $destinoId, Intervencion $i): array
    {
        if (CuentaDesconocida::es($cuenta)) {
            throw ValidationException::withMessages(['cuenta' => '«'.CuentaDesconocida::NOMBRE.'» es una cuenta del sistema: no se elimina.']);
        }

        return DB::transaction(function () use ($cuenta, $destinoId, $i) {
            $c = CuentaFinanciera::query()->lockForUpdate()->findOrFail($cuenta->id);
            $destino = null;
            if ($destinoId !== null) {
                $destino = CuentaFinanciera::query()->lockForUpdate()->find($destinoId);
                if ($destino === null || $destino->id === $c->id || $destino->medio !== $c->medio) {
                    throw ValidationException::withMessages(['destino_id' => 'Elegí otra cuenta que opere con '.MedioPago::nombre($c->medio).'.']);
                }
                if (Cuentas::monedaDe($destino) !== Cuentas::monedaDe($c)) {
                    throw ValidationException::withMessages(['destino_id' => 'Elegí una cuenta de la misma moneda ('.Cuentas::monedaDe($c).').']);
                }
            }
            $pasados = $destino !== null ? self::pasarA($c, $destino) : self::dejarSinAsignar($c);
            $anterior = ['texto' => "{$c->nombre} (".(Cuentas::TIPOS[$c->tipo]['texto'] ?? $c->tipo).', '.MedioPago::nombre($c->medio).', saldo '.Dinero::formatear(Cuentas::saldo($c->id)).')'];
            DB::table('medio_cuenta')->where('cuenta_financiera_id', $c->id)->delete();
            if (CuentaPorCategoria::migrada()) {
                DB::table('categoria_cuenta')->where('cuenta_financiera_id', $c->id)->delete();
            }
            // El modelo prohíbe borrar cuentas (se desactivan): excepción del MODO AVATAR. Las FK restrictivas siguen
            // como red: si algo quedó apuntando a la cuenta, no se borra nada.
            try {
                DB::table('cuentas_financieras')->where('id', $c->id)->delete();
                DB::table('cuentas_contables')->where('id', $c->cuenta_contable_id)->delete();
            } catch (QueryException) {
                throw ValidationException::withMessages(['cuenta' => "«{$c->nombre}» todavía tiene registros que la usan: no se eliminó nada."]);
            }
            $resumen = collect($pasados)->filter()->map(fn (int $n, string $que) => "{$n} {$que}")->implode(', ');
            $hacia = $destino !== null ? "pasado a «{$destino->nombre}»" : 'sin asignar';
            self::registrar($c, 'cuenta_eliminar', $anterior, ['texto' => 'Eliminada'.($resumen !== '' ? " ({$resumen}: {$hacia})" : '')], $i);

            return $pasados;
        });
    }

    /** @return array<string, int> */
    private static function pasarA(CuentaFinanciera $c, CuentaFinanciera $destino): array
    {
        // Una acreditación entre las dos cuentas quedaría de la cuenta a sí misma.
        if (DB::table('acreditaciones')->where(fn ($q) => $q->where('cuenta_origen_id', $c->id)->where('cuenta_destino_id', $destino->id))
            ->orWhere(fn ($q) => $q->where('cuenta_origen_id', $destino->id)->where('cuenta_destino_id', $c->id))->exists()) {
            throw ValidationException::withMessages(['destino_id' => "Hay acreditaciones entre «{$c->nombre}» y «{$destino->nombre}»: elegí otra cuenta destino."]);
        }
        // Un mismo extracto importado en las dos cuentas no puede quedar repetido en el destino.
        if (DB::table('extractos as a')->join('extractos as b', 'a.sha256', '=', 'b.sha256')->where('a.cuenta_financiera_id', $c->id)->where('b.cuenta_financiera_id', $destino->id)->exists()
            || DB::table('extracto_lineas as a')->join('extracto_lineas as b', 'a.huella', '=', 'b.huella')->where('a.cuenta_financiera_id', $c->id)->where('b.cuenta_financiera_id', $destino->id)->exists()) {
            throw ValidationException::withMessages(['destino_id' => "«{$destino->nombre}» ya tiene alguno de los mismos extractos: elegí otra cuenta destino."]);
        }

        // Lo mismo con la plata apartada para módulos: deshacerla sería una transferencia de la cuenta a sí misma.
        $apartados = PersonalHoras::migrada();
        if ($apartados && DB::table('modulo_apartados')->whereIn('cuenta_origen_id', [$c->id, $destino->id])->whereIn('cuenta_destino_id', [$c->id, $destino->id])->exists()) {
            throw ValidationException::withMessages(['destino_id' => "Se apartó plata de módulos entre «{$c->nombre}» y «{$destino->nombre}»: elegí otra cuenta destino."]);
        }

        return ($apartados ? [
            'apartados de módulos (origen)' => DB::table('modulo_apartados')->where('cuenta_origen_id', $c->id)->update(['cuenta_origen_id' => $destino->id]),
            'apartados de módulos (destino)' => DB::table('modulo_apartados')->where('cuenta_destino_id', $c->id)->update(['cuenta_destino_id' => $destino->id]),
        ] : []) + [
            'movimientos de caja' => DB::table('caja_movimientos')->where('cuenta_financiera_id', $c->id)->update(['cuenta_financiera_id' => $destino->id]),
            'acreditaciones (origen)' => DB::table('acreditaciones')->where('cuenta_origen_id', $c->id)->update(['cuenta_origen_id' => $destino->id]),
            'acreditaciones (destino)' => DB::table('acreditaciones')->where('cuenta_destino_id', $c->id)->update(['cuenta_destino_id' => $destino->id]),
            'extractos' => DB::table('extractos')->where('cuenta_financiera_id', $c->id)->update(['cuenta_financiera_id' => $destino->id]),
            'líneas de extracto' => DB::table('extracto_lineas')->where('cuenta_financiera_id', $c->id)->update(['cuenta_financiera_id' => $destino->id]),
            'cierres de caja' => DB::table('cierres_caja')->where('cuenta_financiera_id', $c->id)->update(['cuenta_financiera_id' => $destino->id]),
        ] + self::pasarContable($c->cuenta_contable_id, $destino->cuenta_contable_id);
    }

    /**
     * Sin destino: los movimientos de caja quedan sin cuenta (siguen en la caja por su medio) y los asientos pasan a la
     * cuenta contable del medio, donde ya van los movimientos sin asignar. Acreditaciones, extractos y cierres son
     * siempre de una cuenta: con alguno de ellos hay que elegir destino.
     *
     * @return array<string, int>
     */
    private static function dejarSinAsignar(CuentaFinanciera $c): array
    {
        $propios = DB::table('acreditaciones')->where('cuenta_origen_id', $c->id)->orWhere('cuenta_destino_id', $c->id)->exists()
            || DB::table('extractos')->where('cuenta_financiera_id', $c->id)->exists()
            || DB::table('extracto_lineas')->where('cuenta_financiera_id', $c->id)->exists()
            || DB::table('cierres_caja')->where('cuenta_financiera_id', $c->id)->exists()
            || (PersonalHoras::migrada() && DB::table('modulo_apartados')->where('cuenta_origen_id', $c->id)->orWhere('cuenta_destino_id', $c->id)->exists());
        if ($propios) {
            throw ValidationException::withMessages(['destino_id' => "«{$c->nombre}» tiene acreditaciones, extractos, cierres de caja o plata apartada para módulos: elegí a qué cuenta pasarlos."]);
        }

        return ['movimientos de caja' => DB::table('caja_movimientos')->where('cuenta_financiera_id', $c->id)->update(['cuenta_financiera_id' => null])]
            + self::pasarContable($c->cuenta_contable_id, Contabilidad::cuentaMedio($c->medio));
    }

    /** @return array<string, int> */
    private static function pasarContable(int $desde, int $hacia): array
    {
        return [
            'líneas de asiento' => DB::table('asiento_lineas')->where('cuenta_id', $desde)->update(['cuenta_id' => $hacia]),
            'categorías de gasto' => DB::table('gasto_categorias')->where('cuenta_id', $desde)->update(['cuenta_id' => $hacia]),
            'contrapartidas de socios' => DB::table('movimientos_socios')->where('cuenta_contrapartida_id', $desde)->update(['cuenta_contrapartida_id' => $hacia]),
        ];
    }

    /** Cambia el tipo y el medio de una cuenta sin uso. */
    public static function cambiarTipo(CuentaFinanciera $cuenta, string $tipo, string $medio, Intervencion $i): void
    {
        if (CuentaDesconocida::es($cuenta)) {
            throw ValidationException::withMessages(['tipo' => '«'.CuentaDesconocida::NOMBRE.'» es una cuenta del sistema: su tipo no cambia.']);
        }
        validator(['tipo' => $tipo, 'medio' => $medio], [
            'tipo' => ['required', Rule::in(array_keys(Cuentas::TIPOS))],
            'medio' => ['required', Rule::in(MedioPago::claves())],
        ], ['tipo.in' => 'Elegí un tipo de cuenta válido.', 'medio.in' => 'Elegí un medio de pago válido.'])->validate();

        DB::transaction(function () use ($cuenta, $tipo, $medio, $i) {
            $c = CuentaFinanciera::query()->lockForUpdate()->findOrFail($cuenta->id);
            // Con uso, solo el tipo: sus movimientos quedaron registrados con su medio.
            if ($c->medio !== $medio && ($uso = self::enUso($c))) {
                throw ValidationException::withMessages(['medio' => "No se puede cambiar el medio de «{$c->nombre}»: {$uso} Sus movimientos quedaron con ese medio; para operar con otro, creá una cuenta nueva o eliminá esta pasando lo suyo a otra."]);
            }
            if ($c->tipo === $tipo && $c->medio === $medio) {
                throw ValidationException::withMessages(['tipo' => 'La cuenta ya tiene ese tipo y ese medio.']);
            }
            $texto = fn (string $t, string $m) => (Cuentas::TIPOS[$t]['texto'] ?? $t).' · '.MedioPago::nombre($m);
            $anterior = ['texto' => $texto($c->tipo, $c->medio)];
            if ($c->medio !== $medio) {
                // Deja de operar con el medio anterior: ya no puede ser su cuenta por defecto.
                DB::table('medio_cuenta')->where('cuenta_financiera_id', $c->id)->delete();
                if (CuentaPorCategoria::migrada()) {
                    DB::table('categoria_cuenta')->where('cuenta_financiera_id', $c->id)->delete();
                }
            }
            $c->update(['tipo' => $tipo, 'medio' => $medio]);
            self::registrar($c, 'cuenta_tipo', $anterior, ['texto' => $texto($tipo, $medio)], $i);
        });
    }

    /** Desactiva una cuenta aunque tenga saldo. */
    public static function desactivar(CuentaFinanciera $cuenta, Intervencion $i): void
    {
        DB::transaction(function () use ($cuenta, $i) {
            $c = CuentaFinanciera::query()->lockForUpdate()->findOrFail($cuenta->id);
            if (! $c->activa) {
                throw ValidationException::withMessages(['cuenta' => 'La cuenta ya está desactivada.']);
            }
            $saldo = Cuentas::saldo($c->id);
            $c->update(['activa' => false]);
            CuentaContable::query()->whereKey($c->cuenta_contable_id)->update(['activa' => false]);
            self::registrar($c, 'cuenta_desactivar', ['texto' => 'Activa con saldo '.Dinero::formatear($saldo)], ['texto' => 'Desactivada'], $i);
        });
    }

    /** Por qué un movimiento no se puede mover a otra cuenta, o null. */
    public static function bloqueoMover(CajaMovimiento $m): ?string
    {
        return match (true) {
            $m->tipo === 'reversion' => 'Una reversión no se mueve.',
            $m->medio === null => 'El movimiento no tiene medio de pago.',
            ! in_array($m->tipo, [...Caja::COBROS, ...Caja::DEVOLUCIONES], true) => 'Solo se cambian de cuenta los cobros y las devoluciones de clientes.',
            $m->reversion()->exists() => 'El movimiento está anulado.',
            DB::table('extracto_lineas')->where('caja_movimiento_id', $m->id)->exists() => 'Está conciliado con un extracto: deshacé la conciliación antes.',
            default => null,
        };
    }

    /** Mueve un movimiento vigente a otra cuenta del mismo medio: lo revierte y registra uno igual. */
    public static function moverMovimiento(CajaMovimiento $movimiento, int $cuentaId, Intervencion $i): CajaMovimiento
    {
        return DB::transaction(function () use ($movimiento, $cuentaId, $i) {
            $m = CajaMovimiento::query()->lockForUpdate()->findOrFail($movimiento->id);
            if ($bloqueo = self::bloqueoMover($m)) {
                throw ValidationException::withMessages(['cuenta_financiera_id' => $bloqueo]);
            }
            $actual = $m->getAttributes()['cuenta_financiera_id'] ?? null;
            if ($actual !== null && (int) $actual === $cuentaId) {
                throw ValidationException::withMessages(['cuenta_financiera_id' => 'El movimiento ya está en esa cuenta.']);
            }
            $destino = CuentaFinanciera::query()->find($cuentaId);
            if ($destino === null || ! $destino->activa || $destino->medio !== $m->medio) {
                throw ValidationException::withMessages(['cuenta_financiera_id' => 'Elegí una cuenta activa que opere con '.MedioPago::nombre($m->medio).'.']);
            }
            if (Cuentas::enDivisa($destino) || ($m->getAttributes()['moneda'] ?? null) !== null) {
                throw ValidationException::withMessages(['cuenta_financiera_id' => 'Los movimientos en divisa no se pasan de cuenta: elegí una cuenta en pesos.']);
            }
            $nombres = CuentaFinanciera::query()->whereIn('id', array_filter([$actual, $cuentaId]))->pluck('nombre', 'id');
            $motivo = "MODO AVATAR: cambio de cuenta. {$i->motivo}";
            // La reversión y el nuevo van con la fecha de hoy: un día cerrado no se toca y el total por medio no cambia.
            Caja::revertir($m, $motivo, $i->usuario);
            $nuevo = Caja::registrar([
                'tipo' => $m->tipo, 'sentido' => $m->sentido, 'importe' => Dinero::normalizar($m->getRawOriginal('importe')), 'medio' => $m->medio,
                'concepto' => $m->concepto, 'observaciones' => Str::limit("Reemplaza al #{$m->id} (cambio de cuenta, MODO AVATAR). {$i->motivo}", 1000, ''),
                // Referencia: el movimiento que reemplaza (la del pago ya la usa el original; Caja::revertirDe sigue la cadena).
                'origen' => $m->origen, 'referencia' => $m, 'cliente_movimiento_id' => $m->cliente_movimiento_id,
                'operacion' => $m->operacion, 'autorizado_por' => $m->autorizado_por, 'cuenta_financiera_id' => $cuentaId,
            ], $i->usuario);
            // Si era una transferencia a confirmar, sigue pendiente en el movimiento nuevo.
            Transferencias::trasladar($m, $nuevo);
            AvatarIntervencion::create([
                'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => MovimientosCaja::MODULO,
                'modulo_id' => $m->id, 'referencia' => "Caja #{$m->id}", 'operacion' => 'caja_cuenta', 'entidad' => MovimientosCaja::MODULO, 'registro_id' => $nuevo->id,
                'campo' => Str::limit("{$m->textoTipo()}: {$m->concepto}", 190, ''),
                'anterior' => ['texto' => $actual === null ? 'Sin asignar' : ($nombres[(int) $actual] ?? "Cuenta #{$actual}")],
                'nuevo' => ['texto' => ($nombres[$cuentaId] ?? "Cuenta #{$cuentaId}")." (movimiento #{$nuevo->id})"],
                'motivo' => $i->motivo, 'recupera_id' => $i->recuperaId, 'created_at' => now(),
            ]);

            return $nuevo;
        });
    }

    /**
     * @param  array<string, mixed>|null  $anterior
     * @param  array<string, mixed>|null  $nuevo
     */
    private static function registrar(CuentaFinanciera $c, string $operacion, ?array $anterior, ?array $nuevo, Intervencion $i): void
    {
        AvatarIntervencion::create([
            'lote' => $i->lote, 'user_id' => $i->usuario->id, 'usuario' => $i->usuario->name, 'entorno' => Entorno::actual(), 'modulo' => self::MODULO,
            'modulo_id' => $c->id, 'referencia' => Str::limit("Cuenta {$c->nombre}", 30, ''), 'operacion' => $operacion, 'entidad' => self::MODULO,
            'registro_id' => $c->id, 'campo' => Str::limit($c->nombre, 190, ''), 'anterior' => $anterior, 'nuevo' => $nuevo, 'motivo' => $i->motivo,
            'recupera_id' => $i->recuperaId, 'created_at' => now(),
        ]);
    }
}
