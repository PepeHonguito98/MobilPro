<?php

namespace App\Support\Ordenes;

use App\Models\Cliente;
use App\Models\MedioPago;
use App\Models\OrdenCotizacion;
use App\Models\OrdenPago;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\EventosNegocio;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\Billetera;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Clientes\Excedente;
use App\Support\Esquema\Correcciones;
use App\Support\Finanzas\Caja;
use App\Support\Ventas\RegistroVentas;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Señas y pagos de una orden (correcciones funcionales).
 *
 * Un solo camino para todo el dinero de una orden, sin duplicar movimientos:
 * - el ingreso va a la cuenta corriente del cliente (origen = la orden) y a la caja con su
 *   medio, como antes (CuentaCorriente + Caja);
 * - si el medio tiene recargo (medios_pago.recargo_porcentaje), el recargo se carga en la
 *   cuenta corriente de la orden (un cargo) y se cobra junto con el pago: el saldo de la
 *   orden baja exactamente el importe pagado y el recargo queda trazado;
 * - orden_pagos enlaza esos movimientos y guarda tipo (seña / pago), medio, porcentaje
 *   vigente, quién recibió el dinero y cuándo.
 *
 * Regla de saldo: no se acepta un pago mayor que el saldo de la orden. El total de
 * referencia es, en este orden: el importe aprobado (cargado en la cuenta corriente), la
 * cotización vigente, el precio informado al recibir o la autorización previa. Sin ninguna
 * referencia no se puede calcular un saldo y no se acepta dinero (no hay regla de negocio
 * que justifique cobrar sin saber cuánto).
 *
 * Contabilidad (gestión): el recargo forma parte de lo cargado a la orden, así que entra en
 * el servicio reconocido al entregar; el cobro acredita a Clientes como cualquier cobro.
 */
