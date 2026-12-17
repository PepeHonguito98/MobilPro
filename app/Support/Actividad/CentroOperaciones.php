<?php

namespace App\Support\Actividad;

use App\Models\Actividad;
use App\Models\SimulacionEvento;
use App\Models\User;
use App\Support\Demo\Entorno;
use App\Support\Demo\ModoDemo;
use App\Support\Simulacion\Motor\SupervisorMotor;
use App\Support\Simulacion\Simulador;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Centro de operaciones (etapa 14): eventos, alertas y lecturas.
 *
 * Lee la base del modo en el que está quien mira: la real, o la demo si tiene la
 * simulación activa (y entonces todo se marca como demostración). Los eventos de
 * sesiones son solo para quien administra.
 */
final class CentroOperaciones
{
    /** Las alertas cuentan como "sin leer" durante una semana. */
    public const DIAS_ALERTAS = 7;

    /** @return Builder<Actividad> */
    public static function visibles(User $usuario): Builder
    {
        return Actividad::query()->when(! self::esAdmin($usuario), fn (Builder $q) => $q->where('solo_admin', false));
    }

    /**
     * @param  array{nivel?: ?string, modulo?: ?string, alertas?: bool, no_leidas?: bool, desde?: ?string, hasta?: ?string, origen?: ?string}  $filtros
     * @return array<int, array<string, mixed>>
     */
    public static function eventos(User $usuario, array $filtros = [], ?int $despuesDe = null, ?int $antesDe = null, int $limite = 40): array
    {
        $q = self::visibles($usuario)
            ->when($despuesDe, fn (Builder $q) => $q->where('id', '>', $despuesDe))
            ->when($antesDe, fn (Builder $q) => $q->where('id', '<', $antesDe))
            ->when(! empty($filtros['nivel']) && array_key_exists($filtros['nivel'], Actividad::NIVELES), fn (Builder $q) => $q->where('nivel', $filtros['nivel']))
            ->when(! empty($filtros['modulo']) && array_key_exists($filtros['modulo'], Actividad::MODULOS), fn (Builder $q) => $q->where('modulo', $filtros['modulo']))
            ->when(! empty($filtros['alertas']), fn (Builder $q) => $q->whereIn('nivel', Actividad::ALERTAS))
            ->when(! empty($filtros['no_leidas']), fn (Builder $q) => self::sinLeer($q, $usuario))
            ->when(($filtros['origen'] ?? null) === 'simulador', fn (Builder $q) => $q->where('simulada', true))
            ->when(($filtros['origen'] ?? null) === 'personas', fn (Builder $q) => $q->where('simulada', false))
            ->when(self::fecha($filtros['desde'] ?? null), fn (Builder $q, Carbon $d) => $q->where('created_at', '>=', $d->startOfDay()))
            ->when(self::fecha($filtros['hasta'] ?? null), fn (Builder $q, Carbon $h) => $q->where('created_at', '<=', $h->endOfDay()))
            ->orderByDesc('id')
            ->limit(max(1, min($limite, 100)));

        $filas = $q->get();
        $leidas = DB::table('actividad_lecturas')->where('user_id', $usuario->id)->whereIn('actividad_id', $filas->pluck('id'))->pluck('actividad_id')->flip();

        return $filas->map(fn (Actividad $a) => self::paraMostrar($a, isset($leidas[$a->id])))->all();
    }

    /** @return array<string, mixed> */
    public static function paraMostrar(Actividad $a, bool $leida): array
    {
        return [
            'id' => $a->id,
            'fecha' => $a->created_at->toIso8601String(),
            'actor' => $a->actor ?? 'Sistema',
            'modulo' => $a->modulo,
            'modulo_texto' => Actividad::MODULOS[$a->modulo] ?? $a->modulo,
            'accion' => $a->accion,
            'nivel' => $a->nivel,
            'titulo' => $a->titulo,
            'descripcion' => $a->descripcion,
            'simulada' => $a->simulada,
            'alerta' => in_array($a->nivel, Actividad::ALERTAS, true),
            'leida' => $leida,
            'enlace' => self::enlace($a),
        ];
    }

