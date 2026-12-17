<?php

namespace App\Support\Ordenes;

use App\Models\OrdenNota;
use App\Models\OrdenPausa;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\Etapa22;
use App\Support\Esquema\MejorasOrdenes;
use App\Support\Inventario\Faltantes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pausar y retomar una orden.
 *
 * Una pausa es una marca, no un estado: la orden conserva su estado y su técnico, se detiene el reloj y pasa a
 * «En espera» en el tablero con el motivo a la vista. Nada de transiciones, cobros ni contabilidad cambia.
 *
 * - «Espera repuesto» pide el material y lo anota en Faltantes. Si la reparación ya está aprobada y quien pausa la
 *   trabaja, usa el estado «Esperando repuesto» de siempre (TrabajoTecnico::faltaRepuesto) en lugar de la marca.
 * - Se cierra sola al terminar, cancelar, abandonar o entregar la orden, y cuando llega lo que se esperaba: la
 *   respuesta del cliente al presupuesto o el dato de desbloqueo.
 */
final class Pausas
{
    /** Estados en los que se puede pausar (en el taller y sin esperar ya un repuesto). */
    public static function pausable(string $estado): bool
    {
        return in_array($estado, Tecnicos::ESTADOS_TOMABLES, true) && $estado !== 'esperando_repuesto';
    }

    public static function abierta(OrdenReparacion $orden): ?OrdenPausa
    {
        if (! MejorasOrdenes::migrada()) {
            return null;
        }

        return $orden->relationLoaded('pausaAbierta') ? $orden->pausaAbierta : OrdenPausa::query()->where('orden_id', $orden->id)->whereNull('fin')->latest('id')->first();
    }

    /** ¿Puede pausar y retomar esta orden? Su técnico; y, sin ser suya, quien supervisa, asigna o la atiende en el mostrador. */
    public static function puede(OrdenReparacion $orden, User $usuario): bool
    {
        if ($usuario->can('ordenes.supervisar') || $usuario->can('ordenes.asignar') || $usuario->can('ordenes.editar')) {
            return true;
        }

        return $usuario->can('ordenes.trabajar') && ($orden->tecnico_id === null || $orden->tecnico_id === $usuario->id);
    }

    /**
     * @param  array{material?: ?string, cantidad?: ?int, articulo_inventario_id?: ?int, proveedor_id?: ?int}  $faltante  solo con motivo «repuesto»
     */
    public static function pausar(OrdenReparacion $orden, string $motivo, ?string $detalle, array $faltante, User $usuario): string
    {
        MejorasOrdenes::exigir();
        if (! array_key_exists($motivo, OrdenPausa::MOTIVOS)) {
            throw ValidationException::withMessages(['motivo' => 'Elegí el motivo de la pausa.']);
        }
        $detalle = trim((string) $detalle) !== '' ? trim((string) $detalle) : null;

        return DB::transaction(function () use ($orden, $motivo, $detalle, $faltante, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            self::exigirPermiso($orden, $usuario);
            if (! self::pausable($orden->estado)) {
                throw ValidationException::withMessages(['motivo' => $orden->estado === 'esperando_repuesto'
                    ? 'La orden ya está esperando un repuesto: retomala antes de pausarla por otro motivo.'
                    : 'En el estado «'.OrdenReparacion::ESTADOS[$orden->estado].'» la orden no se pausa.']);
            }
            // Decisión del propietario: se pausa un trabajo tomado, así que hace falta un técnico (también para quien supervisa).
            if ($orden->tecnico_id === null) {
                throw ValidationException::withMessages(['motivo' => 'Todavía ningún técnico tomó la orden: no hay trabajo que pausar.']);
            }
            if (($abierta = self::abierta($orden)) !== null) {
                throw ValidationException::withMessages(['motivo' => 'La orden ya está en pausa ('.OrdenPausa::MOTIVOS[$abierta->motivo].').']);
            }

            if ($motivo === 'repuesto') {
                $material = Faltantes::desdeOrden($orden, $faltante, $detalle, $usuario);
                if ($usuario->can('ordenes.trabajar') && self::pasaAEsperarRepuesto($orden)) {
                    return TrabajoTecnico::faltaRepuesto($orden, $material, $detalle, $usuario);
                }
                $detalle = $material.($detalle !== null ? " — {$detalle}" : '');
            }

            OrdenPausa::create(['orden_id' => $orden->id, 'motivo' => $motivo, 'detalle' => $detalle === null ? null : mb_substr($detalle, 0, 500),
                'user_id' => $usuario->id, 'inicio' => now()]);
            RelojOrden::pausar($orden);
            $texto = 'En pausa: '.mb_strtolower(OrdenPausa::MOTIVOS[$motivo]).($detalle !== null ? " ({$detalle})" : '');
            self::anotar($orden, $usuario, 'orden_pausada', $texto);

            return "Orden {$orden->numero} en pausa: ".OrdenPausa::MOTIVOS[$motivo].'.';
        });
    }

