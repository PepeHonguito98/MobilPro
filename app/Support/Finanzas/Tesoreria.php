<?php

namespace App\Support\Finanzas;

use App\Models\CajaMovimiento;
use App\Models\CuentaFinanciera;
use App\Models\Gasto;
use App\Models\GastoCategoria;
use App\Models\MedioPago;
use App\Models\Proveedor;
use App\Models\ProveedorMovimiento;
use App\Models\RetiroRendicion;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Demo\ModoDemo;
use App\Support\Esquema\EtapaBCaja;
use App\Support\Esquema\EtapaCCompras;
use App\Support\Esquema\RetirosMercaderia;
use App\Support\Impuestos\Desglose;
use App\Support\Inventario\IngresoProveedor;
use App\Support\Tesoreria\Bolsillo;
use App\Support\Tesoreria\Compras;
use App\Support\Tesoreria\Cuentas;
use App\Support\Tesoreria\Jornadas;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Tesorería (etapas 19A, 19B y 19D): movimientos manuales de caja, gastos y cuentas de
 * proveedores. Todo pasa por el libro de caja (Caja) cuando mueve dinero, nada se borra y
 * cada corrección es una reversión con motivo.
 */
final class Tesoreria
{
    /** Tipos de caja que se registran y revierten desde la pantalla de Caja. */
    public const MANUALES = ['ingreso', 'ajuste', 'transferencia', 'acreditacion', 'aporte', 'retiro'];

    /** Movimientos de dos filas con la misma operación (se anulan juntos). */
    private const PARES = ['transferencia', 'acreditacion'];

    // ------------------------------------------------------------------ 19A Caja

    public static function ingreso(array $d, User $u): CajaMovimiento
    {
        return Caja::registrar(['tipo' => 'ingreso', 'importe' => $d['importe'], 'medio' => $d['medio'], 'concepto' => $d['concepto'],
            'observaciones' => $d['observaciones'] ?? null, 'fecha' => $d['fecha'] ?? null, 'cuenta_financiera_id' => $d['cuenta_financiera_id'] ?? null] + self::datosDivisa($d), $u);
    }

    /** Ajuste (sobrante +1 o faltante −1), siempre con motivo. */
    public static function ajuste(array $d, User $u): CajaMovimiento
    {
        if (mb_strlen(trim((string) ($d['observaciones'] ?? ''))) < 5) {
            throw ValidationException::withMessages(['observaciones' => 'Un ajuste necesita el motivo.']);
        }

        return Caja::registrar(['tipo' => 'ajuste', 'sentido' => (int) $d['sentido'] > 0 ? 1 : -1, 'importe' => $d['importe'], 'medio' => $d['medio'],
            'concepto' => $d['concepto'], 'observaciones' => trim($d['observaciones']), 'fecha' => $d['fecha'] ?? null,
            'cuenta_financiera_id' => $d['cuenta_financiera_id'] ?? null, 'sin_cuenta' => $d['sin_cuenta'] ?? false] + self::datosDivisa($d), $u);
    }