    /** Contadores del botón del encabezado. */
    public static function contadores(User $usuario): array
    {
        $alertas = self::sinLeer(self::visibles($usuario)->whereIn('nivel', Actividad::ALERTAS), $usuario)->count();

        return [
            'alertas_sin_leer' => $alertas,
            'ultimo_id' => (int) self::visibles($usuario)->max('id'),
            'conectados' => collect(Presencia::lista($usuario))->where('estado', '!=', 'desconectado')->count(),
            'demo' => Entorno::dePrueba(),
        ];
    }

    /** @param  int[]|null  $ids  null = todas las alertas sin leer visibles */
    public static function marcarLeidas(User $usuario, ?array $ids): int
    {
        $q = self::sinLeer(self::visibles($usuario)->whereIn('nivel', Actividad::ALERTAS), $usuario);
        if ($ids !== null) {
            $q->whereIn('id', array_map('intval', $ids));
        }
        $pendientes = $q->limit(1000)->pluck('id');
        $ahora = now();
        DB::table('actividad_lecturas')->insertOrIgnore($pendientes->map(fn ($id) => ['user_id' => $usuario->id, 'actividad_id' => $id, 'created_at' => $ahora])->all());

        return $pendientes->count();
    }

    /**
     * Actores del simulador (solo en modo simulación): qué hizo cada uno por última vez.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function actoresSimulacion(): array
    {
        if (! ModoDemo::activo() || ! config('simulacion.personas')) {
            return [];
        }
        // Etapa R0: «conectado» solo si el motor está funcionando de verdad (proceso vivo y latiendo).
        $funcionando = Schema::connection(ModoDemo::CONEXION)->hasTable('simulacion_motor') && SupervisorMotor::diagnostico()['salud'] === 'funcionando';
        $eventos = SimulacionEvento::query()->where('rol', '!=', 'sistema')->orderByDesc('id')->limit(80)->get();
        $actores = [];
        foreach ($eventos as $e) {
            $actores[$e->actor] ??= [
                'nombre' => $e->actor,
                'iniciales' => Presencia::iniciales($e->actor),
                'rol_texto' => Simulador::ROLES[$e->rol] ?? $e->rol,
                'estado' => $funcionando ? 'conectado' : 'inactivo',
                'haciendo' => $e->accion,
                'detalle' => $e->referencia ?? $e->entidad,
                'hora' => $e->hora->format('H:i'),
            ];
        }

        return array_values($actores);
    }

    private static function sinLeer(Builder $q, User $usuario): Builder
    {
        return $q->where('created_at', '>=', now()->subDays(self::DIAS_ALERTAS))
            ->whereNotExists(fn ($s) => $s->from('actividad_lecturas')->whereColumn('actividad_lecturas.actividad_id', 'actividades.id')->where('actividad_lecturas.user_id', $usuario->id));
    }

    private static function enlace(Actividad $a): ?string
    {
        if ($a->sujeto_id === null) {
            return null;
        }

        return match ($a->sujeto_type) {
            'orden' => route('panel.ordenes.show', $a->sujeto_id),
            'venta' => route('panel.ventas.show', $a->sujeto_id),
            'articulo' => route('panel.inventario.edit', $a->sujeto_id),
            'equipo' => route('panel.equipos.edit', $a->sujeto_id),
            'App\\Models\\Cliente' => route('panel.clientes.show', $a->sujeto_id),
            default => null,
        };
    }

    private static function esAdmin(User $usuario): bool
    {
        return $usuario->tieneCapacidad('auditoria.ver');
    }

    private static function fecha(?string $valor): ?Carbon
    {
        if ($valor === null || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', $valor);
        } catch (\Throwable) {
            return null;
        }
    }
}
