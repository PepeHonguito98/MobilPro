<?php

namespace App\Support\Ordenes;

use App\Models\OrdenReparacion;

/**
 * Mensaje para avisarle al cliente que su equipo está listo para retirar (reparado o sin
 * reparación). Lo usa «Enviar por WhatsApp» de la ficha mientras la orden está en uno de esos
 * estados; en los demás se sigue enviando el comprobante de recepción como siempre.
 *
 * Solo usa datos reales de la orden: un dato vacío se omite, nunca se inventa. No incluye
 * importes, PIN, contraseñas, diagnósticos internos ni datos del técnico.
 */
final class MensajeRetiro
{
    /** Estados en los que el equipo espera que el cliente lo retire. */
    public const ESTADOS = ['listo_para_retirar', 'sin_reparacion'];

    public static function corresponde(OrdenReparacion $orden): bool
    {
        return in_array($orden->estado, self::ESTADOS, true);
    }

    /** Texto del mensaje, o null si la orden no está lista para retirar. */
    public static function texto(OrdenReparacion $orden, string $negocio): ?string
    {
        if (! self::corresponde($orden)) {
            return null;
        }
        $limpio = fn (?string $v) => ($v = trim(preg_replace('/\s+/u', ' ', (string) $v))) === '' ? null : rtrim($v, '.');

        $cliente = $limpio($orden->cliente_snapshot['nombre'] ?? $orden->cliente?->nombreCompleto());
        // Marca y modelo del ingreso (o el equipo no catalogado que se escribió); nunca el texto genérico.
        $s = $orden->equipo_snapshot ?? [];
        $equipo = trim(($s['marca'] ?? '').($s['modelo'] ?? '')) !== '' || filled($orden->equipo_no_catalogado) ? $limpio($orden->nombreEquipo()) : null;
        $falla = $limpio($orden->falla_declarada);
        $trabajo = $limpio($orden->reparacion_trabajo);
        if ($trabajo !== null && mb_strtolower($trabajo) === mb_strtolower(TrabajoTecnico::PREFIJO_NO_REPARADA)) {
            $trabajo = null; // texto automático, sin detalle real
        }
        $reparada = $orden->estado === 'listo_para_retirar';

        $sujeto = "su orden {$orden->numero}"
            .($equipo !== null ? ", correspondiente a su equipo {$equipo}" : '')
            .($falla !== null ? ", ingresado por «{$falla}»" : '');

        $lineas = [
            $cliente !== null ? "Hola, Sr./Sra. {$cliente}." : 'Hola.',
            '',
            "Le informamos que {$sujeto}, ya se encuentra lista para retirar.",
            '',
            $reparada ? 'Estado: reparado.' : 'Estado: sin reparación.',
            $trabajo !== null ? ($reparada ? "Trabajo realizado: {$trabajo}." : "Detalle: {$trabajo}.") : null,
            $reparada
                ? 'El equipo fue reparado y está disponible en nuestro local. Puede pasar a retirarlo cuando quiera.'
                : 'El equipo no pudo ser reparado y está disponible en nuestro local. Puede pasar a retirarlo cuando quiera.',
            '',
            trim($negocio) !== '' ? "Muchas gracias por confiar en {$negocio}." : 'Muchas gracias por su confianza.',
        ];

        return implode("\n", array_filter($lineas, fn ($l) => $l !== null));
    }
}
