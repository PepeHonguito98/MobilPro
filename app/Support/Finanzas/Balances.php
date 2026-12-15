<?php

namespace App\Support\Finanzas;

use App\Models\Asiento;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\DivisasDinero;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Balances y cierres (plan maestro económico, etapa 5), contabilidad de gestión: situación
 * patrimonial a una fecha, cierre de ejercicio (asiento que salda ingresos y egresos contra
 * «Resultados acumulados») y flujo proyectado. Nada se calcula con supuestos fiscales: el flujo solo usa
 * los vencimientos y plantillas ya cargados y no estima cobranzas.
 */
final class Balances
{
    /**
     * Situación patrimonial acumulada hasta una fecha. «Resultado sin cerrar» es lo ganado o perdido
     * que todavía no se pasó a resultados acumulados con un cierre de ejercicio.
     *
     * @return array<string, mixed>
     */
    public static function situacion(string $hasta): array
    {
        $s = collect(Contabilidad::sumasYSaldos('1900-01-01', $hasta));
        $suma = fn (string $tipo) => $s->where('tipo', $tipo)->reduce(fn ($a, $f) => Dinero::sumar($a, $f['saldo']), '0.00');
        $activo = $suma('activo');
        $pasivo = $suma('pasivo');
        $patrimonio = $suma('patrimonio');
        $sinCerrar = Dinero::restar($suma('ingreso'), $suma('egreso'));
        $diferencia = Dinero::restar($activo, Dinero::sumar(Dinero::sumar($pasivo, $patrimonio), $sinCerrar));

        return [
            'hasta' => $hasta, 'activo' => $activo, 'pasivo' => $pasivo, 'patrimonio' => $patrimonio, 'resultado_sin_cerrar' => $sinCerrar,
            'diferencia' => $diferencia,
            'detalle' => ['activo' => $s->where('tipo', 'activo')->values()->all(), 'pasivo' => $s->where('tipo', 'pasivo')->values()->all(), 'patrimonio' => $s->where('tipo', 'patrimonio')->values()->all()],
        ];
    }

