<?php

namespace App\Support\Ordenes;

use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\EventosNegocio;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Dinero;
use App\Support\Esquema\Correcciones;
use App\Support\Notificaciones\Notificaciones;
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
 * - Orden abandonada: no se trabaja ni se entrega; se recupera (a «Pendiente» o al estado que
 *   tenía) con «ordenes.supervisar». Todo queda en el historial.
 * Excepción administrativa: permite otro salto, con justificación obligatoria y marcada
 * en el historial (nunca a «entregado»).
 *
 * Correcciones funcionales (con la base actualizada):
 * - Listo para retirar («Orden lista»): datos del equipo verificados. P01c: el control de
 *   calidad es opcional y nunca bloquea (se puede pasar directo desde «En reparación»).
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

    public const ABANDONADA = 'abandonada';

    /** Quién devuelve al trabajo una orden abandonada (Socio y Admin programador). */
    public const PERMISO_RECUPERAR = 'ordenes.supervisar';

    /**
     * Estados a los que puede pasar la orden. Una abandonada vuelve a «Pendiente» o al estado
     * que tenía al abandonarla (p. ej. «Listo para retirar», si el cliente aparece).
     *
     * @return list<string>
     */
    public static function transiciones(OrdenReparacion $orden): array
    {
        $validas = OrdenReparacion::TRANSICIONES[$orden->estado] ?? [];
        if ($orden->estado === self::ABANDONADA) {
            $previo = $orden->historial()->reorder()->where('estado_nuevo', self::ABANDONADA)->orderByDesc('id')->value('estado_anterior');
            $validas = array_values(array_unique(array_filter([...$validas, $previo])));
        }

        return $validas;
    }

    public static function cambiar(OrdenReparacion $orden, string $nuevo, ?string $observacion, User $usuario, bool $excepcion = false, bool $sistema = false, bool $avatar = false): void
    {
        DB::transaction(function () use ($orden, $nuevo, $observacion, $usuario, $excepcion, $sistema, $avatar) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            $actual = $orden->estado;

            if (! array_key_exists($nuevo, OrdenReparacion::ESTADOS) || $nuevo === $actual) {
                throw ValidationException::withMessages(['estado' => 'Elegí un estado distinto del actual.']);
            }
            if ($nuevo === 'entregado') {
                throw ValidationException::withMessages(['estado' => 'Para entregar el equipo, registrá la entrega.']);
            }
            if ($actual === 'entregado' && ! $avatar) {
                throw ValidationException::withMessages(['estado' => 'La orden ya fue entregada.']);
            }

            if ($actual === self::ABANDONADA && ! $sistema && ! $usuario->can(self::PERMISO_RECUPERAR)) {
                throw ValidationException::withMessages(['estado' => 'No tenés permiso para recuperar una orden abandonada: pedíselo a un socio o al administrador.']);
            }

            if ($excepcion) {
                // Etapa 17A: saltar requisitos exige un permiso propio (solo Admin programador).
                if (! $sistema && ! $usuario->can('ordenes.excepciones')) {
                    throw ValidationException::withMessages(['excepcion' => 'No tenés permiso para usar excepciones administrativas.']);
                }
                // P01d: la justificación es opcional; el historial ya guarda usuario, fecha y que fue excepción.
            } else {
                $validas = array_merge(self::transiciones($orden), $sistema ? (self::TRANSICIONES_SISTEMA[$actual] ?? []) : []);
                if (! in_array($nuevo, $validas, true)) {
                    throw ValidationException::withMessages(['estado' => 'No se puede pasar de «'.OrdenReparacion::ESTADOS[$actual].'» a «'.OrdenReparacion::ESTADOS[$nuevo].'».']);
                }
                self::controlarRequisitos($orden, $nuevo);
            }

            $orden->forceFill(['estado' => $nuevo])->save();
            $cambio = $orden->historial()->create([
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
            if ($nuevo === 'listo_para_retirar' && ! $sistema) {
                self::aceptarPrecioRecibido($orden, $usuario); // P01d: el cargo del precio fijo aceptado
            }
            CredencialesEquipo::eliminarAlCerrar($orden, $usuario, $nuevo);
            // Etapa 17D: si la orden sale del taller, se cierran los cronómetros que sigan corriendo.
            if (! in_array($nuevo, Tecnicos::ESTADOS_TOMABLES, true)) {
                Cronometro::cerrarDeOrden($orden);
            }
            Pausas::alCambiarEstado($orden, $nuevo, $usuario);
            ClienteInformado::alCambiarEstado($orden, $actual, $nuevo);
            // Correcciones funcionales: el reloj automático se detiene en las esperas y se reanuda al volver al trabajo.
            RelojOrden::alCambiarEstado($orden, $nuevo);
            EventosNegocio::estadoCambiado($orden, $actual, $nuevo, $usuario);
            Notificaciones::alCambiarEstado($orden, $actual, $cambio, $usuario); // Tarea 23
        });
    }

    /** Lo que se usa al registrar la entrega (sin pasar por el mapa de transiciones). */
    public static function marcarEntregada(OrdenReparacion $orden, User $usuario, ?string $observacion): void
    {
        $anterior = $orden->estado;
        $orden->forceFill(['estado' => 'entregado'])->save();
        $cambio = $orden->historial()->create(['estado_anterior' => $anterior, 'estado_nuevo' => 'entregado', 'user_id' => $usuario->id, 'observacion' => $observacion]);
        CredencialesEquipo::eliminarAlCerrar($orden, $usuario, 'entregado');
        Cronometro::cerrarDeOrden($orden);
        Pausas::alCambiarEstado($orden, 'entregado', $usuario);
        RelojOrden::alCambiarEstado($orden, 'entregado');
        EventosNegocio::estadoCambiado($orden, $anterior, 'entregado', $usuario);
        Notificaciones::alCambiarEstado($orden, $anterior, $cambio, $usuario); // Tarea 23
    }

    /**
     * ¿El cliente aceptó la reparación?
     * - Un presupuesto aprobado, como siempre.
     * - P01d: «si la orden tiene precio, el cliente ya aceptó». El precio fijo informado al recibir
     *   (y la autorización previa) cuentan como aceptación, salvo evidencia en contra: el último
     *   presupuesto decidido fue rechazado, o hay uno abierto (borrador, enviado o pendiente) que
     *   todavía espera la respuesta del cliente.
     */
    public static function tieneAutorizacion(OrdenReparacion $orden): bool
    {
        if ($orden->cotizaciones()->where('estado', 'aprobada')->exists()) {
            return true;
        }
        $previa = $orden->autorizacion_previa_importe !== null;
        if (! $previa && self::precioRecibido($orden) === null) {
            return false;
        }
        if ($orden->cotizaciones()->where('estado', 'rechazada')->exists()) {
            return false;
        }

        return $previa || $orden->cotizaciones()->whereIn('estado', ['borrador', 'enviada', 'pendiente'])->doesntExist();
    }

    /** Precio fijo informado al recibir (normalizado), o null. */
    public static function precioRecibido(OrdenReparacion $orden): ?string
    {
        $raw = $orden->precio_modalidad === 'fijo' ? $orden->getRawOriginal('precio_desde') : null;
        $precio = $raw !== null ? Dinero::normalizar((string) $raw) : null;

        return $precio !== null && Dinero::esPositivo($precio) ? $precio : null;
    }

    /**
     * P01d: la orden aceptada por su precio fijo no tiene presupuesto. Para que la cuenta corriente
     * tenga el cargo (y la entrega cobre bien), al terminarla se registra una sola vez un presupuesto
     * de una línea con ese precio y queda aprobado («Precio aceptado al recibir»). Sin duplicados:
     * si ya hay un presupuesto aprobado o uno abierto/rechazado, no hace nada.
     */
    public static function aceptarPrecioRecibido(OrdenReparacion $orden, User $usuario): void
    {
        $precio = self::cargoPorAceptar($orden);
        if ($precio === null) {
            return;
        }
        $texto = $orden->diagnosticos()->reorder()->orderByDesc('id')->value('diagnostico')
            ?: ($orden->trabajoDetallado() ?: ($orden->reparacion_trabajo ?: ($orden->falla_declarada ?: 'Reparación')));
        $cot = Cotizaciones::guardarBorrador($orden, null, [
            'lineas' => [['tipo' => 'servicio', 'descripcion' => TrabajoTecnico::descripcionPresupuesto((string) $texto), 'cantidad' => '1.00', 'precio_unitario' => $precio]],
            'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d'),
            'observaciones' => 'Precio fijo informado al recibir la orden: el cliente lo aceptó.',
        ], $usuario);
        Cotizaciones::decidir($cot, [
            'decision' => 'aprobada', 'fecha' => now(CuentaCorriente::ZONA)->format('Y-m-d\TH:i'),
            'medio' => 'presencial', 'observaciones' => 'Precio aceptado al recibir',
        ], $usuario, avisar: false); // lo registra el sistema: no es una respuesta nueva del cliente
    }

    /** Precio fijo que se cargaría al cliente al terminar la orden, o null si no corresponde. */
    public static function cargoPorAceptar(OrdenReparacion $orden): ?string
    {
        $precio = self::precioRecibido($orden);

        return $precio === null || $orden->cotizaciones()->whereIn('estado', ['aprobada', 'borrador', 'enviada', 'pendiente', 'rechazada'])->exists() ? null : $precio;
    }

    /** Estados a los que se puede pasar ahora (para los botones de la ficha). */
    public static function disponibles(OrdenReparacion $orden, ?User $usuario = null): array
    {
        if ($orden->estado === self::ABANDONADA && $usuario !== null && ! $usuario->can(self::PERMISO_RECUPERAR)) {
            return [];
        }

        return collect(self::transiciones($orden))->map(function ($estado) use ($orden) {
            try {
                self::controlarRequisitos($orden, $estado);

                return ['estado' => $estado, 'texto' => OrdenReparacion::ESTADOS[$estado], 'bloqueo' => null];
            } catch (ValidationException $e) {
                // P01d: los requisitos (JSON de Requisitos) se muestran como texto legible.
                $bloqueo = (string) collect($e->errors())->flatten()->first();
                $req = str_starts_with($bloqueo, '{"accion"') ? json_decode($bloqueo, true) : null;
                if (is_array($req)) {
                    $bloqueo = 'Falta: '.collect($req['faltan'] ?? [])->pluck('texto')->implode(' ');
                }

                return ['estado' => $estado, 'texto' => OrdenReparacion::ESTADOS[$estado], 'bloqueo' => $bloqueo];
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
            // Correcciones funcionales: equipo verificado. P01c: el control de calidad es opcional y
            // nunca bloquea «Listo para retirar» (se registra si se hace, con su resultado).
            if (! VerificacionEquipo::verificado($orden)) {
                throw Requisitos::para('marcar la orden lista')
                    ->falta('Un técnico tiene que confirmar los datos del equipo (marca y modelo).', 'equipo', 'Ir al equipo')->error();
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
