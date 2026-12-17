<?php

namespace App\Support\Ordenes;

use App\Models\OrdenAsignacion;
use App\Models\OrdenReparacion;
use App\Models\OrdenTiempo;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\Correcciones;
use App\Support\Simulacion\Tiempo\RelojNegocio;
use Illuminate\Support\Carbon;

/**
 * Reloj automático de la orden (correcciones funcionales; reemplaza el cronómetro manual
 * de la etapa 17D, cuyos tramos anteriores se conservan como historial).
 *
 * - Arranca solo cuando un técnico toma la orden (o se la asignan): queda la hora de la
 *   primera toma (toma_at) y se abre un tramo automático a nombre del responsable.
 * - No hay botón para detenerlo ni minutos cargados a mano: los tramos se cierran solos
 *   cuando la orden espera al cliente o a un repuesto (Cotizado, Esperando repuesto),
 *   cuando cambia o se libera el responsable y cuando la orden sale del taller; y se
 *   vuelven a abrir cuando retoma el trabajo.
 * - Una orden en pausa (Pausas) tampoco corre, aunque la tome o reciba otro técnico.
 * - Cambiar de técnico NUNCA reinicia el reloj: toma_at no cambia y los tramos de cada
 *   responsable se conservan.
 * - Dos cifras distintas: tiempo transcurrido desde la toma (calendario) y tiempo
 *   trabajado (suma de tramos automáticos, sin las esperas).
 * - Hora: RelojNegocio::operativo(): la real en MobilPro real, la virtual en una operación
 *   simulada o con una corrida activa en la base demo. Nunca se mezclan.
 */
final class RelojOrden
{
    /** Estados de espera: el reloj de trabajo queda detenido (se espera al cliente o al proveedor). */
    public const ESTADOS_ESPERA = ['esperando_aprobacion', 'esperando_repuesto'];

    public static function ahora(): Carbon
    {
        return RelojNegocio::operativo();
    }

    /** Primera toma (no se pisa) y tramo del responsable. Se llama dentro de la transacción de la toma. */
    public static function alTomar(OrdenReparacion $orden, int $tecnicoId): void
    {
        if (! Correcciones::migrada()) {
            return;
        }
        $ahora = self::ahora();
        OrdenReparacion::query()->whereKey($orden->id)->whereNull('toma_at')->update(['toma_at' => $ahora]);
        $orden->toma_at ??= $ahora;
        self::abrir($orden, $tecnicoId);
    }

    /** Cambio de responsable: se cierra el tramo del anterior y se abre el del nuevo (el reloj sigue). */
    public static function alReasignar(OrdenReparacion $orden, ?int $nuevoId): void
    {
        if (! Correcciones::migrada()) {
            return;
        }
        self::cerrar($orden, 'cambio');
        if ($nuevoId !== null) {
            self::alTomar($orden, $nuevoId);
        }
    }

    /** Al cambiar de estado: se detiene en las esperas y al salir del taller; se reanuda al volver. */
    public static function alCambiarEstado(OrdenReparacion $orden, string $nuevo): void
    {
        if (! Correcciones::migrada()) {
            return;
        }
        if (! in_array($nuevo, Tecnicos::ESTADOS_TOMABLES, true)) {
            self::cerrar($orden, 'sistema');

            return;
        }
        if (in_array($nuevo, self::ESTADOS_ESPERA, true)) {
            self::cerrar($orden, 'pausa');

            return;
        }
        if ($orden->tecnico_id !== null) {
            // Asignada al recibirla y sin tomar todavía: empieza cuando el técnico arranca el trabajo.
            if (OrdenReparacion::query()->whereKey($orden->id)->value('toma_at') === null && $nuevo !== 'recibido') {
                self::alTomar($orden, (int) $orden->tecnico_id);

                return;
            }
            self::abrir($orden, (int) $orden->tecnico_id);
        }
    }

    /** Orden en pausa (Pausas): se detiene el tramo del responsable. */
    public static function pausar(OrdenReparacion $orden): void
    {
        if (Correcciones::migrada()) {
            self::cerrar($orden, 'pausa');
        }
    }

    /** Se retoma: vuelve a correr si alguien ya la había tomado y su estado no es de espera. */
    public static function retomar(OrdenReparacion $orden): void
    {
        if (Correcciones::migrada() && $orden->tecnico_id !== null && $orden->toma_at !== null) {
            self::abrir($orden, (int) $orden->tecnico_id);
        }
    }

    /** Cierra los tramos automáticos abiertos de la orden. */
    public static function cerrar(OrdenReparacion $orden, string $cierre): void
    {
        $fin = self::ahora();
        OrdenTiempo::query()->where('orden_id', $orden->id)->where('origen', 'automatico')->whereNull('fin')->get()
            ->each(function (OrdenTiempo $t) use ($fin, $cierre) {
                $hasta = $fin->greaterThan($t->inicio) ? $fin : $t->inicio;
                OrdenTiempo::query()->whereKey($t->id)->whereNull('fin')->update([
                    'fin' => $hasta, 'cierre' => $cierre, 'segundos' => max(0, (int) $t->inicio->diffInSeconds($hasta, true)), 'updated_at' => $hasta,
                ]);
            });
    }

