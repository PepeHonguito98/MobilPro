<?php

namespace App\Support\Ordenes;

use App\Models\OrdenReingreso;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\EventosNegocio;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Notificaciones\Notificaciones;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reingreso por garantía: el cliente vuelve con el mismo equipo y se reabre la MISMA orden.
 *
 * - Reabrir: solo una orden entregada. Queda un registro con fecha, motivo, quién reabrió, la
 *   entrega original y la situación de la garantía en ese momento (vigente, vencida o sin
 *   garantía cargada). Que la garantía esté vigente no aprueba nada: el motivo queda para evaluarlo.
 * - La orden vuelve a «Pendiente» con su historial de estados completo (se agrega el cambio,
 *   nada se borra ni se sobrescribe) y el técnico sigue trabajando en ella con el flujo de siempre.
 * - Al volver a entregar (TallerOrden::entregar) se cierra el reingreso abierto: la entrega
 *   original se conserva tal cual y el cierre queda en el registro del reingreso.
 *
 * Necesita la tabla orden_reingresos (migración 2026_12_20_100000); sin ella la acción avisa.
 */
final class Reingresos
{
    /** @var array<string, bool> */
    private static array $cache = [];

    public const PREFIJO = 'Reingreso por garantía';

    public static function migrada(): bool
    {
        $clave = DB::getDefaultConnection().'|'.DB::connection()->getDatabaseName();

        return self::$cache[$clave] ??= DB::getSchemaBuilder()->hasTable('orden_reingresos');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }

    public static function abierto(OrdenReparacion $orden): ?OrdenReingreso
    {
        return self::migrada()
            ? OrdenReingreso::query()->where('orden_id', $orden->id)->whereNull('entregado_at')->orderByDesc('numero')->first()
            : null;
    }

    /**
     * Garantía de la entrega original al día de hoy.
     *
     * @return array{dias: ?int, vence: ?string, vigente: ?bool}
     */
    public static function garantia(OrdenReparacion $orden): array
    {
        $entrega = $orden->entrega;
        if ($entrega === null || $entrega->garantia_dias === null) {
            return ['dias' => null, 'vence' => null, 'vigente' => null];
        }
        $vence = $entrega->fecha->copy()->setTimezone(CuentaCorriente::ZONA)->startOfDay()->addDays((int) $entrega->garantia_dias);

        return ['dias' => (int) $entrega->garantia_dias, 'vence' => $vence->toDateString(), 'vigente' => now(CuentaCorriente::ZONA)->startOfDay()->lte($vence)];
    }

    public static function reabrir(OrdenReparacion $orden, string $motivo, User $usuario): OrdenReingreso
    {
        if (! self::migrada()) {
            throw ValidationException::withMessages(['motivo' => 'El reingreso por garantía necesita la actualización de la base de datos, que todavía no se aplicó.']);
        }
        $motivo = trim(preg_replace('/[ \t]+/u', ' ', $motivo));
        if (mb_strlen($motivo) < 5) {
            throw ValidationException::withMessages(['motivo' => 'Escribí el motivo del reingreso (qué informa el cliente).']);
        }

        return DB::transaction(function () use ($orden, $motivo, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if ($orden->estado !== 'entregado' || $orden->entrega === null) {
                throw ValidationException::withMessages(['motivo' => 'Solo se reabre por garantía una orden entregada.']);
            }
            $garantia = self::garantia($orden);
            $numero = (int) OrdenReingreso::query()->where('orden_id', $orden->id)->max('numero') + 1;

            $reingreso = OrdenReingreso::create([
                'orden_id' => $orden->id,
                'numero' => $numero,
                'fecha' => now(),
                'motivo' => $motivo,
                'estado_anterior' => $orden->estado,
                'entrega_id' => $orden->entrega->id,
                'garantia_dias' => $garantia['dias'],
                'garantia_vence' => $garantia['vence'],
                'en_garantia' => $garantia['vigente'],
                'user_id' => $usuario->id,
            ]);

            $situacion = match ($garantia['vigente']) {
                true => 'garantía vigente hasta el '.$reingreso->garantia_vence->format('d/m/Y'),
                false => 'garantía vencida el '.$reingreso->garantia_vence->format('d/m/Y'),
                null => 'sin garantía cargada en la entrega',
            };
            $anterior = $orden->estado;
            $orden->forceFill(['estado' => 'recibido'])->save();
            $cambio = $orden->historial()->create([
                'estado_anterior' => $anterior,
                'estado_nuevo' => 'recibido',
                'user_id' => $usuario->id,
                'observacion' => self::PREFIJO." N.º {$numero} ({$situacion}): {$motivo}",
            ]);
            RelojOrden::alCambiarEstado($orden, 'recibido');
            EventosNegocio::estadoCambiado($orden, $anterior, 'recibido', $usuario);
            Notificaciones::alReingresar($orden, $cambio, $usuario);
            RegistroActividad::registrar('ordenes', 'reingreso', 'advertencia', self::PREFIJO." en {$orden->numero}", [
                'descripcion' => "N.º {$numero} · {$situacion} · {$motivo}", 'sujeto' => $orden, 'usuario' => $usuario,
            ]);

            return $reingreso;
        });
    }

    /** Cierre del reingreso abierto al volver a entregar el equipo (dentro de la transacción de la entrega). */
    public static function cerrar(OrdenReingreso $reingreso, OrdenReparacion $orden, array $datos, User $usuario): void
    {
        $totales = CuentaCorriente::totalesDeOrigen($orden);
        $reingreso->update([
            'entregado_at' => now(),
            'entregado_por' => $usuario->id,
            'retirado_por' => $datos['retirado_por'],
            'retirado_documento' => $datos['retirado_documento'] ?? null,
            'estado_final' => filled($datos['estado_final'] ?? null) ? $datos['estado_final'] : match ($orden->estado) {
                'listo_para_retirar' => 'Reparado.',
                'sin_reparacion' => 'Se devuelve sin reparar.',
                default => 'Orden cancelada: se devuelve el equipo.',
            },
            'trabajos_realizados' => $datos['trabajos_realizados'] ?? $orden->reparacion_trabajo,
            'importe_final' => $totales['cargado'],
            'importe_pagado' => $totales['pagado'],
            'saldo_pendiente' => $totales['pendiente'],
            'observaciones' => $datos['observaciones'] ?? null,
            'conformidad' => (bool) ($datos['conformidad'] ?? false),
        ]);
    }

    /** Lista para la ficha de la orden (más reciente primero). */
    public static function paraFicha(OrdenReparacion $orden): array
    {
        if (! self::migrada()) {
            return [];
        }

        return OrdenReingreso::query()->where('orden_id', $orden->id)->with(['usuario:id,name', 'entregadoPor:id,name'])->orderByDesc('numero')->get()
            ->map(fn (OrdenReingreso $r) => [
                'id' => $r->id,
                'numero' => $r->numero,
                'fecha' => $r->fecha->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                'motivo' => $r->motivo,
                'en_garantia' => $r->en_garantia,
                'garantia_vence' => $r->garantia_vence?->format('d/m/Y'),
                'reabrio' => $r->usuario?->name,
                'abierto' => $r->abierto(),
                'entregado' => $r->entregado_at?->setTimezone(CuentaCorriente::ZONA)->format('d/m/Y H:i'),
                'entrego' => $r->entregadoPor?->name,
                'retirado_por' => $r->retirado_por,
                'estado_final' => $r->estado_final,
                'trabajos_realizados' => $r->trabajos_realizados,
            ])->values()->all();
    }
}
