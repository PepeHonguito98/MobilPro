<?php

namespace App\Support\Ordenes;

use App\Models\OrdenReparacion;
use App\Models\OrdenTiempo;
use App\Models\User;
use App\Support\Clientes\CuentaCorriente;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cronómetro por orden y tiempos por etapa (etapa 17D).
 *
 * - Iniciar / pausar / reanudar / finalizar abren y cierran tramos en orden_tiempos
 *   (PostgreSQL, UTC). Una persona tiene como máximo UN cronómetro corriendo: para empezar
 *   otro tiene que pausar el que tiene (se controla con su fila de usuario bloqueada).
 * - Un técnico no cronometra una orden asignada a otro técnico.
 * - Si la orden sale del taller (lista, cancelada, sin reparación o entregada), los
 *   cronómetros que siguieran corriendo se cierran solos (cierre «sistema»).
 * - Tiempo calendario por etapa: sale del historial de estados (desde que entró a cada
 *   estado hasta que salió). Tiempo efectivo: la parte de los tramos de trabajo que cae
 *   dentro de cada etapa. Son cifras distintas y se muestran separadas.
 */
final class Cronometro
{
    public static function activo(User $usuario): ?OrdenTiempo
    {
        return OrdenTiempo::query()->where('user_id', $usuario->id)->whereNull('fin')->with('orden:id,numero')->latest('inicio')->first();
    }

    public static function iniciar(OrdenReparacion $orden, User $usuario): OrdenTiempo
    {
        return DB::transaction(function () use ($orden, $usuario) {
            User::query()->whereKey($usuario->id)->lockForUpdate()->first();
            $orden = OrdenReparacion::query()->lockForUpdate()->findOrFail($orden->id);
            if (! in_array($orden->estado, Tecnicos::ESTADOS_TOMABLES, true)) {
                throw ValidationException::withMessages(['cronometro' => 'La orden no está en trabajo: no se cronometra.']);
            }
            if ($orden->tecnico_id !== null && $orden->tecnico_id !== $usuario->id && Tecnicos::esTecnico($usuario)) {
                throw ValidationException::withMessages(['cronometro' => 'La orden está asignada a otro técnico.']);
            }
            $abierto = OrdenTiempo::query()->where('user_id', $usuario->id)->whereNull('fin')->with('orden:id,numero')->first();
            if ($abierto !== null) {
                throw ValidationException::withMessages(['cronometro' => $abierto->orden_id === $orden->id
                    ? 'El cronómetro de esta orden ya está corriendo.'
                    : "Tenés el cronómetro corriendo en {$abierto->orden->numero}. Pausalo antes de empezar otro."]);
            }
            Tecnicos::asignarSiCorresponde($orden, $usuario);

            return OrdenTiempo::create(['orden_id' => $orden->id, 'user_id' => $usuario->id, 'estado_orden' => $orden->estado, 'inicio' => now()]);
        });
    }

    /** Pausa (cierre «pausa») o finaliza (cierre «fin») el cronómetro de la persona en esta orden. */
    public static function detener(OrdenReparacion $orden, User $usuario, string $cierre): void
    {
        DB::transaction(function () use ($orden, $usuario, $cierre) {
            User::query()->whereKey($usuario->id)->lockForUpdate()->first();
            $abierto = OrdenTiempo::query()->where('orden_id', $orden->id)->where('user_id', $usuario->id)->whereNull('fin')->lockForUpdate()->first();
            if ($abierto !== null) {
                self::cerrar($abierto, $cierre);

                return;
            }
            $ultimo = OrdenTiempo::query()->where('orden_id', $orden->id)->where('user_id', $usuario->id)->latest('id')->first();
            if ($cierre === 'fin' && $ultimo !== null && $ultimo->cierre !== 'fin') {
                // Finalizar estando en pausa: el último tramo pasa a marcar el fin del trabajo.
                OrdenTiempo::query()->whereKey($ultimo->id)->update(['cierre' => 'fin', 'updated_at' => now()]);

                return;
            }
            throw ValidationException::withMessages(['cronometro' => $cierre === 'fin' && $ultimo?->cierre === 'fin'
                ? 'El trabajo ya estaba finalizado.' : 'El cronómetro no está corriendo.']);
        });
    }