    /** Vuelve al trabajo: cierra la pausa o, si la orden espera un repuesto, la pasa a «En reparación». */
    public static function retomar(OrdenReparacion $orden, ?string $nota, User $usuario): string
    {
        return DB::transaction(function () use ($orden, $nota, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            $pausa = self::abierta($orden);
            if ($pausa === null) {
                if (! $usuario->can('ordenes.trabajar')) {
                    throw ValidationException::withMessages(['orden' => 'La orden no está en pausa.']);
                }

                return TrabajoTecnico::retomar($orden, $nota, $usuario);
            }
            self::exigirPermiso($orden, $usuario);
            self::terminar($orden, $pausa, $usuario);
            self::anotar($orden, $usuario, 'orden_retomada', 'Retomó la orden'.(trim((string) $nota) !== '' ? ': '.trim((string) $nota) : ''));

            return "Orden {$orden->numero} retomada.";
        });
    }

    /** Llegó lo que se esperaba: si la pausa abierta era por ese motivo, se cierra sola. */
    public static function llego(OrdenReparacion $orden, string $motivo, User $usuario): void
    {
        $pausa = self::abierta($orden);
        if ($pausa !== null && $pausa->motivo === $motivo) {
            self::terminar($orden, $pausa, $usuario);
        }
    }

    /** Cambio de estado: fuera del taller, o esperando un repuesto por su estado, la marca ya no corresponde. */
    public static function alCambiarEstado(OrdenReparacion $orden, string $nuevo, User $usuario): void
    {
        if (! self::pausable($nuevo) && ($pausa = self::abierta($orden)) !== null) {
            $pausa->update(['fin' => now(), 'fin_por' => $usuario->id]);
            $orden->unsetRelation('pausaAbierta');
        }
    }

    /** @return array{motivo: string, texto: string, detalle: ?string, desde: string}|null */
    public static function paraMostrar(OrdenReparacion $orden): ?array
    {
        $p = self::abierta($orden);

        return $p === null ? null : [
            'motivo' => $p->motivo,
            'texto' => OrdenPausa::MOTIVOS[$p->motivo] ?? $p->motivo,
            'detalle' => $p->detalle,
            'desde' => $p->inicio->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m H:i'),
        ];
    }

    private static function terminar(OrdenReparacion $orden, OrdenPausa $pausa, User $usuario): void
    {
        $pausa->update(['fin' => now(), 'fin_por' => $usuario->id]);
        $orden->unsetRelation('pausaAbierta');
        RelojOrden::retomar($orden);
    }

    private static function pasaAEsperarRepuesto(OrdenReparacion $orden): bool
    {
        return in_array('esperando_repuesto', OrdenReparacion::TRANSICIONES[$orden->estado] ?? [], true)
            && FlujoOrden::tieneAutorizacion($orden)
            && $orden->cotizaciones()->whereIn('estado', ['enviada', 'pendiente'])->doesntExist();
    }

    private static function exigirPermiso(OrdenReparacion $orden, User $usuario): void
    {
        if (! self::puede($orden, $usuario)) {
            throw ValidationException::withMessages(['orden' => 'La orden está a cargo de otro técnico: no la podés pausar ni retomar.']);
        }
    }

    private static function anotar(OrdenReparacion $orden, User $usuario, string $evento, string $texto): void
    {
        if (Etapa22::migrada()) {
            OrdenNota::create(['orden_id' => $orden->id, 'user_id' => $usuario->id, 'texto' => mb_substr($texto, 0, 2000), 'created_at' => now()]);
        }
        RegistroActividad::registrar('ordenes', $evento, 'info', "{$orden->numero}: {$texto}", ['sujeto' => $orden, 'usuario' => $usuario]);
    }
}
