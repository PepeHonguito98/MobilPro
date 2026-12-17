<?php

namespace App\Support\Ordenes;

use App\Models\OrdenAsignacion;
use App\Models\OrdenNota;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Demo\ModoDemo;
use App\Support\Demo\PreparadorDemo;
use App\Support\Esquema\Etapa22;
use App\Support\Permisos\Jerarquia;
use App\Support\Permisos\Permisos;
use App\Support\Permisos\VistaPreviaRol;
use App\Support\Simulacion\Personal\UsuariosVirtuales;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Técnicos y asignación de órdenes (etapas 17A y 17B).
 *
 * - Solo recibe órdenes un usuario con rol Técnico y cuenta activa (en la base demo,
 *   también los actores "Técnico" del simulador). Se controla en el servidor.
 * - Cada asignación, toma o liberación queda en orden_asignaciones (quién, cuándo, por qué).
 * - Tomar es atómico: con la orden bloqueada, solo uno de dos técnicos que la toman a la
 *   vez lo logra; el otro recibe un error claro.
 * - Las asignaciones históricas inválidas se informan (comando ordenes:tecnicos), no se cambian.
 *
 * Correcciones funcionales:
 * - Recibe y toma órdenes todo usuario activo con la capacidad «ordenes.tomar» (el rol
 *   Técnico la trae; el Admin programador tiene todas). Antes se exigía el rol Técnico,
 *   así que ni la administración podía tomar trabajos.
 * - Tomar asigna al usuario, deja la hora de la primera toma, pasa la orden a «En
 *   diagnóstico» si estaba pendiente, registra la actividad y arranca el reloj automático,
 *   todo en una transacción. Si dos la toman a la vez, el segundo recibe quién la tiene.
 */
final class Tecnicos
{
    /** Estados en los que una orden se puede tomar o asignar (en el taller y sin terminar). */
    public const ESTADOS_TOMABLES = ['recibido', 'pendiente_diagnostico', 'en_diagnostico', 'esperando_aprobacion', 'esperando_repuesto',
        'pendiente_reparacion', 'en_reparacion', 'en_control_calidad'];

    /** Estados en los que el técnico ya no puede liberar la orden (está terminada o casi). */
    public const ESTADOS_FINALES = ['listo_para_retirar', 'entregado', 'sin_reparacion', 'cancelado', 'abandonada'];

    /**
     * ¿Puede recibir y tomar órdenes? Usuario activo con rol Técnico (o de un rol que incluya
     * «ordenes.tomar», salvo el acceso total) — en la base demo, también los actores «Técnico».
     */
    public static function esTecnico(?User $usuario): bool
    {
        if ($usuario === null || ! ($usuario->activo ?? true)) {
            return false;
        }
        if ($usuario->id > PreparadorDemo::ID_ACTORES && ! UsuariosVirtuales::esVirtual($usuario)) {
            return ModoDemo::activo() && (PreparadorDemo::ACTORES[$usuario->id][1] ?? null) === 'tecnico';
        }
        if (UsuariosVirtuales::esVirtual($usuario) && ! ModoDemo::activo()) {
            return false; // S6: los empleados virtuales solo existen en la demo
        }

        // Rol Técnico, o un rol que incluya «ordenes.tomar». El acceso total de los
        // administradores no los convierte en técnicos (etapa 17A): para ellos ver puedeTomar().
        $rol = Permisos::rol($usuario);
        if ($rol === 'tecnico') {
            return true;
        }

        return ($rol === null || (Permisos::ROLES[$rol][2] ?? null) !== '*') && $usuario->tieneCapacidad('ordenes.tomar');
    }

    /**
     * P01b: ¿puede tomar órdenes y quedar como responsable técnico? Los técnicos y, además, los
     * administradores con acceso total (en un taller chico el dueño también repara: en la base
     * real no había ningún técnico y nadie podía tomar órdenes).
     */
    public static function puedeTomar(?User $usuario): bool
    {
        if (self::esTecnico($usuario)) {
            return true;
        }
        if ($usuario === null || ! ($usuario->activo ?? true) || $usuario->id > PreparadorDemo::ID_ACTORES || UsuariosVirtuales::esVirtual($usuario)) {
            return false;
        }
        $rol = Permisos::rol($usuario);

        return $rol !== null && (Permisos::ROLES[$rol][2] ?? null) === '*' && $usuario->tieneCapacidad('ordenes.tomar');
    }

