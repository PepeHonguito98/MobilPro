<?php

namespace App\Support\Ordenes;

use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\EventosNegocio;
use App\Support\Actividad\RegistroActividad;
use App\Support\Esquema\Correcciones;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cambios de estado de una orden: solo transiciones válidas (OrdenReparacion::TRANSICIONES)
 * y siempre con historial (anterior, nuevo, usuario, fecha y observación).
 *
 * Reglas además del mapa:
 * - Esperando repuesto / pendiente de reparación / en reparación: hace falta una cotización
 *   aprobada o una autorización previa, y ninguna cotización esperando respuesta.
 * - Listo para retirar: control de calidad con al menos una prueba OK y ninguna con falla.
 * - Entregado: solo registrando la entrega (TallerOrden::entregar).
 * - Cotizado (esperando aprobación), etapa 15: lo maneja el sistema. Hace falta una
 *   cotización cargada (borrador, enviada o pendiente); al marcar una cotización como
 *   enviada o pendiente (Cotizaciones::marcar), la orden pasa sola, también desde
 *   «Pendiente» (recibido), que es un salto que solo hace el sistema.
 * Excepción administrativa: permite otro salto, con justificación obligatoria y marcada
 * en el historial (nunca a «entregado»).
 *
 * Correcciones funcionales (con la base actualizada):
 * - Listo para retirar («Orden lista»): checklist de control de calidad aprobado en la vuelta
 *   actual y datos del equipo verificados (ControlCalidad, VerificacionEquipo).
 * - Sin reparación: motivo obligatorio.
 * - Cotizado: modelo confirmado, diagnóstico y cotización con importe (Finalizacion).
 */
final class FlujoOrden
{
    /** Saltos que solo hace el sistema (etapa 15): de Pendiente a Cotizado al enviar la cotización. */
    public const TRANSICIONES_SISTEMA = [
        'recibido' => ['esperando_aprobacion'],
        'pendiente_diagnostico' => ['esperando_aprobacion'],
    ];