    /**
     * Resumen para la ficha, el tablero y la vista del técnico.
     *
     * @return array{toma: ?string, toma_iso: ?string, responsable: ?string, corriendo: bool, en_espera: bool,
     *     transcurrido: int, trabajado: int, desde_iso: ?string, en_vivo: bool, por_persona: list<array{nombre: string, segundos: int}>,
     *     responsables: list<array{fecha: string, accion: string, tecnico: ?string, anterior: ?string, usuario: ?string}>, automatico: bool}
     */
    public static function resumen(OrdenReparacion $orden, bool $detalle = true): array
    {
        $vacio = ['toma' => null, 'toma_iso' => null, 'responsable' => $orden->tecnico?->name, 'corriendo' => false, 'en_espera' => false,
            'transcurrido' => 0, 'trabajado' => 0, 'desde_iso' => null, 'en_vivo' => false, 'por_persona' => [], 'responsables' => [], 'automatico' => false];
        if (! Correcciones::migrada() || $orden->toma_at === null) {
            return $vacio;
        }
        $ahora = self::ahora();
        // El tablero los trae juntos para todas las órdenes; si no, se leen siempre de la base.
        $tramos = $orden->relationLoaded('tramosReloj') ? $orden->tramosReloj : $orden->tramosReloj()->with('usuario:id,name')->get();
        $dur = fn (OrdenTiempo $t) => $t->fin !== null ? (int) ($t->segundos ?? $t->inicio->diffInSeconds($t->fin, true)) : max(0, (int) $t->inicio->diffInSeconds($ahora, true));
        $abierto = $tramos->firstWhere('fin', null);
        // Transcurrido: desde la toma hasta ahora, o hasta que la orden salió del taller.
        $hasta = in_array($orden->estado, Tecnicos::ESTADOS_TOMABLES, true)
            ? $ahora
            : ($orden->historial()->where('estado_nuevo', $orden->estado)->latest('id')->value('created_at') ?? $ahora);
        $hasta = Carbon::parse($hasta);

        return [
            'toma' => $orden->toma_at->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
            'toma_iso' => $orden->toma_at->toIso8601String(),
            'responsable' => $orden->tecnico?->name,
            'corriendo' => $abierto !== null,
            'en_espera' => in_array($orden->estado, self::ESTADOS_ESPERA, true) || Pausas::abierta($orden) !== null,
            'transcurrido' => max(0, (int) $orden->toma_at->diffInSeconds($hasta, true)),
            'trabajado' => (int) $tramos->sum($dur),
            'desde_iso' => $abierto?->inicio->toIso8601String(),
            // En la base demo con corrida el reloj es virtual: la pantalla no lo adelanta con la hora real.
            'en_vivo' => ! RelojNegocio::operativoVirtual(),
            'por_persona' => ! $detalle ? [] : $tramos->groupBy('user_id')->map(fn ($g) => [
                'nombre' => $g->first()->usuario?->name ?? 'Usuario', 'segundos' => (int) $g->sum($dur),
            ])->values()->all(),
            'responsables' => ! $detalle ? [] : OrdenAsignacion::query()->where('orden_id', $orden->id)->with(['tecnico:id,name', 'tecnicoAnterior:id,name', 'usuario:id,name'])
                ->orderBy('id')->get()->map(fn (OrdenAsignacion $a) => [
                    'fecha' => $a->created_at->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                    'accion' => OrdenAsignacion::ACCIONES[$a->accion] ?? $a->accion,
                    'tecnico' => $a->tecnico?->name, 'anterior' => $a->tecnicoAnterior?->name, 'usuario' => $a->usuario?->name,
                ])->values()->all(),
            'automatico' => true,
        ];
    }

    /** Minutos trabajados (para el registro de la reparación: se calculan, no se cargan). */
    public static function minutosTrabajados(OrdenReparacion $orden): ?int
    {
        if (! Correcciones::migrada() || $orden->toma_at === null) {
            return null;
        }

        return intdiv(self::resumen($orden, false)['trabajado'], 60);
    }

    private static function abrir(OrdenReparacion $orden, int $tecnicoId): void
    {
        $estado = OrdenReparacion::query()->whereKey($orden->id)->value('estado');
        if (! in_array($estado, Tecnicos::ESTADOS_TOMABLES, true) || in_array($estado, self::ESTADOS_ESPERA, true) || Pausas::abierta($orden) !== null) {
            return;
        }
        $abierto = OrdenTiempo::query()->where('orden_id', $orden->id)->where('origen', 'automatico')->whereNull('fin')->first();
        if ($abierto !== null && $abierto->user_id === $tecnicoId) {
            return;
        }
        if ($abierto !== null) {
            self::cerrar($orden, 'cambio');
        }
        $t = new OrdenTiempo(['orden_id' => $orden->id, 'user_id' => $tecnicoId, 'estado_orden' => $estado, 'inicio' => self::ahora()]);
        $t->forceFill(['origen' => 'automatico'])->save();
    }
}