    /**
     * ¿Ve las pantallas de técnico? Su rol o la vista de trabajo elegida. Solo para mostrar.
     * El asistente toma órdenes pero no repara: conserva sus pantallas de recepción.
     */
    public static function veComoTecnico(User $usuario): bool
    {
        $vista = VistaPreviaRol::de($usuario);

        return $vista !== null ? $vista === 'tecnico' : self::esTecnico($usuario) && Permisos::rol($usuario) !== 'asistente';
    }

    /** @return Collection<int, User> usuarios activos que pueden recibir órdenes (base en uso). */
    public static function asignables(): Collection
    {
        $usuarios = User::query()->where('activo', true)->where('id', '<=', PreparadorDemo::ID_ACTORES)->orderBy('name')->get(['id', 'name', 'activo'])
            ->tap(fn (Collection $c) => Permisos::precargar($c))
            ->filter(fn (User $u) => self::puedeTomar($u));
        if (ModoDemo::activo()) {
            $actores = collect(PreparadorDemo::ACTORES)->filter(fn ($a) => $a[1] === 'tecnico')->keys()->all();
            $usuarios = $usuarios->merge(User::query()->whereIn('id', $actores)->where('activo', true)->orderBy('name')->get(['id', 'name', 'activo']));
            // S6: los empleados virtuales con rol de técnico (cada uno con su usuario).
            $usuarios = $usuarios->merge(User::query()->where('id', '>=', UsuariosVirtuales::ID_BASE)->where('activo', true)->orderBy('name')->get(['id', 'name', 'activo'])
                ->filter(fn (User $u) => self::esTecnico($u)));
        }

        return $usuarios->sortBy('name')->values();
    }

    /** @return list<array{valor: string, texto: string}> */
    public static function opciones(?User $para = null): array
    {
        // Etapa 22: a quien asigna solo se le ofrecen personas de su nivel o inferior (salvo autorización especial).
        $para ??= auth()->user();

        return self::asignables()->tap(fn (Collection $c) => Jerarquia::precargar($c))
            ->filter(fn (User $u) => ! $para instanceof User || Jerarquia::puedeAsignarA($para, $u))
            ->map(fn (User $u) => ['valor' => (string) $u->id, 'texto' => $u->name])->values()->all();
    }

    public static function exigirTecnico(?int $id, string $campo = 'tecnico_id'): ?User
    {
        if ($id === null) {
            return null;
        }
        $u = User::query()->find($id);
        if (! self::puedeTomar($u)) {
            throw ValidationException::withMessages([$campo => 'Solo se puede asignar a un técnico con la cuenta activa.']);
        }

        return $u;
    }