    public static function cambiar(OrdenReparacion $orden, string $nuevo, ?string $observacion, User $usuario, bool $excepcion = false, bool $sistema = false): void
    {
        DB::transaction(function () use ($orden, $nuevo, $observacion, $usuario, $excepcion, $sistema) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            $actual = $orden->estado;

            if (! array_key_exists($nuevo, OrdenReparacion::ESTADOS) || $nuevo === $actual) {
                throw ValidationException::withMessages(['estado' => 'Elegí un estado distinto del actual.']);
            }
            if ($nuevo === 'entregado') {
                throw ValidationException::withMessages(['estado' => 'Para entregar el equipo, registrá la entrega.']);
            }
            if ($actual === 'entregado') {
                throw ValidationException::withMessages(['estado' => 'La orden ya fue entregada.']);
            }

            if ($excepcion) {
                // Etapa 17A: saltar requisitos exige un permiso propio (solo Admin programador).
                if (! $sistema && ! $usuario->can('ordenes.excepciones')) {
                    throw ValidationException::withMessages(['excepcion' => 'No tenés permiso para usar excepciones administrativas.']);
                }
                if (mb_strlen(trim((string) $observacion)) < 10) {
                    throw ValidationException::withMessages(['observacion' => 'Una excepción administrativa necesita una justificación (al menos 10 caracteres).']);
                }
            } else {
                $validas = array_merge(OrdenReparacion::TRANSICIONES[$actual] ?? [], $sistema ? (self::TRANSICIONES_SISTEMA[$actual] ?? []) : []);
                if (! in_array($nuevo, $validas, true)) {
                    throw ValidationException::withMessages(['estado' => 'No se puede pasar de «'.OrdenReparacion::ESTADOS[$actual].'» a «'.OrdenReparacion::ESTADOS[$nuevo].'».']);
                }
                self::controlarRequisitos($orden, $nuevo);
            }
            if ($nuevo === 'sin_reparacion' && ($error = Finalizacion::errorMotivoSinReparacion($observacion)) !== null) {
                throw ValidationException::withMessages(['observacion' => $error]);
            }

            $orden->forceFill(['estado' => $nuevo])->save();
            $orden->historial()->create([
                'estado_anterior' => $actual,
                'estado_nuevo' => $nuevo,
                'user_id' => $usuario->id,
                'observacion' => $observacion !== null && trim($observacion) !== '' ? trim($observacion) : null,
                'excepcion' => $excepcion,
            ]);
            if ($excepcion && ! $sistema) {
                // Etapa 17A: toda excepción queda también en el centro de operaciones.
                RegistroActividad::registrar('ordenes', 'excepcion', 'advertencia', "Excepción administrativa en {$orden->numero}", [
                    'descripcion' => (OrdenReparacion::ESTADOS[$actual] ?? $actual).' → '.(OrdenReparacion::ESTADOS[$nuevo] ?? $nuevo).': '.trim((string) $observacion),
                    'sujeto' => $orden, 'usuario' => $usuario,
                ]);
            }
            CredencialesEquipo::eliminarAlCerrar($orden, $usuario, $nuevo);
            // Etapa 17D: si la orden sale del taller, se cierran los cronómetros que sigan corriendo.
            if (! in_array($nuevo, Tecnicos::ESTADOS_TOMABLES, true)) {
                Cronometro::cerrarDeOrden($orden);
            }
            // Correcciones funcionales: el reloj automático se detiene en las esperas y se reanuda al volver al trabajo.
            RelojOrden::alCambiarEstado($orden, $nuevo);
            EventosNegocio::estadoCambiado($orden, $actual, $nuevo, $usuario);
        });
    }

    /** Lo que se usa al registrar la entrega (sin pasar por el mapa de transiciones). */
    public static function marcarEntregada(OrdenReparacion $orden, User $usuario, ?string $observacion): void
    {
        $anterior = $orden->estado;
        $orden->forceFill(['estado' => 'entregado'])->save();
        $orden->historial()->create(['estado_anterior' => $anterior, 'estado_nuevo' => 'entregado', 'user_id' => $usuario->id, 'observacion' => $observacion]);
        CredencialesEquipo::eliminarAlCerrar($orden, $usuario, 'entregado');
        Cronometro::cerrarDeOrden($orden);
        RelojOrden::alCambiarEstado($orden, 'entregado');
        EventosNegocio::estadoCambiado($orden, $anterior, 'entregado', $usuario);
    }

    public static function tieneAutorizacion(OrdenReparacion $orden): bool
    {
        return $orden->autorizacion_previa_importe !== null || $orden->cotizaciones()->where('estado', 'aprobada')->exists();
    }

    /** Estados a los que se puede pasar ahora (para los botones de la ficha). */
    public static function disponibles(OrdenReparacion $orden): array
    {
        return collect(OrdenReparacion::TRANSICIONES[$orden->estado] ?? [])->map(function ($estado) use ($orden) {
            try {
                self::controlarRequisitos($orden, $estado);

                return ['estado' => $estado, 'texto' => OrdenReparacion::ESTADOS[$estado], 'bloqueo' => null];
            } catch (ValidationException $e) {
                return ['estado' => $estado, 'texto' => OrdenReparacion::ESTADOS[$estado], 'bloqueo' => collect($e->errors())->flatten()->first()];
            }
        })->values()->all();
    }

    private static function controlarRequisitos(OrdenReparacion $orden, string $nuevo): void
    {
        if (in_array($nuevo, OrdenReparacion::REQUIEREN_AUTORIZACION, true)) {
            if (! self::tieneAutorizacion($orden)) {
                throw ValidationException::withMessages(['estado' => 'Falta la aprobación del cliente: registrá una cotización aprobada o una autorización previa.']);
            }
            if ($orden->cotizaciones()->whereIn('estado', ['enviada', 'pendiente'])->exists()) {
                throw ValidationException::withMessages(['estado' => 'Hay una cotización esperando la respuesta del cliente.']);
            }
        }
        if ($nuevo === 'esperando_aprobacion' && $orden->cotizaciones()->whereIn('estado', ['borrador', 'enviada', 'pendiente'])->doesntExist()) {
            throw ValidationException::withMessages(['estado' => 'Para pasar a «Cotizado» cargá la cotización.']);
        }
        if ($nuevo === 'esperando_aprobacion' && ($faltan = Finalizacion::pendientesCotizar($orden)) !== []) {
            throw ValidationException::withMessages(['estado' => 'Para cotizar falta: '.implode(' ', $faltan)]);
        }
        if ($nuevo === 'listo_para_retirar' && Correcciones::migrada()) {
            // Correcciones funcionales: checklist aprobado y equipo verificado (reemplaza las pruebas sueltas).
            if (! VerificacionEquipo::verificado($orden)) {
                throw ValidationException::withMessages(['estado' => 'Un técnico tiene que verificar los datos del equipo antes de marcar la orden lista.']);
            }
            if (($bloqueo = ControlCalidad::bloqueoLista($orden)) !== null) {
                throw ValidationException::withMessages(['estado' => $bloqueo]);
            }

            return;
        }
        if ($nuevo === 'listo_para_retirar') {
            // Solo cuentan las pruebas de la última vuelta a control de calidad.
            $ronda = $orden->historial()->where('estado_nuevo', 'en_control_calidad')->max('id');
            $pruebas = $orden->pruebas()->where('historial_id', $ronda)->get();
            if ($pruebas->where('resultado', 'ok')->isEmpty()) {
                throw ValidationException::withMessages(['estado' => 'Registrá el control de calidad (al menos una prueba que funcione).']);
            }
            if ($pruebas->where('resultado', 'falla')->isNotEmpty()) {
                throw ValidationException::withMessages(['estado' => 'El control de calidad tiene pruebas con falla: volvé a reparación.']);
            }
        }
    }
}