final class PagosOrden
{
    /**
     * Registra uno o varios pagos (pago combinado) en una sola transacción.
     *
     * @param  list<array{medio: string, importe: string, cuenta_financiera_id?: ?int, llegada?: ?string}>  $lista
     * @return list<OrdenPago>
     */
    public static function registrar(OrdenReparacion $orden, ?string $tipo, array $lista, User $usuario, ?string $token = null, ?string $observaciones = null, ?string $excedente = null): array
    {
        if ($lista === []) {
            throw ValidationException::withMessages(['importe' => 'Escribí el importe del pago.']);
        }
        foreach ($lista as $p) {
            if (($p['medio'] ?? null) !== RegistroVentas::MEDIO_SALDO) {
                Caja::exigirMedio($p['medio'] ?? null);
            }
            if (! is_string($p['importe'] ?? null) || ! preg_match('/^\d{1,12}\.\d{2}$/', $p['importe']) || ! Dinero::esPositivo($p['importe'])) {
                throw ValidationException::withMessages(['importe' => 'Escribí un importe válido.']);
            }
        }

        return DB::transaction(function () use ($orden, $tipo, $lista, $usuario, $token, $observaciones, $excedente) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            // Base sin la migración de correcciones: sin libro de pagos ni recargos (regla anterior).
            $migrada = Correcciones::migrada();
            // El mismo envío repetido (doble clic, reintento) devuelve lo ya registrado.
            if ($migrada && $token !== null && ($previos = OrdenPago::query()->where('orden_id', $orden->id)->where('token', 'like', $token.'%')->orderBy('id')->get())->isNotEmpty()) {
                return $previos->all();
            }
            if ($orden->estado === 'cancelado') {
                throw ValidationException::withMessages(['importe' => 'La orden está cancelada: no se registran pagos.']);
            }
            $r = self::resumen($orden);
            if ($r['total'] === null) {
                throw ValidationException::withMessages(['importe' => 'Para registrar una seña o un pago, la orden necesita un importe de referencia: precio informado, cotización o autorización.']);
            }
            $suma = array_reduce($lista, fn ($s, $p) => Dinero::sumar($s, $p['importe']), '0.00');
            self::exigirBilletera($orden, $lista, $suma, $r['saldo'], $migrada, $excedente);
            // Pago mayor que el saldo: el usuario elige vuelto o a cuenta del cliente (Excedente).
            $reparto = ['pagos' => $lista, 'excedente' => '0.00', 'vuelto' => '0.00', 'a_cuenta' => []];
            if (Dinero::comparar($suma, $r['saldo']) > 0 && $excedente === Excedente::CORREGIR_PRECIO) {
                self::corregirPrecio($orden, $r, Dinero::restar($suma, $r['saldo']), $usuario);
                $r = self::resumen($orden);
            }
            if (Dinero::comparar($suma, $r['saldo']) > 0 && $excedente !== null) {
                $reparto = Excedente::repartir($lista, $r['saldo'], $excedente, $orden->cliente !== null, 'importe');
                $lista = $reparto['pagos'];
                if ($lista === []) {
                    // Sin saldo pendiente no hay pago de la orden: el dinero a favor se carga en la cuenta del cliente.
                    throw ValidationException::withMessages(['importe' => 'La orden no tiene saldo pendiente. Para dejar dinero a favor, registralo en la cuenta corriente del cliente.']);
                }
                $suma = array_reduce($lista, fn ($s, $p) => Dinero::sumar($s, $p['importe']), '0.00');
            }
            if (Dinero::comparar($suma, $r['saldo']) > 0) {
                throw ValidationException::withMessages(['importe' => 'El pago ('.Dinero::formatear($suma).') supera el saldo pendiente de la orden ('.Dinero::formatear($r['saldo']).').']);
            }
            $aprobado = Dinero::esPositivo($r['cargado_base']);
            $tipo ??= $aprobado ? 'pago' : 'sena';
            if (! array_key_exists($tipo, OrdenPago::TIPOS)) {
                throw ValidationException::withMessages(['tipo' => 'Elegí si es una seña o un pago.']);
            }
            if ($tipo === 'sena' && $aprobado) {
                throw ValidationException::withMessages(['tipo' => 'La orden ya tiene el importe aprobado: registralo como pago.']);
            }

            $operacion = count($lista) + count($reparto['a_cuenta']) > 1 ? Caja::nuevaOperacion() : null;
            $concepto = OrdenPago::TIPOS[$tipo]." {$orden->numero}";
            $registrados = [];
            foreach ($lista as $i => $p) {
                if ($p['medio'] === RegistroVentas::MEDIO_SALDO) {
                    $registrados[] = self::pagarConBilletera($orden, $tipo, $p['importe'], $usuario, $operacion, $observaciones, $token !== null ? $token.($i > 0 ? ':'.$i : '') : null);

                    continue;
                }
                $porcentaje = $migrada ? Dinero::normalizar((string) (MedioPago::query()->where('clave', $p['medio'])->value('recargo_porcentaje') ?? '0')) : '0.00';
                $recargo = Dinero::esPositivo($porcentaje) ? Dinero::prorratear($p['importe'], $porcentaje, '100') : '0.00';
                $total = Dinero::sumar($p['importe'], $recargo);
                $nombreMedio = MedioPago::nombre($p['medio']);

                $cargoRecargo = null;
                if (Dinero::esPositivo($recargo)) {
                    $cargoRecargo = CuentaCorriente::registrar($orden->cliente, [
                        'tipo' => 'cargo', 'importe' => $recargo,
                        'concepto' => "Recargo {$nombreMedio} ".self::porcentajeTexto($porcentaje)." {$orden->numero}",
                        'observaciones' => 'Sobre '.Dinero::formatear($p['importe']),
                    ], $usuario, $orden);
                }
                $movimiento = CuentaCorriente::registrarIngreso($orden->cliente, $total, $concepto,
                    'Medio: '.$nombreMedio.(Dinero::esPositivo($recargo) ? ' (incluye recargo '.Dinero::formatear($recargo).')' : '').(isset($p['nota']) ? ". {$p['nota']}" : ''), $usuario, $orden);
                Caja::registrar([
                    'tipo' => 'cobro_orden', 'importe' => $total, 'medio' => $p['medio'], 'concepto' => $concepto,
                    'origen' => $orden, 'referencia' => $movimiento, 'cliente_movimiento_id' => $movimiento->id, 'operacion' => $operacion,
                    'observaciones' => $p['nota'] ?? null, 'cuenta_financiera_id' => $p['cuenta_financiera_id'] ?? null, 'llegada' => $p['llegada'] ?? null,
                ], $usuario);
                EventosNegocio::pagoRegistrado($orden, $total, $p['medio'], $usuario);
                if (! $migrada) {
                    continue;
                }
                $registrados[] = OrdenPago::create([
                    'orden_id' => $orden->id, 'tipo' => $tipo, 'medio' => $p['medio'], 'importe' => $p['importe'],
                    'recargo_porcentaje' => $porcentaje, 'recargo_importe' => $recargo, 'total_cobrado' => $total, 'operacion' => $operacion,
                    'cliente_movimiento_id' => $movimiento->id, 'recargo_movimiento_id' => $cargoRecargo?->id, 'user_id' => $usuario->id,
                    'fecha' => now(), 'observaciones' => ($o = trim(trim((string) $observaciones).' '.($p['nota'] ?? ''))) !== '' ? mb_substr($o, 0, 255) : null,
                    'token' => $token !== null ? $token.($i > 0 ? ':'.$i : '') : null,
                ]);
            }

            if ($reparto['a_cuenta'] !== []) {
                Excedente::acreditar($orden->cliente, $reparto['a_cuenta'], "Orden {$orden->numero}", $usuario, $orden, $operacion);
            }

            return $registrados;
        });
    }

    /**
     * Pago con la billetera del cliente: no más que la billetera; si sobra, solo «usar menos billetera» o vuelto.
     *
     * @param  list<array{medio: string, importe: string}>  $lista
     */
    private static function exigirBilletera(OrdenReparacion $orden, array $lista, string $suma, string $saldoOrden, bool $migrada, ?string $excedente): void
    {
        $usa = array_reduce(array_filter($lista, fn ($p) => $p['medio'] === RegistroVentas::MEDIO_SALDO), fn ($s, $p) => Dinero::sumar($s, $p['importe']), '0.00');
        if (! Dinero::esPositivo($usa)) {
            return;
        }
        if (! $migrada || $orden->cliente === null) {
            throw ValidationException::withMessages(['importe' => 'La billetera del cliente no se puede usar en esta orden.']);
        }
        // Pago de más con billetera: o se usa menos billetera o se da vuelto (Excedente::repartir lo aplica).
        if (Dinero::comparar($suma, $saldoOrden) > 0 && ! in_array($excedente, [Excedente::MENOS_BILLETERA, Excedente::VUELTO], true)) {
            throw ValidationException::withMessages(['importe' => 'El pago supera el saldo de la orden ('.Dinero::formatear($saldoOrden).'): elegí usar menos de la billetera o dar el vuelto.']);
        }
        // Con el cliente bloqueado: dos pagos a la vez no usan la misma plata.
        Cliente::query()->whereKey($orden->cliente_id)->lockForUpdate()->first();
        $disponible = Billetera::disponible($orden->cliente_id);
        if (Dinero::comparar($usa, $disponible) > 0) {
            throw ValidationException::withMessages(['importe' => 'El cliente tiene '.Dinero::formatear($disponible).' en su billetera.']);
        }
    }

    /**
     * Par «aplicacion» como en las ventas (RegistroVentas::aplicarCredito): + en la orden (la da por pagada) y − en el
     * pago (consume la billetera). No pasa por la caja ni lleva recargo.
     */
    private static function pagarConBilletera(OrdenReparacion $orden, string $tipo, string $importe, User $usuario, ?string $operacion, ?string $observaciones, ?string $token): OrdenPago
    {
        $mas = CuentaCorriente::aplicacion($orden->cliente, $importe, 1, "Billetera aplicada a la orden {$orden->numero}", $usuario, $orden);
        $pago = OrdenPago::create([
            'orden_id' => $orden->id, 'tipo' => $tipo, 'medio' => RegistroVentas::MEDIO_SALDO, 'importe' => $importe,
            'recargo_porcentaje' => '0.00', 'recargo_importe' => '0.00', 'total_cobrado' => $importe, 'operacion' => $operacion,
            'cliente_movimiento_id' => $mas->id, 'recargo_movimiento_id' => null, 'user_id' => $usuario->id,
            'fecha' => now(), 'observaciones' => ($o = trim((string) $observaciones)) !== '' ? mb_substr($o, 0, 255) : null, 'token' => $token,
        ]);
        CuentaCorriente::aplicacion($orden->cliente, $importe, -1, "Billetera: usada en la orden {$orden->numero}", $usuario, $pago);
        EventosNegocio::pagoRegistrado($orden, $importe, RegistroVentas::MEDIO_SALDO, $usuario);

        return $pago;
    }

    /** ¿Se puede corregir el precio al entregar? Con el precio ya aprobado y sin un reingreso por garantía abierto. */
    public static function corregible(OrdenReparacion $orden, User $usuario): bool
    {
        return $usuario->can('ordenes.cobrar') && $usuario->can('cotizaciones.aprobar')
            && Dinero::esPositivo(self::resumen($orden)['cargado_base']) && Reingresos::abierto($orden) === null;
    }

    /**
     * «Corrección de costo» al entregar: lo cobrado de más sube el precio de la orden con un cargo en la cuenta corriente,
     * así el importe final, el saldo y el asiento del servicio salen por el precio nuevo.
     *
     * @param  array<string, mixed>  $resumen
     */
    private static function corregirPrecio(OrdenReparacion $orden, array $resumen, string $diferencia, User $usuario): void
    {
        if (! self::corregible($orden, $usuario)) {
            throw ValidationException::withMessages(['excedente' => Dinero::esPositivo($resumen['cargado_base'])
                ? 'No se puede corregir el precio en esta entrega: hace falta permiso para cobrar y aprobar cotizaciones, y no se hace en un reingreso por garantía.'
                : 'La orden todavía no tiene un precio aprobado para corregir.']);
        }
        $nuevo = Dinero::formatear(Dinero::sumar($resumen['total'], $diferencia));
        $texto = 'Precio corregido al entregar: de '.Dinero::formatear($resumen['total'])." a {$nuevo}";
        CuentaCorriente::registrar($orden->cliente, ['tipo' => 'cargo', 'importe' => $diferencia, 'concepto' => "Corrección de precio {$orden->numero}", 'observaciones' => $texto], $usuario, $orden);
        RegistroActividad::registrar('ordenes', 'precio_corregido', 'comercial', 'Precio corregido al entregar', ['descripcion' => "{$orden->numero} — {$texto}", 'sujeto' => $orden, 'usuario' => $usuario]);
    }

    /**
     * Total, seña, pagado, saldo, recargos, detalle por medio e historial de una orden.
     *
     * @return array<string, mixed>
     */
    public static function resumen(OrdenReparacion $orden): array
    {
        $t = CuentaCorriente::totalesDeOrigen($orden);
        $pagos = ! Correcciones::migrada() ? collect() : OrdenPago::query()->with('usuario:id,name')->where('orden_id', $orden->id)
            // Un cobro cuyo movimiento se revirtió (por ejemplo, desde el MODO AVATAR) ya no cuenta ni figura en el detalle.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cliente_movimientos as r')->whereColumn('r.movimiento_revertido_id', 'orden_pagos.cliente_movimiento_id'))
            ->orderBy('fecha')->orderBy('id')->get();
        $recargos = $pagos->reduce(fn ($s, OrdenPago $p) => Dinero::sumar($s, Dinero::normalizar($p->getRawOriginal('recargo_importe'))), '0.00');
        // Lo cargado y lo pagado sin los recargos (el recargo se cobra junto con su pago).
        $cargadoBase = Dinero::restar($t['cargado'], $recargos);
        $pagadoBase = Dinero::restar($t['pagado'], $recargos);
        [$total, $origen] = self::referencia($orden, $cargadoBase);
        $saldo = $total === null ? null : (Dinero::comparar($total, $pagadoBase) > 0 ? Dinero::restar($total, $pagadoBase) : '0.00');
        $detallados = $pagos->reduce(fn ($s, OrdenPago $p) => Dinero::sumar($s, Dinero::normalizar($p->getRawOriginal('importe'))), '0.00');

        return [
            'total' => $total,
            'total_origen' => $origen,
            'cargado_base' => $cargadoBase,
            'senado' => $pagos->where('tipo', 'sena')->reduce(fn ($s, OrdenPago $p) => Dinero::sumar($s, Dinero::normalizar($p->getRawOriginal('importe'))), '0.00'),
            'pagado' => $pagadoBase,
            'saldo' => $saldo,
            'a_favor' => $total !== null && Dinero::comparar($pagadoBase, $total) > 0 ? Dinero::restar($pagadoBase, $total) : '0.00',
            'recargos' => $recargos,
            'total_cobrado' => $t['pagado'],
            // Pagos registrados antes de este libro (sin medio ni recargo detallado): se informan aparte.
            'anteriores_sin_detalle' => Dinero::comparar($pagadoBase, $detallados) > 0 ? Dinero::restar($pagadoBase, $detallados) : '0.00',
            'por_medio' => $pagos->groupBy('medio')->map(fn ($g, $medio) => [
                'medio' => $medio, 'texto' => MedioPago::nombre($medio), 'cantidad' => $g->count(),
                'importe' => $g->reduce(fn ($s, $p) => Dinero::sumar($s, Dinero::normalizar($p->getRawOriginal('importe'))), '0.00'),
                'recargo' => $g->reduce(fn ($s, $p) => Dinero::sumar($s, Dinero::normalizar($p->getRawOriginal('recargo_importe'))), '0.00'),
                'total' => $g->reduce(fn ($s, $p) => Dinero::sumar($s, Dinero::normalizar($p->getRawOriginal('total_cobrado'))), '0.00'),
            ])->values()->all(),
            'historial' => $pagos->map(fn (OrdenPago $p) => [
                'id' => $p->id, 'tipo' => $p->tipo, 'tipo_texto' => OrdenPago::TIPOS[$p->tipo] ?? $p->tipo,
                'medio' => MedioPago::nombre($p->medio), 'importe' => Dinero::normalizar($p->getRawOriginal('importe')),
                'recargo_porcentaje' => Dinero::normalizar($p->getRawOriginal('recargo_porcentaje')),
                'recargo' => Dinero::normalizar($p->getRawOriginal('recargo_importe')), 'total' => Dinero::normalizar($p->getRawOriginal('total_cobrado')),
                'recibio' => $p->usuario?->name, 'fecha' => $p->fecha->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                'observaciones' => $p->observaciones,
            ])->values()->all(),
            'tipo_sugerido' => Dinero::esPositivo($cargadoBase) ? 'pago' : 'sena',
        ];
    }

    /** Recargo de un importe con un medio (para mostrar antes de confirmar). */
    public static function recargoDe(string $medio, string $importe): array
    {
        $porcentaje = ! Correcciones::migrada() ? '0.00' : Dinero::normalizar((string) (MedioPago::query()->where('clave', $medio)->value('recargo_porcentaje') ?? '0'));
        $recargo = Dinero::esPositivo($porcentaje) ? Dinero::prorratear($importe, $porcentaje, '100') : '0.00';

        return ['porcentaje' => $porcentaje, 'recargo' => $recargo, 'total' => Dinero::sumar($importe, $recargo)];
    }

    /**
     * Total de referencia de la orden y de dónde sale.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function referencia(OrdenReparacion $orden, string $cargadoBase): array
    {
        if (Dinero::esPositivo($cargadoBase)) {
            return [$cargadoBase, 'Importe aprobado'];
        }
        $vigente = OrdenCotizacion::query()->where('orden_id', $orden->id)->whereIn('estado', ['borrador', 'enviada', 'pendiente'])
            ->orderByDesc('version')->orderByDesc('id')->first();
        if ($vigente && Dinero::esPositivo(Dinero::normalizar($vigente->getRawOriginal('total')))) {
            return [Dinero::normalizar($vigente->getRawOriginal('total')), "Cotización v{$vigente->version}"];
        }
        $importe = fn (string $campo) => $orden->getRawOriginal($campo) !== null ? Dinero::normalizar((string) $orden->getRawOriginal($campo)) : null;
        $precio = match ($orden->precio_modalidad) {
            'fijo' => $importe('precio_desde'),
            'rango', 'maximo' => $importe('precio_hasta'),
            default => null,
        };
        if ($precio !== null && Dinero::esPositivo($precio)) {
            return [$precio, $orden->precio_modalidad === 'fijo' ? 'Precio informado' : 'Precio máximo informado'];
        }
        $previa = $importe('autorizacion_previa_importe');
        if ($previa !== null && Dinero::esPositivo($previa)) {
            return [$previa, 'Autorización previa'];
        }

        return [null, null];
    }

    private static function porcentajeTexto(string $porcentaje): string
    {
        return rtrim(rtrim(str_replace('.', ',', $porcentaje), '0'), ',').'%';
    }
}