    /** Asigna, cambia o quita el técnico (quien tiene «ordenes.asignar»). */
    public static function asignar(OrdenReparacion $orden, ?int $tecnicoId, User $usuario, ?string $motivo = null): void
    {
        DB::transaction(function () use ($orden, $tecnicoId, $usuario, $motivo) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if ($tecnicoId !== null) {
                // Etapa 22: solo a alguien de nivel igual o menor (o con «ordenes.asignar_superior»).
                Jerarquia::exigirAsignable($usuario, self::exigirTecnico($tecnicoId));
                if (! in_array($orden->estado, self::ESTADOS_TOMABLES, true)) {
                    throw ValidationException::withMessages(['tecnico_id' => 'Esta orden ya no está en el taller: no se le asigna técnico.']);
                }
            }
            $anterior = $orden->tecnico_id;
            if ($anterior === $tecnicoId) {
                return;
            }
            $orden->forceFill(['tecnico_id' => $tecnicoId])->save();
            self::historial($orden, $tecnicoId === null ? 'quitar' : 'asignar', $tecnicoId, $anterior, $usuario, $motivo);
            // El reloj sigue: se cierra el tramo del anterior y se abre el del nuevo responsable.
            RelojOrden::alReasignar($orden, $tecnicoId);
        });
    }

    /**
     * Un usuario autorizado toma una orden disponible (sin responsable). Atómico: asigna,
     * deja la hora de la toma, pasa a «En diagnóstico» si estaba pendiente, registra la
     * actividad y arranca el reloj. Si otro la tomó antes, el mensaje dice quién.
     */
    public static function tomar(OrdenReparacion $orden, User $tecnico): void
    {
        if (! self::puedeTomar($tecnico)) {
            throw ValidationException::withMessages(['orden' => 'No tenés permiso para tomar trabajos (o tu cuenta no está activa).']);
        }
        DB::transaction(function () use ($orden, $tecnico) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if ($orden->tecnico_id !== null) {
                throw ValidationException::withMessages(['orden' => $orden->tecnico_id === $tecnico->id
                    ? 'Ya tenés esta orden.' : self::mensajeTomada($orden)]);
            }
            if (! in_array($orden->estado, self::ESTADOS_TOMABLES, true)) {
                throw ValidationException::withMessages(['orden' => 'Esta orden no se puede tomar en el estado «'.OrdenReparacion::ESTADOS[$orden->estado].'».']);
            }
            // La actualización condicionada es la que garantiza que gane uno solo, aun sin bloqueo.
            $cambio = OrdenReparacion::query()->whereKey($orden->id)->whereNull('tecnico_id')->update(['tecnico_id' => $tecnico->id, 'updated_at' => now()]);
            if ($cambio !== 1) {
                throw ValidationException::withMessages(['orden' => self::mensajeTomada($orden->fresh())]);
            }
            $orden->tecnico_id = $tecnico->id;
            self::historial($orden, 'tomar', $tecnico->id, null, $tecnico, null);
            RelojOrden::alTomar($orden, $tecnico->id);
            // Recién recibida: al tomarla empieza el diagnóstico (transición válida del mapa).
            if (in_array($orden->estado, ['recibido', 'pendiente_diagnostico'], true)) {
                FlujoOrden::cambiar($orden, 'en_diagnostico', 'Al tomar la orden', $tecnico);
                $orden->refresh();
                // P01: una reparación directa (autorizada al recibirla) pasa directo a reparación.
                // P01d: también la que tiene precio fijo (con precio, el cliente ya aceptó).
                if (FlujoOrden::tieneAutorizacion($orden)) {
                    self::empezarReparacion($orden, $tecnico);
                }
            } elseif ($orden->estado === 'pendiente_reparacion'
                || ($orden->estado === 'esperando_aprobacion' && $orden->cotizaciones()->where('estado', 'aprobada')->exists())) {
                // P01: reparación aceptada por el cliente → al tomarla queda en proceso.
                self::empezarReparacion($orden, $tecnico);
            }
            // «Esperando repuesto» conserva su estado: quien la toma queda responsable de conseguirlo.
        });
    }

    /**
     * P01: intenta pasar a «En reparación»; si falta algún requisito (FlujoOrden), queda como está.
     * El asistente toma la orden sin empezar la reparación (no tiene «ordenes.trabajar»).
     */
    private static function empezarReparacion(OrdenReparacion $orden, User $tecnico): void
    {
        if (Permisos::rol($tecnico) === 'asistente' && ! $tecnico->tieneCapacidad('ordenes.trabajar')) {
            return;
        }
        try {
            DB::transaction(fn () => FlujoOrden::cambiar($orden, 'en_reparacion', 'Al tomar la orden (reparación autorizada)', $tecnico));
        } catch (ValidationException) {
            // Sin la autorización vigente o con una cotización esperando respuesta: sigue en su estado.
        }
    }

    /** «La tomó Ana a las 10:32»: el responsable actual de la orden. */
    public static function mensajeTomada(?OrdenReparacion $orden): string
    {
        $nombre = $orden?->tecnico_id ? User::query()->whereKey($orden->tecnico_id)->value('name') : null;
        if ($nombre === null) {
            return 'Otro usuario ya tomó esta orden.';
        }
        $cuando = $orden->asignaciones()->where('tecnico_id', $orden->tecnico_id)->latest('id')->value('created_at');

        return "Esta orden ya la tomó {$nombre}".($cuando ? ' ('.Carbon::parse($cuando)->setTimezone(CuentaCorriente::ZONA)->format('d/m H:i').')' : '')
            .'. Para cambiar el responsable, usá la reasignación.';
    }

    /** ¿Puede dejarla sin técnico? El que la tiene, quien asigna o el superadministrador; nunca una terminada. */
    public static function puedeLiberar(OrdenReparacion $orden, User $usuario): bool
    {
        return $orden->tecnico_id !== null && ! in_array($orden->estado, self::ESTADOS_FINALES, true) && self::disponeDe($orden, $usuario);
    }

    /** Como puedeLiberar(), pero respeta la vista de trabajo elegida. Solo para armar pantallas. */
    public static function muestraLiberar(OrdenReparacion $orden, User $usuario): bool
    {
        return self::puedeLiberar($orden, $usuario) && ($orden->tecnico_id === $usuario->id || VistaPreviaRol::muestra($usuario, 'ordenes.asignar'));
    }

    /** ¿Puede pasársela a otro técnico? Las mismas personas que la pueden liberar. */
    private static function disponeDe(OrdenReparacion $orden, User $usuario): bool
    {
        return $orden->tecnico_id === $usuario->id || $usuario->esSuperadmin() || $usuario->can('ordenes.asignar');
    }

    /**
     * Pasa la orden a otro técnico: un simple traspaso o contando el trabajo que ya se hizo (queda en las notas y en el
     * historial de responsables). Quien la recibe tiene que ser de su nivel o menor (Jerarquia).
     */
    public static function traspasar(OrdenReparacion $orden, int $nuevoId, User $usuario, ?string $trabajo = null): string
    {
        $trabajo = trim((string) $trabajo) !== '' ? trim((string) $trabajo) : null;

        return DB::transaction(function () use ($orden, $nuevoId, $usuario, $trabajo) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if ($orden->tecnico_id === null) {
                throw ValidationException::withMessages(['tecnico_id' => 'La orden no tiene técnico: se toma o se asigna.']);
            }
            if (! self::disponeDe($orden, $usuario)) {
                throw ValidationException::withMessages(['tecnico_id' => 'Solo podés pasar una orden que tengas vos.']);
            }
            if (! in_array($orden->estado, self::ESTADOS_TOMABLES, true)) {
                throw ValidationException::withMessages(['tecnico_id' => 'La orden ya está terminada: no se pasa a otro técnico.']);
            }
            if ($orden->tecnico_id === $nuevoId) {
                throw ValidationException::withMessages(['tecnico_id' => 'La orden ya la tiene esa persona: elegí otro técnico.']);
            }
            $nuevo = self::exigirTecnico($nuevoId);
            Jerarquia::exigirAsignable($usuario, $nuevo);
            $anterior = $orden->tecnico_id;
            $orden->forceFill(['tecnico_id' => $nuevoId])->save();
            self::historial($orden, 'traspasar', $nuevoId, $anterior, $usuario, $trabajo === null ? null : 'Trabajo realizado: '.$trabajo);
            if ($trabajo !== null && Etapa22::migrada()) {
                OrdenNota::create(['orden_id' => $orden->id, 'user_id' => $usuario->id, 'created_at' => now(),
                    'texto' => mb_substr("Pasó la orden a {$nuevo->name}. Trabajo realizado: {$trabajo}", 0, 2000)]);
            }
            RelojOrden::alReasignar($orden, $nuevoId);

            return "Orden {$orden->numero} pasada a {$nuevo->name}.";
        });
    }

    /**
     * El técnico libera una orden que tiene. P01d: el motivo es opcional; el historial guarda
     * igual usuario, fecha y hora. Quien puede asignar (y el Admin programador) libera cualquiera.
     */
    public static function liberar(OrdenReparacion $orden, User $tecnico, ?string $motivo = null): void
    {
        DB::transaction(function () use ($orden, $tecnico, $motivo) {
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if ($orden->tecnico_id === null) {
                throw ValidationException::withMessages(['orden' => 'La orden no tiene técnico: no hay nada que liberar.']);
            }
            if (! self::disponeDe($orden, $tecnico)) {
                throw ValidationException::withMessages(['orden' => 'Solo podés liberar una orden que tengas vos.']);
            }
            $anterior = $orden->tecnico_id;
            if (in_array($orden->estado, self::ESTADOS_FINALES, true)) {
                throw ValidationException::withMessages(['orden' => 'La orden ya está terminada: no se libera.']);
            }
            $motivo = trim((string) $motivo);
            $orden->forceFill(['tecnico_id' => null])->save();
            self::historial($orden, 'liberar', null, $anterior, $tecnico, $motivo !== '' ? $motivo : null);
            RelojOrden::alReasignar($orden, null); // se cierra su tramo; toma_at se conserva
        });
    }

    /**
     * Asignación implícita: quien diagnostica o repara una orden sin técnico queda asignado,
     * solo si es técnico (antes se asignaba a cualquiera).
     */
    public static function asignarSiCorresponde(OrdenReparacion $orden, User $usuario, string $motivo = 'Al registrar el diagnóstico'): void
    {
        if ($orden->tecnico_id === null && self::esTecnico($usuario)) {
            $cambio = OrdenReparacion::query()->whereKey($orden->id)->whereNull('tecnico_id')->update(['tecnico_id' => $usuario->id, 'updated_at' => now()]);
            if ($cambio === 1) {
                $orden->tecnico_id = $usuario->id;
                self::historial($orden, 'tomar', $usuario->id, null, $usuario, $motivo);
                RelojOrden::alTomar($orden, $usuario->id);
            }
        }
    }

    /**
     * Órdenes con un técnico que hoy no puede recibir órdenes (sin rol Técnico o desactivado).
     *
     * @return list<array{id: int, numero: string, estado: string, tecnico_id: int, tecnico: ?string, motivo: string}>
     */
    public static function asignacionesInvalidas(): array
    {
        return OrdenReparacion::query()->whereNotNull('tecnico_id')->with('tecnico:id,name,activo')->orderBy('id')->get(['id', 'numero', 'estado', 'tecnico_id'])
            ->reject(fn (OrdenReparacion $o) => self::puedeTomar($o->tecnico))
            ->map(fn (OrdenReparacion $o) => [
                'id' => $o->id, 'numero' => $o->numero, 'estado' => $o->estado, 'tecnico_id' => $o->tecnico_id, 'tecnico' => $o->tecnico?->name,
                'motivo' => $o->tecnico === null ? 'el usuario no existe' : (! ($o->tecnico->activo ?? true) ? 'cuenta desactivada' : 'no tiene el rol Técnico'),
            ])->values()->all();
    }

    public static function historial(OrdenReparacion $orden, string $accion, ?int $tecnicoId, ?int $anteriorId, User $usuario, ?string $motivo): void
    {
        OrdenAsignacion::create([
            'orden_id' => $orden->id, 'accion' => $accion, 'tecnico_id' => $tecnicoId, 'tecnico_anterior_id' => $anteriorId,
            'user_id' => $usuario->id, 'motivo' => $motivo, 'created_at' => now(),
        ]);
        $nombre = $tecnicoId ? User::query()->whereKey($tecnicoId)->value('name') : null;
        RegistroActividad::registrar('ordenes', 'asignacion', 'info', match ($accion) {
            'tomar' => "{$usuario->name} tomó la orden {$orden->numero}",
            'liberar' => "{$usuario->name} liberó la orden {$orden->numero}",
            'quitar' => "Orden {$orden->numero} sin técnico asignado",
            'traspasar' => "{$usuario->name} pasó la orden {$orden->numero} a {$nombre}",
            default => "Orden {$orden->numero} asignada a {$nombre}",
        }, ['sujeto' => $orden, 'usuario' => $usuario, 'descripcion' => $motivo]);
    }
}
