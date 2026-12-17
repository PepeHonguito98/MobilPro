<?php

namespace App\Support\Ordenes;

use App\Models\ClienteMovimiento;
use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\EventosNegocio;
use App\Support\Avatar\Importes;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Notificaciones\Notificaciones;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cotizaciones de una orden, por versiones.
 *
 * - Solo el borrador se edita. Los importes los calcula Laravel con BCMath.
 * - Al aprobarse, se registra UN cargo en la cuenta corriente del cliente (origen = la
 *   orden) por el importe autorizado; el id queda en cargo_movimiento_id (no se duplica).
 * - Una cotización aprobada no se sobrescribe: «nueva versión» crea un borrador que la
 *   reemplaza; al aprobarse la nueva, la anterior queda «reemplazada» y su cargo se revierte.
 * - Una cotización sin aprobar nunca genera deuda.
 */
final class Cotizaciones
{
    /**
     * @param  array{lineas: array, descuento?: ?string, sena?: ?string, fecha: string, vencimiento?: ?string, observaciones?: ?string}  $datos
     */
    public static function guardarBorrador(OrdenReparacion $orden, ?OrdenCotizacion $cotizacion, array $datos, User $usuario): OrdenCotizacion
    {
        if ($orden->estado === 'abandonada') {
            throw ValidationException::withMessages(['lineas' => 'La orden está abandonada: hay que recuperarla antes de cotizar.']);
        }
        if (in_array($orden->estado, ['entregado', 'cancelado'], true)) {
            throw ValidationException::withMessages(['lineas' => 'La orden está cerrada: no se puede cotizar.']);
        }

        return DB::transaction(function () use ($orden, $cotizacion, $datos, $usuario) {
            OrdenReparacion::query()->whereKey($orden->id)->lockForUpdate()->first(['id']);
            if ($cotizacion !== null && OrdenCotizacion::query()->lockForUpdate()->findOrFail($cotizacion->id)->estado !== 'borrador') {
                throw ValidationException::withMessages(['lineas' => 'Solo se edita una cotización en borrador. Para cambiar una aprobada, creá una versión nueva.']);
            }
            // Una sola cotización sin respuesta por vez (otra aprobada puede convivir: trabajo adicional).
            if ($cotizacion === null && $orden->cotizaciones()->whereIn('estado', ['borrador', 'enviada', 'pendiente'])->exists()) {
                throw ValidationException::withMessages(['lineas' => 'Ya hay una cotización sin respuesta del cliente: editá esa o registrá su respuesta.']);
            }

            $lineas = [];
            $subtotal = '0.00';
            foreach ($datos['lineas'] as $l) {
                $importe = Dinero::multiplicar($l['cantidad'], $l['precio_unitario']);
                $subtotal = Dinero::sumar($subtotal, $importe);
                $lineas[] = ['tipo' => $l['tipo'], 'descripcion' => $l['descripcion'], 'cantidad' => $l['cantidad'], 'precio_unitario' => $l['precio_unitario'], 'subtotal' => $importe];
            }
            $descuento = $datos['descuento'] ?? '0.00';
            if (Dinero::comparar($descuento, $subtotal) > 0) {
                throw ValidationException::withMessages(['descuento' => 'El descuento no puede superar el subtotal.']);
            }
            $total = Dinero::restar($subtotal, $descuento);
            $sena = $datos['sena'] ?? '0.00';
            if (Dinero::comparar($sena, $total) > 0) {
                throw ValidationException::withMessages(['sena' => 'La seña no puede superar el total.']);
            }

            $valores = [
                'fecha' => $datos['fecha'],
                'vencimiento' => $datos['vencimiento'] ?? null,
                'observaciones' => $datos['observaciones'] ?? null,
                'subtotal' => $subtotal,
                'descuento' => $descuento,
                'total' => $total,
                'sena' => $sena,
                'user_id' => $usuario->id,
            ];
            if ($cotizacion === null) {
                $cotizacion = $orden->cotizaciones()->create($valores + [
                    'version' => (int) $orden->cotizaciones()->max('version') + 1,
                    'estado' => 'borrador',
                    'reemplaza_id' => $datos['reemplaza_id'] ?? null,
                ]);
            } else {
                $cotizacion->update($valores);
                $cotizacion->detalles()->delete();
            }
            $cotizacion->detalles()->createMany($lineas);

            return $cotizacion;
        });
    }

