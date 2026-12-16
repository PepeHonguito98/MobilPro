<?php

namespace App\Support\Finanzas;

use App\Models\User;
use App\Support\Clientes\Dinero;
use App\Support\Demo\BarreraReal;
use App\Support\Demo\Entorno;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cuentas marcadas para los gráficos de Cuentas, Balances e Informes. Se guardan las ocultas en
 * users.preferencias['cuentas_ocultas'][entorno] (la demo tiene otras cuentas); las cuentas nuevas aparecen marcadas.
 * El id 0 es «Sin cuenta asignada»: los movimientos anteriores a las cuentas financieras.
 */
final class SeleccionCuentas
{
    public const SIN_CUENTA = 0;

    /** @return list<int> */
    public static function ocultas(?User $usuario): array
    {
        $ids = $usuario?->preferencias['cuentas_ocultas'][Entorno::actual()] ?? [];

        return array_values(array_unique(array_map('intval', is_array($ids) ? $ids : [])));
    }

    /** @param list<int> $ocultas */
    public static function guardar(User $usuario, array $ocultas): void
    {
        $preferencias = $usuario->preferencias ?? [];
        $preferencias['cuentas_ocultas'][Entorno::actual()] = array_values(array_unique(array_map('intval', $ocultas)));
        // forceFill: "preferencias" no es asignable en masa desde formularios de perfil.
        // salvo: es una preferencia personal, que vive en la base real también al trabajar en DEMO.
        BarreraReal::salvo(fn () => $usuario->forceFill(['preferencias' => $preferencias])->save());
    }

    /** Ids que se pueden ocultar (las cuentas existentes y «Sin cuenta asignada»). @return list<int> */
    public static function validas(): array
    {
        return Etapa1Tesoreria::migrada() ? [self::SIN_CUENTA, ...DB::table('cuentas_financieras')->pluck('id')->map(fn ($id) => (int) $id)->all()] : [];
    }

    /**
     * Cuentas para el selector, con color, saldo y si está marcada. «Sin cuenta asignada» solo si tiene movimientos.
     * `saldo` va en pesos: el de una cuenta en divisa se convierte al valor actual de Divisas (`valor`; null si la divisa no
     * tiene ninguno, y entonces no suma) y `saldo_moneda` conserva la cantidad en su moneda.
     *
     * @return list<array{id: int, nombre: string, color: string, saldo: string, activa: bool, marcada: bool, moneda: string, saldo_moneda: string, valor: ?string}>
     */
    public static function opciones(?User $usuario): array
    {
        if (! Etapa1Tesoreria::migrada()) {
            return [];
        }
        $ocultas = self::ocultas($usuario);
        $valores = Divisas::valores();
        $opciones = collect(Cuentas::listar())
            ->filter(fn ($c) => $c['activa'] || Dinero::comparar($c['saldo'], '0') !== 0)
            ->map(function (array $c) use ($ocultas, $valores) {
                $valor = $c['moneda'] === Divisas::PRINCIPAL ? null : ($valores[$c['moneda']] ?? null);

                return ['id' => $c['id'], 'nombre' => $c['nombre'], 'color' => $c['color'],
                    'saldo' => $c['moneda'] === Divisas::PRINCIPAL ? $c['saldo'] : Dinero::multiplicar($c['saldo'], $valor ?? '0'),
                    'activa' => $c['activa'], 'marcada' => ! in_array($c['id'], $ocultas, true),
                    'moneda' => $c['moneda'], 'saldo_moneda' => $c['saldo'], 'valor' => $valor];
            })
            ->values()->all();
        if (DB::table('caja_movimientos')->whereNull('cuenta_financiera_id')->exists()) {
            $saldo = DB::table('caja_movimientos')->whereNull('cuenta_financiera_id')->selectRaw('SUM(importe * sentido) AS s')->value('s');
            $saldo = Dinero::normalizar((string) ($saldo ?? '0'));
            $opciones[] = ['id' => self::SIN_CUENTA, 'nombre' => 'Sin cuenta asignada', 'color' => Cuentas::COLOR_SIN_CUENTA,
                'saldo' => $saldo, 'activa' => true, 'marcada' => ! in_array(self::SIN_CUENTA, $ocultas, true),
                'moneda' => Divisas::PRINCIPAL, 'saldo_moneda' => $saldo, 'valor' => null];
        }

        return $opciones;
    }

    /**
     * Filtro para las consultas de caja_movimientos: null = todas las cuentas.
     *
     * @return array{ids: list<int>, sin_cuenta: bool}|null
     */
    public static function filtro(?User $usuario): ?array
    {
        $ocultas = self::ocultas($usuario);
        if ($ocultas === [] || ! Etapa1Tesoreria::migrada()) {
            return null;
        }
        $ids = DB::table('cuentas_financieras')->whereNotIn('id', $ocultas)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return ['ids' => $ids, 'sin_cuenta' => ! in_array(self::SIN_CUENTA, $ocultas, true)];
    }

    /** Restringe una consulta de caja_movimientos a las cuentas marcadas. @param array{ids: list<int>, sin_cuenta: bool}|null $filtro */
    public static function aplicar(Builder $q, ?array $filtro, string $columna = 'cuenta_financiera_id'): Builder
    {
        if ($filtro === null) {
            return $q;
        }

        return $q->where(fn ($w) => $w->whereIn($columna, $filtro['ids'] === [] ? [-1] : $filtro['ids'])
            ->when($filtro['sin_cuenta'], fn ($o) => $o->orWhereNull($columna)));
    }
}
