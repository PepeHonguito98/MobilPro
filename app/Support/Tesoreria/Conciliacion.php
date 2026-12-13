<?php

namespace App\Support\Tesoreria;

use App\Models\CajaMovimiento;
use App\Models\CuentaFinanciera;
use App\Models\ExtractoLinea;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Conciliación bancaria (plan maestro económico, etapa 1): cada línea del extracto se asocia, SIEMPRE
 * A MANO, con un movimiento del libro de caja de la misma cuenta y el mismo importe. El sistema solo
 * sugiere candidatos. Conciliar no cambia ningún importe ni asiento: es un control. Cada conciliación
 * y cada deshacer quedan en el historial.
 */
final class Conciliacion
{
    /** Días de diferencia admitidos al sugerir. */
    public const VENTANA_DIAS = 7;

    /**
     * Movimientos vigentes de la misma cuenta, sin conciliar y del mismo importe con signo.
     *
     * @return list<array{id: int, fecha: string, tipo: string, concepto: string, importe: string, dias: int}>
     */
    public static function candidatos(ExtractoLinea $linea): array
    {
        $fecha = $linea->fecha->format('Y-m-d');
        $filas = DB::table('caja_movimientos as c')->where('c.cuenta_financiera_id', $linea->cuenta_financiera_id)->where('c.tipo', '!=', 'reversion')
            ->whereBetween('c.fecha', [$linea->fecha->copy()->subDays(self::VENTANA_DIAS)->startOfDay(), $linea->fecha->copy()->addDays(self::VENTANA_DIAS)->endOfDay()])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('extracto_lineas as l')->whereColumn('l.caja_movimiento_id', 'c.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('caja_movimientos as r')->whereColumn('r.revierte_id', 'c.id'))
            ->orderBy('c.fecha')->limit(500)->get(['c.id', 'c.fecha', 'c.tipo', 'c.concepto', 'c.importe', 'c.sentido']);
        $buscado = Dinero::normalizar((string) $linea->getRawOriginal('importe'));

        return $filas->filter(fn ($m) => Dinero::comparar(Dinero::multiplicar(Dinero::normalizar((string) $m->importe), (string) $m->sentido), $buscado) === 0)->map(fn ($m) => [
            'id' => (int) $m->id, 'fecha' => substr((string) $m->fecha, 0, 16), 'tipo' => (string) $m->tipo, 'concepto' => (string) $m->concepto,
            'importe' => Dinero::normalizar((string) $m->importe), 'dias' => abs((int) round((strtotime(substr((string) $m->fecha, 0, 10)) - strtotime($fecha)) / 86400)),
        ])->sortBy('dias')->take(8)->values()->all();
    }

    public static function conciliar(ExtractoLinea $linea, CajaMovimiento $movimiento, User $u): void
    {
        DB::transaction(function () use ($linea, $movimiento, $u) {
            $linea = ExtractoLinea::query()->lockForUpdate()->findOrFail($linea->id);
            $movimiento = CajaMovimiento::query()->lockForUpdate()->findOrFail($movimiento->id);
            if ($linea->caja_movimiento_id !== null) {
                throw ValidationException::withMessages(['movimiento' => 'La línea del extracto ya está conciliada.']);
            }
            if ($movimiento->getAttributes()['cuenta_financiera_id'] === null || (int) $movimiento->cuenta_financiera_id !== (int) $linea->cuenta_financiera_id) {
                throw ValidationException::withMessages(['movimiento' => 'El movimiento no es de la misma cuenta que el extracto.']);
            }
            if ($movimiento->tipo === 'reversion' || $movimiento->reversion()->exists()) {
                throw ValidationException::withMessages(['movimiento' => 'El movimiento está revertido: elegí uno vigente.']);
            }
            $firmado = Dinero::multiplicar(Dinero::normalizar($movimiento->getRawOriginal('importe')), (string) $movimiento->sentido);
            if (Dinero::comparar($firmado, Dinero::normalizar((string) $linea->getRawOriginal('importe'))) !== 0) {
                throw ValidationException::withMessages(['movimiento' => 'El importe del movimiento no coincide con el de la línea del extracto.']);
            }
            if (ExtractoLinea::query()->where('caja_movimiento_id', $movimiento->id)->exists()) {
                throw ValidationException::withMessages(['movimiento' => 'El movimiento ya está conciliado con otra línea.']);
            }
            $linea->forceFill(['caja_movimiento_id' => $movimiento->id, 'conciliada_at' => now(CuentaCorriente::ZONA), 'conciliada_por' => $u->id])->save();
            DB::table('conciliacion_historial')->insert(['extracto_linea_id' => $linea->id, 'caja_movimiento_id' => $movimiento->id, 'accion' => 'conciliada', 'user_id' => $u->id, 'created_at' => now()]);
        });
    }

    public static function deshacer(ExtractoLinea $linea, User $u): void
    {
        DB::transaction(function () use ($linea, $u) {
            $linea = ExtractoLinea::query()->lockForUpdate()->findOrFail($linea->id);
            if ($linea->caja_movimiento_id === null) {
                throw ValidationException::withMessages(['movimiento' => 'La línea no está conciliada.']);
            }
            $anterior = $linea->caja_movimiento_id;
            $linea->forceFill(['caja_movimiento_id' => null, 'conciliada_at' => null, 'conciliada_por' => null])->save();
            DB::table('conciliacion_historial')->insert(['extracto_linea_id' => $linea->id, 'caja_movimiento_id' => $anterior, 'accion' => 'deshecha', 'user_id' => $u->id, 'created_at' => now()]);
        });
    }

    /**
     * Situación de una cuenta: saldo del libro contra el último saldo informado por el extracto, y lo que falta conciliar.
     *
     * @return array{libro: string, extracto: ?string, extracto_fecha: ?string, diferencia: ?string, lineas_sin_conciliar: int, importe_sin_conciliar: string, movimientos_sin_conciliar: int}
     */
    public static function resumen(CuentaFinanciera $cuenta): array
    {
        $libro = Cuentas::saldo($cuenta->id);
        $ultima = ExtractoLinea::query()->where('cuenta_financiera_id', $cuenta->id)->whereNotNull('saldo')->orderByDesc('fecha')->orderByDesc('id')->first();
        $extracto = $ultima === null ? null : Dinero::normalizar((string) $ultima->getRawOriginal('saldo'));
        $sin = ExtractoLinea::query()->where('cuenta_financiera_id', $cuenta->id)->whereNull('caja_movimiento_id');
        $movs = DB::table('caja_movimientos as c')->where('c.cuenta_financiera_id', $cuenta->id)->where('c.tipo', '!=', 'reversion')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('caja_movimientos as r')->whereColumn('r.revierte_id', 'c.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('extracto_lineas as l')->whereColumn('l.caja_movimiento_id', 'c.id'))->count();

        return [
            'libro' => $libro, 'extracto' => $extracto, 'extracto_fecha' => $ultima?->fecha->format('d/m/Y'),
            'diferencia' => $extracto === null ? null : Dinero::restar($extracto, $libro),
            'lineas_sin_conciliar' => (clone $sin)->count(), 'importe_sin_conciliar' => Dinero::normalizar((string) ((clone $sin)->sum('importe') ?: '0')),
            'movimientos_sin_conciliar' => $movs,
        ];
    }
}