    /**
     * Borrador → enviada al cliente → pendiente de aprobación. Etapa 15: la orden pasa sola
     * a «Cotizado» (esperando aprobación) si el ciclo lo permite.
     */
    public static function marcar(OrdenCotizacion $cotizacion, string $estado, ?User $usuario = null): void
    {
        $validos = ['enviada' => ['borrador'], 'pendiente' => ['borrador', 'enviada']];
        if (! isset($validos[$estado])) {
            throw ValidationException::withMessages(['cotizacion' => 'Ese cambio no corresponde al estado de la cotización.']);
        }
        DB::transaction(function () use ($cotizacion, $estado, $usuario, $validos) {
            // Mismo orden de bloqueo que guardarBorrador (orden y luego cotización). El estado se
            // valida sobre la fila bloqueada: el objeto del llamador puede estar desactualizado.
            OrdenReparacion::query()->whereKey($cotizacion->orden_id)->lockForUpdate()->first(['id']);
            $fila = OrdenCotizacion::query()->lockForUpdate()->findOrFail($cotizacion->id);
            if (! in_array($fila->estado, $validos[$estado], true)) {
                throw ValidationException::withMessages(['cotizacion' => 'Ese cambio no corresponde al estado de la cotización.']);
            }
            if ($fila->detalles()->doesntExist()) {
                throw ValidationException::withMessages(['cotizacion' => 'La cotización no tiene conceptos.']);
            }
            // Correcciones funcionales: cotizar exige modelo confirmado, diagnóstico e importe.
            if (($orden = $fila->orden()->first()) !== null && ($faltan = Finalizacion::pendientesCotizar($orden, $fila)) !== []) {
                throw ValidationException::withMessages(['cotizacion' => 'Para cotizar falta: '.implode(' ', $faltan)]);
            }
            if ($fila->estado === 'borrador' && $orden !== null) {
                ClienteInformado::alCambiarPresupuesto($orden);
            }
            $fila->update(['estado' => $estado]);
            $actual = $orden?->estado;
            $puede = $actual !== null && $actual !== 'esperando_aprobacion' && in_array('esperando_aprobacion', array_merge(
                OrdenReparacion::TRANSICIONES[$actual] ?? [], FlujoOrden::TRANSICIONES_SISTEMA[$actual] ?? []), true);
            $quien = $usuario ?? $fila->usuario()->first();
            if ($puede && $quien !== null) {
                FlujoOrden::cambiar($orden, 'esperando_aprobacion', 'Cotización '.($estado === 'enviada' ? 'enviada al cliente' : 'pendiente de aprobación'), $quien, sistema: true);
            }
        });
        // El llamador puede seguir usando su objeto: se deja al día con la fila.
        $cotizacion->refresh();
    }