    /** La orden salió del taller: se cierran los cronómetros que siguieran corriendo. */
    public static function cerrarDeOrden(OrdenReparacion $orden): void
    {
        OrdenTiempo::query()->where('orden_id', $orden->id)->whereNull('fin')->get()->each(fn (OrdenTiempo $t) => self::cerrar($t, 'sistema'));
    }

    /**
     * Estado del cronómetro de la persona en la orden y totales de la orden.
     *
     * @return array<string, mixed>
     */
    public static function resumen(OrdenReparacion $orden, ?User $usuario): array
    {
        $tramos = OrdenTiempo::query()->where('orden_id', $orden->id)->with('usuario:id,name')->orderBy('inicio')->get();
        $mios = $usuario ? $tramos->where('user_id', $usuario->id) : collect();
        $abierto = $mios->firstWhere('fin', null);
        $ultimo = $mios->last();

        return [
            'estado' => match (true) {
                $abierto !== null => 'en_curso',
                $ultimo === null => 'sin_iniciar',
                $ultimo->cierre === 'fin' || $ultimo->cierre === 'sistema' => 'finalizado',
                default => 'pausado',
            },
            'desde' => $abierto?->inicio->toIso8601String(),
            'mis_segundos_cerrados' => (int) $mios->whereNotNull('fin')->sum(fn (OrdenTiempo $t) => $t->duracion()),
            'total_segundos' => (int) $tramos->sum(fn (OrdenTiempo $t) => $t->duracion()),
            'por_persona' => $tramos->groupBy('user_id')->map(fn ($g) => [
                'nombre' => $g->first()->usuario?->name ?? 'Usuario', 'segundos' => (int) $g->sum(fn (OrdenTiempo $t) => $t->duracion()),
                'corriendo' => $g->contains(fn (OrdenTiempo $t) => $t->fin === null),
            ])->values()->all(),
            'etapas' => self::etapas($orden, $tramos),
        ];
    }

    /**
     * Tiempo calendario y efectivo por estado, desde el historial.
     *
     * @return list<array{estado: string, texto: string, calendario: int, efectivo: int}>
     */
    public static function etapas(OrdenReparacion $orden, $tramos = null): array
    {
        $tramos ??= OrdenTiempo::query()->where('orden_id', $orden->id)->get();
        $cambios = $orden->historial()->get(['estado_anterior', 'estado_nuevo', 'created_at']);
        // fecha_ingreso está en hora local: a UTC para comparar con created_at.
        $desde = Carbon::parse($orden->fecha_ingreso->format('Y-m-d H:i:s'), CuentaCorriente::ZONA)->utc();
        $estado = 'recibido';
        $intervalos = [];
        foreach ($cambios as $c) {
            if ($c->estado_anterior === null) {
                $desde = $c->created_at->copy()->utc();
                $estado = $c->estado_nuevo;

                continue;
            }
            $hasta = $c->created_at->copy()->utc();
            $intervalos[] = [$estado, $desde, $hasta->greaterThan($desde) ? $hasta : $desde];
            $estado = $c->estado_nuevo;
            $desde = $hasta;
        }
        if ($estado !== 'entregado') {
            $intervalos[] = [$estado, $desde, now()->utc()];
        }

        $res = [];
        foreach ($intervalos as [$e, $ini, $fin]) {
            $res[$e] ??= ['estado' => $e, 'texto' => OrdenReparacion::ESTADOS[$e] ?? $e, 'calendario' => 0, 'efectivo' => 0];
            $res[$e]['calendario'] += max(0, (int) $ini->diffInSeconds($fin, true));
            foreach ($tramos as $t) {
                $a = $t->inicio->copy()->utc()->max($ini);
                $b = ($t->fin ?? now())->copy()->utc()->min($fin);
                if ($b->greaterThan($a)) {
                    $res[$e]['efectivo'] += (int) $a->diffInSeconds($b, true);
                }
            }
        }

        return array_values($res);
    }

    private static function cerrar(OrdenTiempo $t, string $cierre): void
    {
        $fin = now();
        OrdenTiempo::query()->whereKey($t->id)->whereNull('fin')->update([
            'fin' => $fin, 'cierre' => $cierre, 'segundos' => max(0, (int) $t->inicio->diffInSeconds($fin, true)), 'updated_at' => $fin,
        ]);
    }
}
