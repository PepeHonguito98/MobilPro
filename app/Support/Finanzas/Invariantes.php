<?php

namespace App\Support\Finanzas;

use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Etapa1Tesoreria;
use App\Support\Tesoreria\Cuentas;
use Illuminate\Support\Facades\DB;

/**
 * Controles de integridad de la contabilidad (plan maestro económico, etapa 0). SOLO LECTURA.
 *
 * Cada control devuelve su estado: «ok», «error» u «omitida» (no se puede comparar todavía,
 * por ejemplo mientras haya operaciones sin asentar). Los libros auxiliares (caja, proveedores,
 * cuenta corriente) tienen que coincidir con su cuenta de control en el mayor; la de clientes
 * la concilia {@see Conciliacion}.
 */
final class Invariantes
{
    /** @return list<array{clave: string, titulo: string, estado: string, detalle: string, ejemplos: list<string>}> */
    public static function revisar(): array
    {
        return [self::balance(), self::reversiones(), self::caja(), self::proveedores()];
    }

    /** Todo asiento tiene al menos dos líneas, debe = haber y su total coincide con las líneas.
     *
     * @return array{clave: string, titulo: string, estado: string, detalle: string, ejemplos: list<string>}
     */
    public static function balance(): array
    {
        $malos = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')
            ->selectRaw('a.id, a.numero, a.total, SUM(l.debe) AS d, SUM(l.haber) AS h, COUNT(*) AS n')->groupBy('a.id', 'a.numero', 'a.total')->get()
            ->filter(fn ($r) => $r->n < 2 || Dinero::comparar(Dinero::normalizar((string) $r->d), Dinero::normalizar((string) $r->h)) !== 0
                || Dinero::comparar(Dinero::normalizar((string) $r->d), Dinero::normalizar((string) $r->total)) !== 0);
        $sinLineas = DB::table('asientos')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('asiento_lineas')->whereColumn('asiento_lineas.asiento_id', 'asientos.id'))
            ->orderBy('numero')->pluck('numero');
        $ejemplos = $malos->take(10)->map(fn ($r) => "N.º {$r->numero}")->merge($sinLineas->take(10)->map(fn ($n) => "N.º {$n} (sin líneas)"))->take(10)->values()->all();
        $cantidad = $malos->count() + $sinLineas->count();