    public static function ultimoCierre(): ?Asiento
    {
        return Asiento::query()->where('tipo', 'cierre')->whereNull('revierte_id')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('asientos as r')->whereColumn('r.revierte_id', 'asientos.id'))
            ->orderByDesc('fecha')->first();
    }

    /**
     * Cierra el ejercicio a una fecha: asiento que lleva a cero ingresos y egresos y deja el resultado en
     * «Resultados acumulados». Desde el cierre anterior (o el inicio de la contabilidad). Solo hacia adelante.
     */
    public static function cerrarEjercicio(string $fin, User $u, ?string $observaciones = null): Asiento
    {
        $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fin) || $fin > $hoy) {
            throw ValidationException::withMessages(['fecha' => 'Elegí una fecha de cierre válida, hasta hoy.']);
        }
        Contabilidad::sincronizar($u);
        if (Contabilidad::pendientesDeSincronizar() > 0) {
            throw ValidationException::withMessages(['fecha' => 'Hay operaciones sin asentar: sincronizá la contabilidad antes de cerrar.']);
        }
        $anterior = self::ultimoCierre();
        $desde = $anterior ? CarbonImmutable::parse($anterior->fecha)->addDay()->format('Y-m-d') : (Contabilidad::fechaInicio() ?? '1900-01-01');
        if ($anterior && $fin <= CarbonImmutable::parse($anterior->fecha)->format('Y-m-d')) {
            throw ValidationException::withMessages(['fecha' => 'La fecha tiene que ser posterior al último cierre ('.CarbonImmutable::parse($anterior->fecha)->format('d/m/Y').').']);
        }
        $s = collect(Contabilidad::sumasYSaldos($desde, $fin, true))->whereIn('tipo', ['ingreso', 'egreso']);
        $lineas = [];
        $resultado = '0.00';
        foreach ($s as $f) {
            if (Dinero::comparar($f['saldo'], '0') === 0) {
                continue;
            }
            $ingreso = $f['tipo'] === 'ingreso';
            $positivo = Dinero::esPositivo($f['saldo']);
            $monto = $positivo ? $f['saldo'] : Dinero::restar('0', $f['saldo']);
            // Un ingreso (saldo acreedor) se salda con un debe; un egreso (saldo deudor), con un haber.
            $alDebe = $ingreso === $positivo;
            $lineas[] = [(int) $f['id'], $alDebe ? $monto : '0', $alDebe ? '0' : $monto, 'Cierre del ejercicio'];
            $resultado = $ingreso ? Dinero::sumar($resultado, $positivo ? $monto : Dinero::restar('0', $monto)) : Dinero::restar($resultado, $positivo ? $monto : Dinero::restar('0', $monto));
        }
        if ($lineas === []) {
            throw ValidationException::withMessages(['fecha' => 'No hay ingresos ni egresos para cerrar en ese rango.']);
        }
        $acumulados = Contabilidad::cuenta('resultados_acumulados');
        $abs = Dinero::esPositivo($resultado) ? $resultado : Dinero::restar('0', $resultado);
        if (Dinero::comparar($resultado, '0') !== 0) {
            $lineas[] = [$acumulados, Dinero::esPositivo($resultado) ? '0' : $abs, Dinero::esPositivo($resultado) ? $abs : '0', 'Resultado del ejercicio'];
        }

        return DB::transaction(function () use ($lineas, $fin, $observaciones, $u, $resultado) {
            $a = Contabilidad::registrar($lineas, $fin, 'Cierre de ejercicio al '.CarbonImmutable::parse($fin)->format('d/m/Y').($observaciones ? ": {$observaciones}" : ''), 'cierre', $u, "cierre_ejercicio:{$fin}");
            RegistroActividad::registrar('sistema', 'contabilidad_cierre_ejercicio', 'advertencia', "Cierre de ejercicio al {$fin}: resultado ".Dinero::formatear($resultado), ['usuario' => $u, 'solo_admin' => true]);

            return $a;
        });
    }

    /**
     * Flujo proyectado de dinero: saldo actual menos los pagos a proveedores por vencimiento y los gastos recurrentes con
     * importe habitual. No estima cobranzas ni ventas. Lo vencido se considera a pagar de inmediato.
     *
     * @return array{saldo_actual: string, horizontes: list<array<string, mixed>>, sin_vencimiento: string, recurrentes_sin_importe: int, por_cobrar: string}
     */
    public static function flujoProyectado(): array
    {
        $hoy = CarbonImmutable::now(CuentaCorriente::ZONA)->startOfDay();
        $saldo = collect(Informes::saldosPorMedio($hoy->endOfDay()->format('Y-m-d H:i:s')))->reduce(fn ($a, $f) => Dinero::sumar($a, $f['saldo']), '0.00');
        $cxp = CuentasPorPagar::resumen();
        $recurrentes = GastosRecurrentes::pendientes(120);
        $sinImporte = 0;
        $horizontes = [];
        foreach ([30, 60, 90] as $dias) {
            $limite = $hoy->addDays($dias);
            $proveedores = collect($cxp['documentos'])->filter(fn ($d) => $d['dias'] !== null && $d['dias'] <= $dias)->reduce(fn ($a, $d) => Dinero::sumar($a, $d['pendiente']), '0.00');
            $gastos = '0.00';
            foreach ($recurrentes as $g) {
                $fecha = CarbonImmutable::parse($g->proxima_fecha);
                while ($fecha->lte($limite)) {
                    if ($g->importe !== null) {
                        $gastos = Dinero::sumar($gastos, Dinero::normalizar((string) $g->getRawOriginal('importe')));
                    }
                    $fecha = CarbonImmutable::parse(GastosRecurrentes::siguiente($fecha->format('Y-m-d'), $g->periodicidad));
                }
            }
            $horizontes[] = ['dias' => $dias, 'proveedores' => $proveedores, 'recurrentes' => $gastos, 'saldo' => Dinero::restar($saldo, Dinero::sumar($proveedores, $gastos))];
        }
        $sinImporte = $recurrentes->whereNull('importe')->count();
        $deudas = Informes::deudas();

        return ['saldo_actual' => $saldo, 'horizontes' => $horizontes, 'sin_vencimiento' => $cxp['tramos']['sin'], 'recurrentes_sin_importe' => $sinImporte, 'por_cobrar' => $deudas['clientes_deben']];
    }

    /**
     * Tendencia del saldo: saldo total de las cuentas marcadas al cierre de cada día del período (hasta hoy si no
     * terminó), contra el saldo al cierre del período anterior. Incluye transferencias y acreditaciones (mueven dinero
     * entre cuentas). También el saldo de cada cuenta marcada al final del período, con su color. El dinero en divisa se
     * valúa en todos los días al valor actual de Divisas (sin valor cargado no suma).
     *
     * @param  array{ids: list<int>, sin_cuenta: bool}|null  $filtro
     * @param  list<array{id: int, nombre: string, color: string, marcada: bool}>  $cuentas  SeleccionCuentas::opciones()
     * @return array{desde: string, hasta: string, dias: list<array{fecha: string, saldo: string}>, saldo: string, saldo_anterior: string, variacion: ?string, por_cuenta: list<array{id: int, nombre: string, color: string, saldo: string, moneda: string, saldo_moneda: string}>}
     */
    public static function tendencia(CarbonInterface $desde, CarbonInterface $hasta, ?array $filtro, array $cuentas, ?CarbonInterface $hoy = null): array
    {
        $desde = CarbonImmutable::instance($desde)->startOfDay();
        $hasta = CarbonImmutable::instance($hasta)->startOfDay();
        $hoy = CarbonImmutable::instance($hoy ?? CarbonImmutable::now(CuentaCorriente::ZONA))->startOfDay();
        $fin = $hasta->gt($hoy) ? $hoy : $hasta;
        $base = fn () => SeleccionCuentas::aplicar(DB::table('caja_movimientos'), $filtro);
        $limite = $fin->endOfDay()->format('Y-m-d H:i:s');
        $valores = Divisas::valores();

        // Cantidades acumuladas por moneda: se convierte el total de cada día, no cada movimiento.
        $cantidades = self::porMoneda($base()->where('fecha', '<', $desde->format('Y-m-d H:i:s')), '0')['0'] ?? [];
        $inicial = self::enPesos($cantidades, $valores);
        $porDia = self::porMoneda($base()->whereBetween('fecha', [$desde->format('Y-m-d H:i:s'), $limite]), 'DATE(fecha)');

        $dias = [];
        $saldo = $inicial;
        for ($d = $desde; $d->lte($fin); $d = $d->addDay()) {
            foreach ($porDia[$d->format('Y-m-d')] ?? [] as $moneda => $cantidad) {
                $cantidades[$moneda] = Dinero::sumar($cantidades[$moneda] ?? '0.00', $cantidad);
            }
            $saldo = self::enPesos($cantidades, $valores);
            $dias[] = ['fecha' => $d->format('Y-m-d'), 'saldo' => $saldo];
        }
        $base0 = ltrim($inicial, '-');
        $variacion = bccomp($base0, '0', 2) === 0 ? null : bcdiv(bcmul(Dinero::restar($saldo, $inicial), '100', 4), $base0, 0);

        $saldos = self::porMoneda(DB::table('caja_movimientos')->where('fecha', '<=', $limite), 'COALESCE(cuenta_financiera_id, '.SeleccionCuentas::SIN_CUENTA.')');
        $porCuenta = collect($cuentas)->filter(fn ($c) => $c['marcada'])
            ->map(fn ($c) => ['id' => $c['id'], 'nombre' => $c['nombre'], 'color' => $c['color'], 'saldo' => self::enPesos($saldos[$c['id']] ?? [], $valores),
                'moneda' => $c['moneda'], 'saldo_moneda' => $saldos[$c['id']][$c['moneda']] ?? '0.00'])
            ->sortByDesc(fn ($c) => (float) $c['saldo'])->values()->all();

        return ['desde' => $desde->format('Y-m-d'), 'hasta' => $hasta->format('Y-m-d'), 'dias' => $dias, 'saldo' => $saldo, 'saldo_anterior' => $inicial,
            'variacion' => $variacion, 'por_cuenta' => $porCuenta];
    }

    /**
     * Neto de una consulta de caja_movimientos por clave (expresión SQL fija) y moneda: pesos, o cantidad en la divisa.
     *
     * @return array<int|string, array<string, string>>
     */
    private static function porMoneda(Builder $q, string $clave): array
    {
        $divisas = DivisasDinero::migrada();
        $moneda = $divisas ? 'moneda' : 'NULL';
        $cantidad = $divisas ? 'CASE WHEN moneda IS NULL THEN importe ELSE importe_moneda END' : 'importe';
        $res = [];
        foreach ($q->selectRaw("{$clave} AS clave, {$moneda} AS moneda_mov, SUM({$cantidad} * sentido) AS s")->groupByRaw($divisas ? '1, 2' : '1')->get() as $f) {
            $res[substr((string) $f->clave, 0, 10)][$f->moneda_mov ?? Divisas::PRINCIPAL] = Dinero::normalizar((string) $f->s);
        }

        return $res;
    }

    /**
     * Total en pesos de cantidades por moneda, al valor actual de cada divisa.
     *
     * @param  array<string, string>  $cantidades
     * @param  array<string, string>  $valores  Divisas::valores()
     */
    private static function enPesos(array $cantidades, array $valores): string
    {
        $total = '0.00';
        foreach ($cantidades as $moneda => $cantidad) {
            $total = Dinero::sumar($total, $moneda === Divisas::PRINCIPAL ? $cantidad : Dinero::multiplicar($cantidad, $valores[$moneda] ?? '0'));
        }

        return $total;
    }
}
