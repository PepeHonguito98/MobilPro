<?php

namespace App\Support\Actividad;

use App\Models\Cliente;
use App\Models\MedioPago;
use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Clientes\Dinero;

/**
 * Eventos de negocio (etapa 14). Cada método lo llama el servicio que hace la operación,
 * dentro de su transacción. Los textos no llevan datos sensibles.
 */
final class EventosNegocio
{
    public static function ordenCreada(OrdenReparacion $orden, User $usuario): void
    {
        RegistroActividad::registrar('ordenes', 'orden_creada', 'info', 'Nueva orden recibida', [
            'descripcion' => "{$orden->numero} — ".$orden->nombreEquipo(), 'sujeto' => $orden, 'usuario' => $usuario,
        ]);
    }

    public static function estadoCambiado(OrdenReparacion $orden, ?string $anterior, string $nuevo, User $usuario): void
    {
        $texto = OrdenReparacion::ESTADOS[$nuevo] ?? $nuevo;
        [$titulo, $nivel] = match ($nuevo) {
            'en_diagnostico' => ['Un técnico tomó una orden', 'info'],
            'esperando_aprobacion' => ['Cotización pendiente de aprobación', 'atencion'],
            'en_reparacion' => ['Un técnico comenzó una reparación', 'info'],
            'esperando_repuesto' => ['Orden esperando repuesto', 'atencion'],
            'en_control_calidad' => ['Reparación terminada: control de calidad', 'info'],
            'listo_para_retirar' => ['Orden lista para retirar', 'atencion'],
            'entregado' => ['Equipo entregado al cliente', 'comercial'],
            'sin_reparacion' => ['Orden cerrada sin reparación', 'info'],
            'cancelado' => ['Orden cancelada', 'advertencia'],
            'abandonada' => ['Orden abandonada', 'info'],
            default => ['La orden cambió de estado', 'info'],
        };
        $base = "orden:{$orden->id}";
        // Las alertas de una orden se liberan cuando la orden sigue su curso.
        if ($nuevo !== 'esperando_aprobacion') {
            RegistroActividad::resolver("aprobacion:{$base}");
        }
        if ($nuevo !== 'listo_para_retirar') {
            RegistroActividad::resolver("retirar:{$base}");
        }
        if ($nuevo !== 'esperando_repuesto') {
            RegistroActividad::resolver("repuesto:{$base}");
        }
        $clave = match ($nuevo) {
            'esperando_aprobacion' => "aprobacion:{$base}",
            'listo_para_retirar' => "retirar:{$base}",
            'esperando_repuesto' => "repuesto:{$base}",
            default => null,
        };

        RegistroActividad::registrar('ordenes', 'orden_estado', $nivel, $titulo, [
            'descripcion' => "{$orden->numero} — ".($anterior ? (OrdenReparacion::ESTADOS[$anterior] ?? $anterior).' → ' : '').$texto,
            'sujeto' => $orden, 'usuario' => $usuario, 'clave' => $clave,
        ]);
    }

    public static function cotizacionDecidida(OrdenCotizacion $cotizacion, OrdenReparacion $orden, bool $aprobada, User $usuario): void
    {
        RegistroActividad::resolver("aprobacion:orden:{$orden->id}");
        RegistroActividad::registrar('ordenes', $aprobada ? 'cotizacion_aprobada' : 'cotizacion_rechazada', $aprobada ? 'comercial' : 'info',
            $aprobada ? 'El cliente aprobó la cotización' : 'El cliente rechazó la cotización', [
                'descripcion' => "{$orden->numero} — v{$cotizacion->version}: ".Dinero::formatear(Dinero::normalizar($cotizacion->getRawOriginal('total'))),
                'sujeto' => $orden, 'usuario' => $usuario,
            ]);
    }

    public static function ventaRegistrada(Venta $venta, User $usuario): void
    {
        $venta->loadMissing('detalles');
        $productos = $venta->detalles->count();
        RegistroActividad::registrar('ventas', 'venta_registrada', 'comercial', 'Venta registrada', [
            'descripcion' => "{$venta->numero} — {$productos} ".($productos === 1 ? 'producto' : 'productos').' — '.Dinero::formatear(Dinero::normalizar($venta->getRawOriginal('total'))),
            'sujeto' => $venta, 'usuario' => $usuario,
        ]);
    }

    public static function ventaAnulada(Venta $venta, User $usuario): void
    {
        RegistroActividad::registrar('ventas', 'venta_anulada', 'advertencia', 'Venta anulada', [
            'descripcion' => $venta->numero, 'sujeto' => $venta, 'usuario' => $usuario,
        ]);
    }

    public static function ventaDevolucion(Venta $venta, User $usuario): void
    {
        RegistroActividad::registrar('ventas', 'venta_devolucion', 'advertencia', 'Devolución de una venta', [
            'descripcion' => $venta->numero, 'sujeto' => $venta, 'usuario' => $usuario,
        ]);
    }

    /** Pago de una venta o de una orden. */
    public static function pagoRegistrado(Venta|OrdenReparacion $origen, string $importe, string $medio, User $usuario): void
    {
        RegistroActividad::registrar($origen instanceof Venta ? 'ventas' : 'ordenes', 'pago_registrado', 'comercial', 'Pago registrado', [
            'descripcion' => "{$origen->numero} — ".Dinero::formatear(Dinero::normalizar($importe)).' ('.MedioPago::nombre($medio).')',
            'sujeto' => $origen, 'usuario' => $usuario,
        ]);
    }

    public static function clienteCreado(Cliente $cliente, ?User $usuario): void
    {
        RegistroActividad::registrar('clientes', 'cliente_creado', 'info', 'Nuevo cliente', [
            'descripcion' => $cliente->nombreCompleto(), 'sujeto' => $cliente, 'usuario' => $usuario,
        ]);
    }
}