    /**
     * Respuesta del cliente. Aprobada: cargo en la cuenta corriente por el importe
     * autorizado (por defecto, el total). Rechazada: no genera movimientos. Le avisa al equipo
     * (notificación y Chat Global), salvo con $avisar en false.
     *
     * @param  array{decision: string, fecha: string, medio: string, importe_autorizado?: ?string, observaciones?: ?string}  $datos
     */
    public static function decidir(OrdenCotizacion $cotizacion, array $datos, User $usuario, bool $avisar = true): void
    {
        DB::transaction(function () use ($cotizacion, $datos, $usuario, $avisar) {
            // Mismo orden de bloqueo que guardarBorrador y marcar: la orden y después la cotización.
            $estadoOrden = OrdenReparacion::query()->whereKey($cotizacion->orden_id)->lockForUpdate()->value('estado');
            $cotizacion = OrdenCotizacion::query()->with('orden.cliente')->lockForUpdate()->findOrFail($cotizacion->id);
            if (! in_array($cotizacion->estado, ['borrador', 'enviada', 'pendiente'], true)) {
                throw ValidationException::withMessages(['decision' => 'Esta cotización ya tiene respuesta.']);
            }
            if ($cotizacion->detalles()->doesntExist()) {
                throw ValidationException::withMessages(['decision' => 'La cotización no tiene conceptos.']);
            }
            $orden = $cotizacion->orden;
            $aprobada = $datos['decision'] === 'aprobada';
            if ($aprobada && in_array($estadoOrden, ['entregado', 'cancelado', 'abandonada'], true)) {
                throw ValidationException::withMessages(['decision' => 'La orden está cerrada: aprobar la cotización le cargaría una deuda nueva al cliente.']);
            }
            $total = Dinero::normalizar($cotizacion->getRawOriginal('total'));
            $importe = $aprobada ? ($datos['importe_autorizado'] ?? $total) : null;
            if ($aprobada && (! Dinero::esPositivo($importe) || Dinero::comparar($importe, $total) > 0)) {
                throw ValidationException::withMessages(['importe_autorizado' => 'El importe autorizado tiene que ser mayor que cero y no superar el total cotizado.']);
            }

            $cotizacion->autorizacion()->create([
                'decision' => $datos['decision'],
                'fecha' => CuentaCorriente::fecha($datos['fecha']),
                'medio' => $datos['medio'],
                'user_id' => $usuario->id,
                'importe_autorizado' => $importe,
                'observaciones' => $datos['observaciones'] ?? null,
            ]);
            $cotizacion->update(['estado' => $datos['decision']]);
            EventosNegocio::cotizacionDecidida($cotizacion, $orden, $aprobada, $usuario);
            Pausas::llego($orden, 'cliente', $usuario); // si estaba en pausa esperando esta respuesta
            ClienteInformado::alCambiarPresupuesto($orden);
            if ($avisar) {
                Notificaciones::alResponderPresupuesto($orden, $aprobada, $datos['medio'], $usuario);
            }

            if (! $aprobada) {
                return;
            }
            $cargo = CuentaCorriente::registrar($orden->cliente, [
                'tipo' => 'cargo',
                'importe' => $importe,
                'concepto' => "Reparación {$orden->numero} (cotización v{$cotizacion->version})",
                'observaciones' => 'Aprobada por '.(OrdenCotizacion::MEDIOS_AUTORIZACION[$datos['medio']] ?? $datos['medio']),
            ], $usuario, $orden);
            $cotizacion->update(['cargo_movimiento_id' => $cargo->id]);

            // La versión que esta reemplaza deja de valer y su cargo se revierte.
            if ($cotizacion->reemplaza_id && ($anterior = OrdenCotizacion::query()->lockForUpdate()->find($cotizacion->reemplaza_id))) {
                $anterior->update(['estado' => 'reemplazada']);
                $cargoAnterior = $anterior->cargo_movimiento_id ? ClienteMovimiento::find($anterior->cargo_movimiento_id) : null;
                if ($cargoAnterior && ! $cargoAnterior->reversion()->exists()) {
                    // En la cuenta donde está: el cliente de la orden pudo cambiar (MODO AVATAR).
                    CuentaCorriente::revertir($cargoAnterior->cliente, $cargoAnterior, "Reemplazada por la cotización v{$cotizacion->version}", $usuario);
                    if ($cargoAnterior->cliente_id !== $orden->cliente_id) {
                        Importes::trasladarSaldo($orden, $usuario);
                    }
                }
            }
        });
    }

    /** Copia una cotización aprobada en un borrador nuevo que la reemplazará al aprobarse. */
    public static function nuevaVersion(OrdenCotizacion $cotizacion, User $usuario): OrdenCotizacion
    {
        if ($cotizacion->estado !== 'aprobada') {
            throw ValidationException::withMessages(['cotizacion' => 'Solo se crea una versión nueva de una cotización aprobada.']);
        }
        if (OrdenCotizacion::where('reemplaza_id', $cotizacion->id)->whereNotIn('estado', ['rechazada'])->exists()) {
            throw ValidationException::withMessages(['cotizacion' => 'Ya hay una versión nueva de esta cotización.']);
        }

        return self::guardarBorrador($cotizacion->orden, null, [
            'lineas' => $cotizacion->detalles->map(fn ($d) => [
                'tipo' => $d->tipo, 'descripcion' => $d->descripcion,
                'cantidad' => Dinero::normalizar($d->getRawOriginal('cantidad')), 'precio_unitario' => Dinero::normalizar($d->getRawOriginal('precio_unitario')),
            ])->all(),
            'descuento' => Dinero::normalizar($cotizacion->getRawOriginal('descuento')),
            'sena' => Dinero::normalizar($cotizacion->getRawOriginal('sena')),
            'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
            'observaciones' => "Nueva versión de la cotización v{$cotizacion->version}",
            'reemplaza_id' => $cotizacion->id,
        ], $usuario);
    }

    /** Suma de las cotizaciones aprobadas (vigentes) de la orden. */
    public static function totalAprobado(OrdenReparacion $orden): string
    {
        return $orden->cotizaciones()->where('estado', 'aprobada')->with('autorizacion')->get()
            ->reduce(fn ($suma, $c) => Dinero::sumar($suma, Dinero::normalizar($c->autorizacion?->getRawOriginal('importe_autorizado') ?? $c->getRawOriginal('total'))), '0.00');
    }
}
