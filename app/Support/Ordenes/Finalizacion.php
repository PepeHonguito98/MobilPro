<?php

namespace App\Support\Ordenes;

use App\Models\OrdenCotizacion;
use App\Models\OrdenReparacion;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Correcciones;

/**
 * Requisitos de las tres acciones separadas del taller (correcciones funcionales):
 *
 * - Orden lista: checklist de control de calidad aprobado en la vuelta actual y datos del
 *   equipo verificados por un técnico. Pasa a «Listo para retirar».
 * - Sin reparación: exige un motivo (queda con usuario, fecha y observaciones en el historial).
 * - Cotizar (marcar la cotización como enviada / pendiente, que pasa la orden a «Cotizado»):
 *   modelo confirmado, diagnóstico técnico y una cotización con conceptos e importe mayor a cero.
 *
 * Presupuestar (preparar la cotización en borrador), Cotizar, Cotizado (esperando la respuesta
 * del cliente), Orden lista y Sin reparación siguen siendo pasos distintos. Las reglas se
 * validan en el servidor (FlujoOrden, Cotizaciones) y acá se arman los pendientes que la
 * pantalla muestra junto a cada botón.
 */
final class Finalizacion
{
    public const MINIMO_MOTIVO = 10;

    /** @return list<string> lo que falta para «Orden lista» (vacío = se puede). */
    public static function pendientesLista(OrdenReparacion $orden): array
    {
        if (! Correcciones::migrada()) {
            return [];
        }
        $faltan = [];
        if (! in_array($orden->estado, ['en_reparacion', 'en_control_calidad'], true)) {
            $faltan[] = 'La orden tiene que estar en reparación o en control de calidad.';
        }
        if (! VerificacionEquipo::verificado($orden)) {
            $faltan[] = 'Un técnico tiene que verificar los datos del equipo (marca, modelo, versión e identificadores).';
        }
        if ($orden->estado === 'en_reparacion') {
            $faltan[] = 'Completá el checklist de control de calidad.';
        } elseif ($orden->estado === 'en_control_calidad' && ($b = ControlCalidad::bloqueoLista($orden)) !== null) {
            $faltan[] = $b;
        }

        return $faltan;
    }

    /** @return list<string> lo que falta para cotizar (vacío = se puede). */
    public static function pendientesCotizar(OrdenReparacion $orden, ?OrdenCotizacion $cotizacion = null): array
    {
        if (! Correcciones::migrada()) {
            return [];
        }
        $faltan = [];
        if (! VerificacionEquipo::verificado($orden)) {
            $faltan[] = 'Confirmá el modelo del equipo (verificación técnica).';
        }
        if (! $orden->diagnosticos()->exists()) {
            $faltan[] = 'Registrá el diagnóstico técnico.';
        }
        $cotizacion ??= $orden->cotizaciones()->whereIn('estado', ['borrador', 'enviada', 'pendiente'])->latest('id')->first();
        if ($cotizacion === null) {
            $faltan[] = 'Prepará la cotización (presupuesto) con sus conceptos.';
        } else {
            if ($cotizacion->detalles()->doesntExist()) {
                $faltan[] = 'La cotización no tiene conceptos.';
            }
            if (! Dinero::esPositivo(Dinero::normalizar((string) $cotizacion->getRawOriginal('total')))) {
                $faltan[] = 'La cotización tiene que tener un importe mayor a cero.';
            }
        }

        return $faltan;
    }

    /** null si el motivo alcanza; si no, el mensaje. */
    public static function errorMotivoSinReparacion(?string $motivo): ?string
    {
        return mb_strlen(trim((string) $motivo)) < self::MINIMO_MOTIVO
            ? 'Para marcar «Sin reparación» escribí el motivo (al menos '.self::MINIMO_MOTIVO.' caracteres).'
            : null;
    }

    /** @return array{lista: list<string>, cotizar: list<string>, sin_reparacion_posible: bool} */
    public static function paraMostrar(OrdenReparacion $orden): array
    {
        return [
            'lista' => self::pendientesLista($orden),
            'cotizar' => self::pendientesCotizar($orden),
            'sin_reparacion_posible' => in_array('sin_reparacion', OrdenReparacion::TRANSICIONES[$orden->estado] ?? [], true),
        ];
    }
}
