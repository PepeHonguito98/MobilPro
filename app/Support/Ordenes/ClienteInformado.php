<?php

namespace App\Support\Ordenes;

use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Ajustes\Negocio;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Clientes\Telefonos;
use App\Support\Esquema\MejorasOrdenes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Cliente informado»: alguien del taller confirma que ya le avisó al cliente. Son dos avisos distintos según la etapa:
 * que tiene un presupuesto para responder, o que puede pasar a buscar el equipo. Guarda quién y cuándo; no envía ningún
 * mensaje. La marca vale solo para su etapa: se borra cuando el cliente responde, cuando se le pasa otro presupuesto y
 * cuando la orden cambia de etapa.
 */
final class ClienteInformado
{
    public const ESTADOS = ['listo_para_retirar', 'sin_reparacion', 'cancelado'];

    private const ESPERA = 'esperando_aprobacion';

    /** @return 'presupuesto'|'retiro'|null de qué hay que avisarle al cliente ahora (null = de nada) */
    private static function etapa(OrdenReparacion $orden): ?string
    {
        if ($orden->estado === self::ESPERA) {
            $abiertos = ['borrador', 'enviada', 'pendiente'];
            $espera = match (true) {
                array_key_exists('cotizacion_estado', $orden->getAttributes()) => in_array($orden->getAttribute('cotizacion_estado'), $abiertos, true),
                $orden->relationLoaded('cotizaciones') => $orden->cotizaciones->whereIn('estado', $abiertos)->isNotEmpty(),
                default => $orden->cotizaciones()->whereIn('estado', $abiertos)->exists(),
            };

            return $espera ? 'presupuesto' : null;
        }

        return in_array($orden->estado, self::ESTADOS, true) ? 'retiro' : null;
    }

    /** Máximo de órdenes por grupo en la lista «Para avisar al cliente». */
    public const LIMITE_AVISAR = 15;

    /**
     * Lista «Para avisar al cliente» (Panel de inicio): órdenes listas para retirar o devolver y presupuestos que esperan
     * la respuesta del cliente, sin la marca «Cliente informado». Las que esperan hace más tiempo, primero. Con el enlace
     * de WhatsApp del cliente (si tiene un celular) y, para retirar, el mensaje de siempre (MensajeRetiro).
     *
     * @return array{retiro: list<array<string, mixed>>, presupuesto: list<array<string, mixed>>, cantidad: int}|null null sin la migración
     */
    public static function pendientesDeAviso(User $usuario): ?array
    {
        if (! MejorasOrdenes::migrada()) {
            return null;
        }
        $ordenes = TableroTaller::consulta()->reorder()->with('cliente.contactos')->whereNull('cliente_informado_at')
            ->where(fn ($q) => $q->whereIn('estado', self::ESTADOS)->orWhere('estado', self::ESPERA))
            ->orderBy('updated_at')->orderBy('id')->get()
            ->filter(fn (OrdenReparacion $o) => self::etapa($o) !== null);
        $negocio = Negocio::nombreComercial();
        $fila = fn (OrdenReparacion $o) => [
            'id' => $o->id,
            'numero' => $o->numero,
            'cliente' => $o->cliente ? ['id' => $o->cliente->id, 'nombre' => $o->cliente->nombreCompleto()] : null,
            'equipo' => $o->nombreEquipoActual(),
            'estado_texto' => OrdenReparacion::ESTADOS[$o->estado] ?? $o->estado,
            'esperando' => $o->updated_at?->copy()->setTimezone(CuentaCorriente::ZONA)->locale('es')->diffForHumans(),
            'whatsapp' => Telefonos::whatsappDeCliente($o->cliente),
            'mensaje' => MensajeRetiro::texto($o, $negocio),
            'cliente_informado' => self::paraMostrar($o, $usuario),
        ];
        $grupo = fn (string $etapa) => $ordenes->filter(fn (OrdenReparacion $o) => self::etapa($o) === $etapa);

        return [
            'retiro' => $grupo('retiro')->take(self::LIMITE_AVISAR)->map($fila)->values()->all(),
            'presupuesto' => $grupo('presupuesto')->take(self::LIMITE_AVISAR)->map($fila)->values()->all(),
            'cantidad' => $ordenes->count(),
        ];
    }

    public static function puede(User $usuario): bool
    {
        return $usuario->can('ordenes.editar') || $usuario->can('ordenes.trabajar');
    }

    public static function marcar(OrdenReparacion $orden, bool $informado, User $usuario): void
    {
        MejorasOrdenes::exigir();
        DB::transaction(function () use ($orden, $informado, $usuario) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if (self::etapa($orden) === null) {
                throw ValidationException::withMessages(['orden' => 'Solo se marca «Cliente informado» en una orden que espera la respuesta del cliente o que está lista para retirar o devolver.']);
            }
            if (($orden->cliente_informado_at !== null) === $informado) {
                return;
            }
            $orden->forceFill(['cliente_informado_at' => $informado ? now() : null, 'cliente_informado_por' => $informado ? $usuario->id : null])->save();
            RegistroActividad::registrar('ordenes', 'cliente_informado', 'info',
                $informado ? "{$orden->numero}: cliente informado" : "{$orden->numero}: se quitó la marca «Cliente informado»", ['sujeto' => $orden, 'usuario' => $usuario]);
        });
    }

    /** La orden volvió al trabajo o dejó de esperar la respuesta: el aviso anterior ya no vale. */
    public static function alCambiarEstado(OrdenReparacion $orden, ?string $anterior, string $nuevo): void
    {
        if ($anterior === self::ESPERA || in_array($nuevo, Tecnicos::ESTADOS_TOMABLES, true)) {
            self::borrar($orden);
        }
    }

    /** El cliente respondió o se le pasa otro presupuesto: hay que volver a avisarle (una orden ya terminada no cambia). */
    public static function alCambiarPresupuesto(OrdenReparacion $orden): void
    {
        if ($orden->estado === self::ESPERA) {
            self::borrar($orden);
        }
    }

    public static function borrar(OrdenReparacion $orden): void
    {
        if (MejorasOrdenes::migrada() && $orden->cliente_informado_at !== null) {
            $orden->forceFill(['cliente_informado_at' => null, 'cliente_informado_por' => null])->save();
        }
    }

    /**
     * @return array{puede: bool, etapa: 'presupuesto'|'retiro', fecha: ?string, usuario: ?string}|null null = no corresponde en este estado
     */
    public static function paraMostrar(OrdenReparacion $orden, User $usuario): ?array
    {
        $etapa = MejorasOrdenes::migrada() ? self::etapa($orden) : null;
        if ($etapa === null) {
            return null;
        }

        return [
            'puede' => self::puede($usuario),
            'etapa' => $etapa,
            'fecha' => $orden->cliente_informado_at?->copy()->setTimezone(CuentaCorriente::ZONA)->format('d/m H:i'),
            'usuario' => $orden->cliente_informado_por ? $orden->informadoPor?->name : null,
        ];
    }
}