        return self::resultado('balance', 'Asientos que cuadran (dos líneas o más, debe = haber, total correcto)', $cantidad === 0 ? 'ok' : 'error',
            $cantidad === 0 ? 'Todos cuadran.' : "{$cantidad} asiento(s) no cuadran.", $ejemplos);
    }

    /** Una reversión tiene su original y un asiento se revierte una sola vez.
     *
     * @return array{clave: string, titulo: string, estado: string, detalle: string, ejemplos: list<string>}
     */
    public static function reversiones(): array
    {
        $sinOriginal = DB::table('asientos as r')->whereNotNull('r.revierte_id')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('asientos as o')->whereColumn('o.id', 'r.revierte_id'))->count();
        $dobles = DB::table('asientos')->whereNotNull('revierte_id')->selectRaw('revierte_id, COUNT(*) AS n')->groupBy('revierte_id')->havingRaw('COUNT(*) > 1')->pluck('revierte_id')->all();
        $cantidad = $sinOriginal + count($dobles);

        return self::resultado('reversiones', 'Reversiones con su original y una sola vez', $cantidad === 0 ? 'ok' : 'error',
            $cantidad === 0 ? 'Sin problemas.' : "{$cantidad} problema(s) en reversiones.", array_map(fn ($id) => "asiento id {$id} revertido más de una vez", $dobles));
    }

    /** El saldo de cada cuenta de caja del mayor coincide con los saldos por medio del libro de caja.
     *
     * @return array{clave: string, titulo: string, estado: string, detalle: string, ejemplos: list<string>}
     */
    public static function caja(): array
    {
        $titulo = 'Caja: mayor contra libro de caja';
        if (($omitida = self::noComparable($titulo, 'caja', true)) !== null) {
            return $omitida;
        }
        $cuentas = collect(Contabilidad::CUENTAS_MEDIO)->values()->push('caja_otros')->unique()->mapWithKeys(fn ($clave) => [Contabilidad::cuenta($clave) => $clave]);
        // Etapa 1: también las cuentas contables de las cuentas financieras (lo asignado a ellas no va a la del medio).
        if (Etapa1Tesoreria::migrada()) {
            foreach (DB::table('cuentas_financieras')->get(['cuenta_contable_id', 'nombre']) as $cf) {
                $cuentas[(int) $cf->cuenta_contable_id] = $cf->nombre;
            }
        }
        $auxiliar = Cuentas::saldosPorCuentaContable(now(CuentaCorriente::ZONA)->addMinute()->format('Y-m-d H:i:s'), Contabilidad::fechaInicio() === null ? null : Contabilidad::fechaInicio().' 00:00:00');
        $mayor = DB::table('asiento_lineas')->whereIn('cuenta_id', $cuentas->keys())->selectRaw('cuenta_id, SUM(debe) AS d, SUM(haber) AS h')->groupBy('cuenta_id')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->cuenta_id => Dinero::restar(Dinero::normalizar((string) $r->d), Dinero::normalizar((string) $r->h))]);
        $ejemplos = [];
        foreach ($cuentas as $id => $clave) {
            $a = $auxiliar[$id] ?? '0.00';
            $m = $mayor[$id] ?? '0.00';
            if (Dinero::comparar($a, $m) !== 0) {
                $ejemplos[] = "{$clave}: libro de caja ".Dinero::formatear($a).' · mayor '.Dinero::formatear($m);
            }
        }

        return self::resultado('caja', $titulo, $ejemplos === [] ? 'ok' : 'error', $ejemplos === [] ? 'Coinciden.' : count($ejemplos).' cuenta(s) no coinciden.', $ejemplos);
    }

    /** La cuenta Proveedores del mayor coincide con la deuda calculada de los libros de proveedores.
     *
     * @return array{clave: string, titulo: string, estado: string, detalle: string, ejemplos: list<string>}
     */
    public static function proveedores(): array
    {
        $titulo = 'Proveedores: mayor contra cuentas de proveedores';
        if (($omitida = self::noComparable($titulo, 'proveedores')) !== null) {
            return $omitida;
        }
        $deuda = collect(Tesoreria::saldosProveedores())->reduce(fn ($t, $s) => Dinero::sumar($t, $s['deuda']), '0.00');
        $fila = DB::table('asiento_lineas')->where('cuenta_id', Contabilidad::cuenta('proveedores'))->selectRaw('COALESCE(SUM(debe), 0) AS d, COALESCE(SUM(haber), 0) AS h')->first();
        $mayor = Dinero::restar(Dinero::normalizar((string) $fila->h), Dinero::normalizar((string) $fila->d)); // cuenta acreedora

        return Dinero::comparar($deuda, $mayor) === 0
            ? self::resultado('proveedores', $titulo, 'ok', 'Coinciden ('.Dinero::formatear($mayor).').', [])
            : self::resultado('proveedores', $titulo, 'error', 'Cuentas de proveedores '.Dinero::formatear($deuda).' · mayor '.Dinero::formatear($mayor), []);
    }

    /**
     * Un auxiliar solo se compara con el mayor si todo está asentado y la contabilidad no
     * tiene fecha de inicio (con inicio, el mayor arranca del asiento de apertura: esa
     * comparación se activa en el hito de puesta en marcha).
     */
    /** @return array{clave: string, titulo: string, estado: string, detalle: string, ejemplos: list<string>}|null */
    private static function noComparable(string $titulo, string $clave, bool $conApertura = false): ?array
    {
        if (($pendientes = Contabilidad::pendientesDeSincronizar()) > 0) {
            return self::resultado($clave, $titulo, 'omitida', "No se compara: hay {$pendientes} operación(es) sin asentar.", []);
        }
        // Con inicio, el mayor arranca del asiento de apertura. La caja se compara desde el inicio una vez cargada la apertura;
        // el resto de los auxiliares (con historia anterior que la apertura no desglosa) sigue sin compararse.
        if (Contabilidad::fechaInicio() !== null && ! ($conApertura && Apertura::existente() !== null)) {
            return self::resultado($clave, $titulo, 'omitida', 'No se compara todavía: el mayor parte del asiento de apertura (hito de puesta en marcha).', []);
        }

        return null;
    }

    /**
     * @param  list<string>|array<int, string>  $ejemplos
     * @return array{clave: string, titulo: string, estado: string, detalle: string, ejemplos: list<string>}
     */
    private static function resultado(string $clave, string $titulo, string $estado, string $detalle, array $ejemplos): array
    {
        return ['clave' => $clave, 'titulo' => $titulo, 'estado' => $estado, 'detalle' => $detalle, 'ejemplos' => array_values($ejemplos)];
    }
}