    /**
     * Cantidad en la divisa y cotización, para una cuenta en divisa (Caja::registrar las valida según la cuenta).
     *
     * @return array{importe_moneda?: mixed, cotizacion?: mixed}
     */
    private static function datosDivisa(array $d): array
    {
        return array_filter(['importe_moneda' => $d['importe_moneda'] ?? null, 'cotizacion' => $d['cotizacion'] ?? null], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Transferencia: dos filas con la misma operación (sale de un lado, entra al otro). Entre medios
     * (como siempre) o, con la tesorería migrada, entre dos cuentas financieras (cuenta_origen_id y
     * cuenta_destino_id): cada fila usa el medio de su cuenta.
     *
     * Divisas (cuentas en divisa):
     * - Misma divisa: `cantidad_origen` pasa tal cual, valuada al promedio de la cuenta de origen (no hay diferencia de cambio).
     * - Pesos → divisa (comprar): sale `importe` en pesos y entra `cantidad_destino`.
     * - Divisa → pesos (vender): sale `cantidad_origen` y entra `importe` en pesos; la diferencia con el promedio va a
     *   «Diferencia de cambio».
     * - Divisa → otra divisa: `cantidad_origen` y `cantidad_destino`, las dos valuadas en `importe` pesos.
     */
    public static function transferencia(array $d, User $u): string
    {
        $origen = $d['cuenta_origen_id'] ?? null;
        $destino = $d['cuenta_destino_id'] ?? null;
        if ($origen !== null || $destino !== null) {
            if ($origen === null || $destino === null || (int) $origen === (int) $destino) {
                throw ValidationException::withMessages(['cuenta_destino_id' => 'Elegí dos cuentas distintas: la de origen y la de destino.']);
            }
            $cuentas = CuentaFinanciera::query()->where('activa', true)->whereIn('id', [(int) $origen, (int) $destino])->get()->keyBy('id');
            if ($cuentas->count() !== 2) {
                throw ValidationException::withMessages(['cuenta_destino_id' => 'Elegí cuentas financieras activas.']);
            }
            $filas = [[-1, $cuentas[(int) $origen]], [1, $cuentas[(int) $destino]]];
            $concepto = "Transferencia de {$cuentas[(int) $origen]->nombre} a {$cuentas[(int) $destino]->nombre}";
            $monedas = [Cuentas::monedaDe($cuentas[(int) $origen]), Cuentas::monedaDe($cuentas[(int) $destino])];
            if ($monedas !== [Divisas::PRINCIPAL, Divisas::PRINCIPAL]) {
                return self::transferenciaDivisa($d, $u, $cuentas[(int) $origen], $cuentas[(int) $destino], $concepto);
            }
        } else {
            if (($d['medio'] ?? null) === ($d['medio_destino'] ?? null)) {
                throw ValidationException::withMessages(['medio_destino' => 'Elegí un medio de destino distinto del de origen.']);
            }
            Caja::exigirMedio($d['medio_destino'] ?? null);
            $filas = [[-1, null, $d['medio']], [1, null, $d['medio_destino']]];
            $concepto = 'Transferencia de '.MedioPago::nombre($d['medio']).' a '.MedioPago::nombre($d['medio_destino']);
        }

        return DB::transaction(function () use ($d, $u, $filas, $concepto) {
            $op = Caja::nuevaOperacion();
            // Entre dos cuentas de efectivo el total no cambia.
            $interno = collect($filas)->every(fn (array $f) => ($f[1]?->medio ?? $f[2]) === Jornadas::EFECTIVO);
            foreach ($filas as $fila) {
                [$sentido, $cuenta] = $fila;
                Caja::registrar(['tipo' => 'transferencia', 'sentido' => $sentido, 'importe' => $d['importe'], 'medio' => $cuenta?->medio ?? $fila[2],
                    'concepto' => $concepto, 'observaciones' => $d['observaciones'] ?? null, 'operacion' => $op, 'fecha' => $d['fecha'] ?? null,
                    'cuenta_financiera_id' => $cuenta?->id, 'interno' => $interno], $u);
            }

            return $op;
        });
    }

    /** Transferencia en la que al menos una cuenta es en divisa (ver transferencia()). */
    private static function transferenciaDivisa(array $d, User $u, CuentaFinanciera $origen, CuentaFinanciera $destino, string $concepto): string
    {
        $monedaOrigen = Cuentas::monedaDe($origen);
        $monedaDestino = Cuentas::monedaDe($destino);
        $cantidad = function (string $campo, string $moneda) use ($d): string {
            $valor = Dinero::desdeEntrada($d[$campo] ?? null);
            if ($valor === null || ! Dinero::esPositivo($valor)) {
                throw ValidationException::withMessages([$campo => "Indicá la cantidad en {$moneda}."]);
            }

            return $valor;
        };
        $salida = $monedaOrigen === Divisas::PRINCIPAL ? [] : ['importe_moneda' => $cantidad('cantidad_origen', $monedaOrigen)];
        $entrada = $monedaDestino === Divisas::PRINCIPAL ? [] : ['importe_moneda' => $monedaDestino === $monedaOrigen ? $salida['importe_moneda'] : $cantidad('cantidad_destino', $monedaDestino)];
        $pesos = $monedaOrigen === $monedaDestino ? null : Dinero::normalizar((string) ($d['importe'] ?? '0'));
        if ($pesos !== null && ! Dinero::esPositivo($pesos)) {
            throw ValidationException::withMessages(['importe' => 'Indicá el importe en pesos de la operación.']);
        }

        return DB::transaction(function () use ($d, $u, $origen, $destino, $concepto, $salida, $entrada, $pesos) {
            $op = Caja::nuevaOperacion();
            if ($pesos === null) {
                // Misma divisa: pasa al valor en pesos que tenía en la cuenta de origen (su promedio).
                [$unidades, $libro] = Caja::saldoDivisa($origen->id, true);
                if (Dinero::comparar($salida['importe_moneda'], $unidades) > 0) {
                    throw ValidationException::withMessages(['cantidad_origen' => "La cuenta tiene {$origen->moneda} {$unidades}: no alcanza."]);
                }
                $pesos = Dinero::comparar($salida['importe_moneda'], $unidades) === 0 ? $libro : Dinero::prorratear($salida['importe_moneda'], $libro, $unidades);
            }
            foreach ([[-1, $origen, $salida], [1, $destino, $entrada]] as [$sentido, $cuenta, $divisa]) {
                Caja::registrar(['tipo' => 'transferencia', 'sentido' => $sentido, 'importe' => $pesos, 'medio' => $cuenta->medio,
                    'concepto' => $concepto, 'observaciones' => $d['observaciones'] ?? null, 'operacion' => $op, 'fecha' => $d['fecha'] ?? null,
                    'cuenta_financiera_id' => $cuenta->id] + $divisa, $u);
            }

            return $op;
        });
    }

    /** Anula un movimiento manual (las dos filas si es una transferencia). */
    public static function anularManual(CajaMovimiento $m, string $motivo, User $u): void
    {
        if (! in_array($m->tipo, self::MANUALES, true)) {
            throw ValidationException::withMessages(['motivo' => 'Este movimiento se corrige desde su módulo (venta, orden, gasto, proveedor o cuenta corriente).']);
        }
        if (($bloqueo = Bolsillo::bloqueo($m)) !== null) {
            throw ValidationException::withMessages(['motivo' => $bloqueo]);
        }
        if (mb_strlen(trim($motivo)) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá por qué se anula.']);
        }
        DB::transaction(function () use ($m, $motivo, $u) {
            $filas = in_array($m->tipo, self::PARES, true) && $m->operacion
                ? CajaMovimiento::query()->where('operacion', $m->operacion)->where('tipo', $m->tipo)->get()
                : collect([$m]);
            foreach ($filas as $f) {
                Caja::revertir($f, trim($motivo), $u);
            }
        });
    }

    // ------------------------------------------------------------------ 19B Gastos

    public static function gasto(array $d, ?UploadedFile $archivo, User $u): Gasto
    {
        $categoria = GastoCategoria::query()->where('activo', true)->find($d['categoria_id'] ?? 0);
        if ($categoria === null) {
            throw ValidationException::withMessages(['categoria_id' => 'Elegí una categoría activa.']);
        }
        [$d, $cuentaGasto, $divisa] = self::desdeCuenta($d);
        $importe = Dinero::normalizar((string) $d['importe']);
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
        }
        Caja::exigirMedio($d['medio'] ?? null);
        // Etapa 3A: la alícuota se elige a mano en cada gasto; con importe neto, el total suma el impuesto.
        $desglose = Desglose::plan($importe, $d['alicuota_id'] ?? null, $d['importe_modo'] ?? null);
        $importe = $desglose['total'] ?? $importe;
        $ruta = $archivo ? self::guardarComprobante($archivo, 'gastos') : null;

        try {
            return DB::transaction(function () use ($d, $u, $categoria, $importe, $ruta, $desglose, $divisa, $cuentaGasto) {
                $g = Gasto::create([
                    'fecha' => CuentaCorriente::fecha($d['fecha'] ?? null), 'categoria_id' => $categoria->id, 'proveedor_id' => $d['proveedor_id'] ?? null,
                    'descripcion' => trim($d['descripcion']), 'importe' => $importe, 'medio' => $d['medio'], 'comprobante' => $ruta,
                    'comprobante_numero' => $d['comprobante_numero'] ?? null, 'user_id' => $u->id,
                ] + ($divisa ?? []));
                $caja = Caja::registrar(['tipo' => 'gasto', 'importe' => $importe, 'medio' => $d['medio'], 'concepto' => "{$categoria->nombre}: {$g->descripcion}",
                    'referencia' => $g, 'fecha' => $g->fecha->format('Y-m-d H:i:s'), 'cuenta_financiera_id' => $cuentaGasto?->id]
                    + ($divisa === null ? [] : ['importe_moneda' => $divisa['importe_moneda'], 'cotizacion' => $divisa['cotizacion']]), $u);
                $g->forceFill(['caja_movimiento_id' => $caja->id])->save();
                if ($desglose !== null) {
                    Desglose::registrar($g, $desglose['lineas'], $desglose['total'], $u);
                }

                return $g;
            });
        } catch (\Throwable $e) {
            if ($ruta) {
                Storage::disk('local')->delete($ruta);
            }
            throw $e;
        }
    }

    /**
     * Compra pagada en el momento desde varias cuentas: cada línea es un pago al proveedor desde su cuenta (en pesos con
     * `importe`; en divisa con `importe_moneda` y `cotizacion`), aplicado a la compra. La suma en pesos no puede superar
     * el total; lo que no cubre queda en Por pagar.
     *
     * @param  list<array<string, mixed>>  $pagos
     */
    private static function pagosDeVariasCuentas(Proveedor $p, ProveedorMovimiento $compra, string $total, array $pagos, ?string $fecha, User $u): void
    {
        if (count($pagos) > 10) {
            throw ValidationException::withMessages(['pagos' => 'Como máximo 10 cuentas por pago.']);
        }
        $lineas = [];
        $suma = '0.00';
        foreach ($pagos as $i => $l) {
            $cuenta = CuentaFinanciera::query()->where('activa', true)->find((int) ($l['cuenta_financiera_id'] ?? 0))
                ?? throw ValidationException::withMessages(["pagos.{$i}.cuenta_financiera_id" => 'Elegí una cuenta activa.']);
            if (in_array($cuenta->id, array_column($lineas, 'cuenta'), true)) {
                throw ValidationException::withMessages(["pagos.{$i}.cuenta_financiera_id" => "La cuenta {$cuenta->nombre} está dos veces."]);
            }
            if (Cuentas::enDivisa($cuenta)) {
                $cantidad = Dinero::desdeEntrada($l['importe_moneda'] ?? null);
                $cotizacion = Dinero::desdeEntrada($l['cotizacion'] ?? null);
                if ($cantidad === null || ! Dinero::esPositivo($cantidad) || $cotizacion === null || ! Dinero::esPositivo($cotizacion)) {
                    throw ValidationException::withMessages(["pagos.{$i}.importe_moneda" => "Indicá cuánto salió de {$cuenta->nombre} en {$cuenta->moneda} y la cotización."]);
                }
                $pesos = Dinero::multiplicar($cantidad, $cotizacion);
                $lineas[] = ['cuenta' => $cuenta->id, 'datos' => ['importe_moneda' => $cantidad, 'cotizacion' => $cotizacion]];
            } else {
                $pesos = Dinero::desdeEntrada($l['importe'] ?? null);
                if ($pesos === null || ! Dinero::esPositivo($pesos)) {
                    throw ValidationException::withMessages(["pagos.{$i}.importe" => "Indicá cuánto salió de {$cuenta->nombre}."]);
                }
                $lineas[] = ['cuenta' => $cuenta->id, 'datos' => ['importe' => $pesos]];
            }
            $suma = Dinero::sumar($suma, $pesos);
        }
        if (Dinero::comparar($suma, $total) > 0) {
            throw ValidationException::withMessages(['pagos' => 'Lo pagado ('.Dinero::formatear($suma).') supera el total de la compra ('.Dinero::formatear($total).').']);
        }
        $descripcion = 'Pago de la compra'.($compra->comprobante_numero ? " {$compra->comprobante_numero}" : '');
        foreach ($lineas as $l) {
            self::movimientoProveedor($p, ['tipo' => 'pago', 'importe' => $l['datos']['importe'] ?? '0', 'fecha' => $fecha, 'descripcion' => $descripcion,
                'cuenta_financiera_id' => $l['cuenta'], 'compra_id' => $compra->id] + $l['datos'], $u);
        }
    }

    /**
     * Pago (gasto o compra) desde la cuenta elegida: usa el medio de la cuenta y, si es en divisa, la cantidad y la
     * cotización; el importe en pesos (para categorías, deudas, informes y contabilidad) resulta de las dos. Sin cuenta
     * elegida, los datos quedan igual.
     *
     * @return array{0: array<string, mixed>, 1: ?CuentaFinanciera, 2: array{moneda: string, importe_moneda: string, cotizacion: string}|null}
     */
    private static function desdeCuenta(array $d): array
    {
        if (($d['cuenta_financiera_id'] ?? null) === null || $d['cuenta_financiera_id'] === '') {
            return [$d, null, null];
        }
        $cuenta = CuentaFinanciera::query()->where('activa', true)->find((int) $d['cuenta_financiera_id'])
            ?? throw ValidationException::withMessages(['cuenta_financiera_id' => 'Elegí una cuenta financiera activa.']);
        $d['medio'] = $cuenta->medio;
        if (! Cuentas::enDivisa($cuenta)) {
            return [$d, $cuenta, null];
        }
        $cantidad = Dinero::desdeEntrada($d['importe_moneda'] ?? null);
        $cotizacion = Dinero::desdeEntrada($d['cotizacion'] ?? null);
        if ($cantidad === null || ! Dinero::esPositivo($cantidad)) {
            throw ValidationException::withMessages(['importe_moneda' => "Indicá el importe en {$cuenta->moneda}."]);
        }
        if ($cotizacion === null || ! Dinero::esPositivo($cotizacion)) {
            throw ValidationException::withMessages(['cotizacion' => "Indicá la cotización de {$cuenta->moneda}."]);
        }
        if (($d['alicuota_id'] ?? null) !== null && $d['alicuota_id'] !== '') {
            throw ValidationException::withMessages(['alicuota_id' => 'Un pago en divisa se carga sin desglose de impuestos.']);
        }
        $d['importe'] = Dinero::multiplicar($cantidad, $cotizacion);

        return [$d, $cuenta, ['moneda' => $cuenta->moneda, 'importe_moneda' => $cantidad, 'cotizacion' => $cotizacion]];
    }

    public static function anularGasto(Gasto $g, string $motivo, User $u): void
    {
        DB::transaction(function () use ($g, $motivo, $u) {
            $g = Gasto::query()->lockForUpdate()->findOrFail($g->id);
            if ($g->anulado_at !== null) {
                throw ValidationException::withMessages(['motivo' => 'El gasto ya estaba anulado.']);
            }
            if (mb_strlen(trim($motivo)) < 5) {
                throw ValidationException::withMessages(['motivo' => 'Explicá por qué se anula.']);
            }
            if (HorasPersonal::pagadasCon($g)) {
                throw ValidationException::withMessages(['motivo' => 'Con este gasto se pagaron horas del personal: el pago se anula desde Personal.']);
            }
            if ($g->movimiento) {
                Caja::revertir($g->movimiento, 'Anulación del gasto: '.trim($motivo), $u, $g);
            }
            $g->forceFill(['anulado_at' => now(), 'anulado_por' => $u->id, 'anulacion_motivo' => trim($motivo)])->save();
        });
    }

    // ------------------------------------------------------------------ 19D Proveedores

    /** «¿Se pagó en el momento?»: con el efectivo de la caja del día (en lugar de un medio). */
    public const PAGAR_CON_CAJA = 'caja';

    /** Pagar con la caja del día exige la caja de hoy abierta (sin cierre en curso ni cerrada). */
    private static function exigirCajaAbierta(): void
    {
        if (! EtapaBCaja::migrada()) {
            return;
        }
        $j = Jornadas::vigente();
        if ($j === null || $j->estado !== 'abierta' || $j->fecha->format('Y-m-d') !== Jornadas::hoy()) {
            throw ValidationException::withMessages(['pagar_ahora' => 'Para pagar con la caja del día, primero abrí la caja de hoy.']);
        }
    }

    /**
     * Compra, pago, devolución o nota de crédito. El pago sale de la caja (con medio).
     * Una compra puede traer líneas con costo unitario: actualizan el costo de cada ítem (no el precio de venta).
     *
     * Caja, etapa C:
     * - `ingresar_stock`: la compra ingresa sus ítems al stock.
     * - `pagar_ahora` (medio): la compra se paga en el momento con un único pago imputado a ella.
     * - `imputaciones`: a qué compras se aplica un pago, devolución o nota de crédito (vacío = las más antiguas).
     *
     * Pago desde una cuenta (`cuenta_financiera_id`): si es en divisa, con `importe_moneda` y `cotizacion`; la deuda baja
     * por su equivalente en pesos. Con `compra_id` se aplica a esa compra hasta lo que le falta y el resto queda a cuenta.
     */
    public static function movimientoProveedor(Proveedor $p, array $d, User $u): ProveedorMovimiento
    {
        $tipo = $d['tipo'] ?? '';
        if (! isset(ProveedorMovimiento::TIPOS[$tipo]) || $tipo === 'reversion') {
            throw ValidationException::withMessages(['tipo' => 'Elegí el tipo de movimiento.']);
        }
        [$d, $cuenta, $divisa] = $tipo === 'pago' ? self::desdeCuenta($d) : [$d, null, null];
        $importe = Dinero::normalizar((string) ($d['importe'] ?? '0'));
        if (! Dinero::esPositivo($importe)) {
            throw ValidationException::withMessages(['importe' => 'El importe tiene que ser mayor que cero.']);
        }
        if ($tipo === 'pago') {
            Caja::exigirMedio($d['medio'] ?? null);
        }
        $pagarAhora = $tipo === 'compra' && ($d['pagar_ahora'] ?? null) !== null && $d['pagar_ahora'] !== '' ? (string) $d['pagar_ahora'] : null;
        // Con la caja del día: un pago en efectivo, ahora, que figura en el cierre de hoy. Exige la caja abierta.
        $conCaja = $pagarAhora === self::PAGAR_CON_CAJA;
        if ($conCaja) {
            self::exigirCajaAbierta();
            $pagarAhora = Jornadas::EFECTIVO;
        }
        if ($pagarAhora !== null) {
            if (! in_array($pagarAhora, MedioPago::claves(), true)) {
                throw ValidationException::withMessages(['pagar_ahora' => 'Elegí con qué medio se pagó la compra.']);
            }
        }
        // Etapa 3A: el desglose se carga en las compras, con la alícuota elegida a mano.
        if ($tipo !== 'compra' && ($d['alicuota_id'] ?? null) !== null && ($d['alicuota_id'] ?? '') !== '') {
            throw ValidationException::withMessages(['alicuota_id' => 'El desglose impositivo se carga solo en las compras.']);
        }
        $desglose = $tipo === 'compra' ? Desglose::plan($importe, $d['alicuota_id'] ?? null, $d['importe_modo'] ?? null) : null;
        $importe = $desglose['total'] ?? $importe;

        return DB::transaction(function () use ($p, $d, $u, $tipo, $importe, $desglose, $pagarAhora, $conCaja, $cuenta, $divisa) {
            $descripcion = trim((string) ($d['descripcion'] ?? ProveedorMovimiento::TIPOS[$tipo]['texto']));
            if ($tipo === 'pago' && ($d['compra_id'] ?? null) !== null && EtapaCCompras::migrada()) {
                $compra = Compras::pendientes($p->id, true, true)->firstWhere('id', (int) $d['compra_id'])
                    ?? throw ValidationException::withMessages(['importe' => 'Esa compra ya figura pagada: revisá la cuenta del proveedor.']);
                $d['imputaciones'] = [['compra_id' => $compra['id'], 'importe' => Dinero::comparar($importe, $compra['pendiente']) > 0 ? $compra['pendiente'] : $importe]];
            }
            if ($divisa !== null) {
                $detalle = " · {$divisa['moneda']} {$divisa['importe_moneda']} a ".Dinero::formatear($divisa['cotizacion']);
                $descripcion = mb_substr($descripcion, 0, 255 - mb_strlen($detalle)).$detalle;
            }
            $lineas = $tipo === 'compra' ? self::lineasCompra($d['lineas'] ?? [], $u) : null;
            $m = ProveedorMovimiento::create([
                'proveedor_id' => $p->id, 'tipo' => $tipo, 'fecha' => CuentaCorriente::fecha($d['fecha'] ?? null),
                'vencimiento' => $tipo === 'compra' ? ($d['vencimiento'] ?? null) : null,
                'comprobante_tipo' => $d['comprobante_tipo'] ?? null, 'comprobante_numero' => $d['comprobante_numero'] ?? null,
                'descripcion' => $descripcion, 'importe' => $importe,
                'efecto' => ProveedorMovimiento::TIPOS[$tipo]['efecto'], 'medio' => $tipo === 'pago' ? $d['medio'] : null,
                'lineas' => $lineas, 'user_id' => $u->id, 'created_at' => now(),
            ]);
            if ($tipo === 'pago') {
                // El movimiento de proveedor es inmutable: la caja lo apunta como referencia.
                Caja::registrar(['tipo' => 'pago_proveedor', 'importe' => $importe, 'medio' => $d['medio'], 'concepto' => "Pago a {$p->nombre}",
                    'referencia' => $m, 'fecha' => $m->fecha->format('Y-m-d H:i:s'), 'cuenta_financiera_id' => $cuenta?->id]
                    + ($divisa === null ? [] : ['importe_moneda' => $divisa['importe_moneda'], 'cotizacion' => $divisa['cotizacion']]), $u);
            }
            foreach ($lineas ?? [] as $l) {
                Costos::registrar($l['tipo'], (int) $l['id'], $l['costo_unitario'], $u, 'compra', $m->id, "Compra a {$p->nombre}");
            }
            if ($desglose !== null) {
                Desglose::registrar($m, $desglose['lineas'], $desglose['total'], $u);
            }
            if ($tipo === 'compra' && ! empty($d['ingresar_stock'])) {
                if (($lineas ?? []) === []) {
                    throw ValidationException::withMessages(['lineas' => 'Para ingresar al stock, agregá los ítems comprados.']);
                }
                Compras::ingresarStock($m, $lineas, $p->nombre, $u, $p->id);
            }
            if ($m->efecto < 0) {
                $elegidas = array_key_exists('imputaciones', $d) && is_array($d['imputaciones']) && $d['imputaciones'] !== [] ? $d['imputaciones'] : null;
                Compras::imputar($m, $elegidas, $u);
            }
            if ($pagarAhora !== null && ! $conCaja && is_array($d['pagos'] ?? null) && $d['pagos'] !== []) {
                // Varias cuentas para un mismo pago: un pago por cuenta, cada uno aplicado a esta compra.
                self::pagosDeVariasCuentas($p, $m, $importe, array_values($d['pagos']), $d['fecha'] ?? null, $u);
            } elseif ($pagarAhora !== null) {
                // Un único pago, imputado a esta compra: un solo movimiento de proveedor y uno de caja.
                // Sale de la cuenta elegida (o de la cuenta por defecto del medio). Desde una cuenta en divisa, el pago es la
                // cantidad por la cotización: se aplica a esta compra hasta lo que le falta; si no alcanza, el resto queda en
                // Por pagar, y si sobra, a cuenta del proveedor.
                $cuentaPago = ! $conCaja && ($d['cuenta_financiera_id'] ?? null) !== null && $d['cuenta_financiera_id'] !== '' ? (int) $d['cuenta_financiera_id'] : null;
                $enDivisa = $cuentaPago !== null && ($c = CuentaFinanciera::query()->find($cuentaPago)) !== null && Cuentas::enDivisa($c);
                $pago = self::movimientoProveedor($p, ['tipo' => 'pago', 'importe' => $importe, 'medio' => $pagarAhora, 'fecha' => $conCaja ? null : ($d['fecha'] ?? null),
                    'descripcion' => 'Pago de la compra'.($m->comprobante_numero ? " {$m->comprobante_numero}" : '').($conCaja ? ' con la caja del día' : ''),
                    'cuenta_financiera_id' => $cuentaPago, 'importe_moneda' => $d['importe_moneda'] ?? null, 'cotizacion' => $d['cotizacion'] ?? null]
                    + ($enDivisa ? ['compra_id' => $m->id] : ['imputaciones' => [['compra_id' => $m->id, 'importe' => $importe]]]), $u);
                unset($pago);
            }

            return $m;
        });
    }

    /**
     * @param  bool  $desdeRetiro  true solo desde Retiros::revertirCompra: la compra con un retiro de caja (y su pago) se
     *                             revierte desde Caja del día, junto con el stock y la fila del retiro.
     */
    public static function revertirProveedor(ProveedorMovimiento $m, string $motivo, User $u, bool $desdeRetiro = false): ProveedorMovimiento
    {
        if (mb_strlen(trim($motivo)) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Explicá por qué se revierte.']);
        }
        if (! $desdeRetiro && RetirosMercaderia::conCuentaProveedor() && RetiroRendicion::query()
            ->where(fn ($q) => $q->where('proveedor_compra_id', $m->id)->orWhere('proveedor_pago_id', $m->id))->exists()) {
            throw ValidationException::withMessages(['motivo' => 'Es una compra con un retiro de caja: se revierte desde Caja del día (revertir la compra), así vuelve también el stock.']);
        }

        return DB::transaction(function () use ($m, $motivo, $u) {
            $m = ProveedorMovimiento::query()->lockForUpdate()->findOrFail($m->id);
            if ($m->tipo === 'reversion' || ProveedorMovimiento::query()->where('revierte_id', $m->id)->exists()) {
                throw ValidationException::withMessages(['motivo' => 'Este movimiento ya fue revertido (o es una reversión).']);
            }
            $r = ProveedorMovimiento::create([
                'proveedor_id' => $m->proveedor_id, 'tipo' => 'reversion', 'fecha' => CuentaCorriente::fecha(null),
                'descripcion' => 'Reversión: '.$m->descripcion.' · '.trim($motivo), 'importe' => Dinero::normalizar((string) $m->getRawOriginal('importe')),
                'efecto' => -$m->efecto, 'medio' => $m->medio, 'revierte_id' => $m->id, 'user_id' => $u->id, 'created_at' => now(),
            ]);
            if ($m->tipo === 'pago') {
                Caja::revertirDe($m, 'pago_proveedor', 'Reversión del pago: '.trim($motivo), $u);
            }
            if ($m->tipo === 'compra') {
                Compras::revertirStock($m, trim($motivo), $u);
            }

            return $r;
        });
    }

    /** @return array{deuda: string, vencido: string, compras: string, pagos: string} */
    public static function saldoProveedor(int $proveedorId): array
    {
        return self::saldosProveedores([$proveedorId])[$proveedorId];
    }

    /**
     * Saldos de varios proveedores con una sola consulta (null = todos los que tengan movimientos).
     *
     * @param  list<int>|null  $ids
     * @return array<int, array{deuda: string, vencido: string, compras: string, pagos: string}>
     */
    public static function saldosProveedores(?array $ids = null): array
    {
        $todos = ProveedorMovimiento::query()->when($ids !== null, fn ($q) => $q->whereIn('proveedor_id', $ids))->orderBy('fecha')->orderBy('id')
            ->get(['id', 'proveedor_id', 'tipo', 'importe', 'efecto', 'vencimiento', 'revierte_id'])->groupBy('proveedor_id');
        $res = [];
        foreach ($ids ?? $todos->keys()->all() as $id) {
            $res[(int) $id] = self::calcularSaldo($todos[$id] ?? collect());
        }

        return $res;
    }

    /** @return array{deuda: string, vencido: string, compras: string, pagos: string} */
    private static function calcularSaldo($movs): array
    {
        $revertidos = $movs->whereNotNull('revierte_id')->pluck('revierte_id')->flip();
        $deuda = $compras = $pagos = '0.00';
        $vigentes = $movs->reject(fn ($m) => $m->tipo === 'reversion' || isset($revertidos[$m->id]));
        foreach ($vigentes as $m) {
            $imp = Dinero::normalizar((string) $m->getRawOriginal('importe'));
            $deuda = $m->efecto > 0 ? Dinero::sumar($deuda, $imp) : Dinero::restar($deuda, $imp);
            $m->efecto > 0 ? $compras = Dinero::sumar($compras, $imp) : $pagos = Dinero::sumar($pagos, $imp);
        }
        // Vencido: compras con vencimiento pasado que los pagos (aplicados en orden) no cubren.
        $disponible = $pagos;
        $vencido = '0.00';
        $hoy = now(CuentaCorriente::ZONA)->format('Y-m-d');
        foreach ($vigentes->where('efecto', 1) as $c) {
            $imp = Dinero::normalizar((string) $c->getRawOriginal('importe'));
            $cubre = Dinero::comparar($disponible, $imp) >= 0 ? $imp : $disponible;
            $disponible = Dinero::restar($disponible, $cubre);
            $resta = Dinero::restar($imp, $cubre);
            if (Dinero::esPositivo($resta) && $c->vencimiento !== null && $c->vencimiento->format('Y-m-d') < $hoy) {
                $vencido = Dinero::sumar($vencido, $resta);
            }
        }

        return ['deuda' => $deuda, 'vencido' => $vencido, 'compras' => $compras, 'pagos' => $pagos];
    }

    public static function guardarComprobante(UploadedFile $archivo, string $carpeta): string
    {
        $prefijo = ModoDemo::activo() ? 'demo/' : '';

        return $archivo->store("{$prefijo}finanzas/{$carpeta}/".now()->format('Y/m'), 'local');
    }

    /** @return list<array{tipo: string, id: int, descripcion: string, cantidad: int, costo_unitario: string, precio_venta?: string}> */
    private static function lineasCompra(array $lineas, User $u): array
    {
        $res = [];
        foreach (array_slice($lineas, 0, 50) as $i => $l) {
            $tipo = $l['tipo'] ?? '';
            $id = (int) ($l['id'] ?? 0);
            $costo = Dinero::desdeEntrada($l['costo_unitario'] ?? null);
            if (! array_key_exists($tipo, Costos::TIPOS) || $id <= 0 || $costo === null) {
                throw ValidationException::withMessages(["lineas.{$i}.costo_unitario" => 'Cada línea necesita el ítem y su costo unitario.']);
            }
            // Precio de venta con este proveedor (opcional, solo artículos): queda como el suyo al ingresar.
            $precio = $tipo === 'articulo' ? IngresoProveedor::precioDeLinea($l['precio_venta'] ?? null, "lineas.{$i}.precio_venta", $u) : null;
            $res[] = ['tipo' => $tipo, 'id' => $id, 'descripcion' => mb_substr((string) ($l['descripcion'] ?? ''), 0, 120),
                'cantidad' => max(1, (int) ($l['cantidad'] ?? 1)), 'costo_unitario' => $costo, ...($precio !== null ? ['precio_venta' => $precio] : [])];
        }

        return $res;
    }
}
