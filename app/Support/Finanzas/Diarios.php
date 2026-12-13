<?php

namespace App\Support\Finanzas;

/**
 * Diarios contables (plan maestro económico, etapa 0). El diario dice DE QUÉ área viene un
 * asiento; el «tipo» (automático, manual, reversión) dice CÓMO se generó. Se deduce del
 * origen del asiento, así que los asientos anteriores a la migración (diario NULL) se
 * clasifican igual al consultarlos.
 *
 * La línea de negocio es una dimensión analítica de las líneas de venta y de servicio; el
 * resto de los asientos queda sin clasificar hasta que se defina cómo (etapa 6).
 */
final class Diarios
{
    public const VENTAS = 'ventas';

    public const COMPRAS = 'compras';

    public const TESORERIA = 'tesoreria';

    public const VARIOS = 'varios';

    /** Reservado para el asiento de apertura con los saldos iniciales (hito de puesta en marcha). */
    public const APERTURA = 'apertura';

    public const NOMBRES = [
        self::VENTAS => 'Ventas y servicios', self::COMPRAS => 'Compras', self::TESORERIA => 'Tesorería',
        self::VARIOS => 'Varios', self::APERTURA => 'Apertura',
    ];

    public const LINEA_VENTA = 'venta';

    public const LINEA_SERVICIO = 'servicio';

    /** prefijo del origen_clave => [diario, línea de negocio] */
    private const POR_PREFIJO = [
        'venta' => [self::VENTAS, self::LINEA_VENTA], 'cmv_venta' => [self::VENTAS, self::LINEA_VENTA],
        'venta_anulada' => [self::VENTAS, self::LINEA_VENTA], 'cmv_anulada' => [self::VENTAS, self::LINEA_VENTA],
        'venta_devolucion' => [self::VENTAS, self::LINEA_VENTA], 'cmv_devolucion' => [self::VENTAS, self::LINEA_VENTA],
        'cmv_devolucion_detalle' => [self::VENTAS, self::LINEA_VENTA], 'correccion_cmv_devolucion_detalle' => [self::VENTAS, self::LINEA_VENTA],
        'avatar_venta' => [self::VENTAS, self::LINEA_VENTA], 'avatar_venta_anulada' => [self::VENTAS, self::LINEA_VENTA],
        'entrega' => [self::VENTAS, self::LINEA_SERVICIO], 'cmv_orden' => [self::VENTAS, self::LINEA_SERVICIO],
        'avatar_orden' => [self::VENTAS, self::LINEA_SERVICIO], 'avatar_orden_anulada' => [self::VENTAS, self::LINEA_SERVICIO],
        'proveedor' => [self::COMPRAS, null],
        'caja' => [self::TESORERIA, null], 'transferencia' => [self::TESORERIA, null], 'transferencia_rev' => [self::TESORERIA, null],
        'acreditacion' => [self::TESORERIA, null], 'acreditacion_rev' => [self::TESORERIA, null],
        'cc_manual' => [self::VARIOS, null], 'apertura' => [self::APERTURA, null],
    ];

    public static function prefijo(?string $origenClave): ?string
    {
        return $origenClave === null || $origenClave === '' ? null : explode(':', $origenClave, 2)[0];
    }

    /** Diario de un asiento según su origen; los manuales y los desconocidos van a «varios». */
    public static function de(?string $origenClave): string
    {
        return self::POR_PREFIJO[self::prefijo($origenClave)][0] ?? self::VARIOS;
    }

    /** Línea de negocio que corresponde a las líneas de un asiento con ese origen (null = sin clasificar). */
    public static function lineaNegocio(?string $origenClave): ?string
    {
        return self::POR_PREFIJO[self::prefijo($origenClave)][1] ?? null;
    }
}
