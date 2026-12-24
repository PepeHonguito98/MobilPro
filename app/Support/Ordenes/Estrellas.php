<?php

namespace App\Support\Ordenes;

use App\Models\Ajuste;
use App\Models\OrdenEstrella;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Support\Actividad\RegistroActividad;
use App\Support\Clientes\CuentaCorriente;
use App\Support\Esquema\Estrellas as EsquemaEstrellas;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Estrellas del taller. Quien pacta las órdenes («ordenes.pactar»: Programador, socio y vendedor) marca con su estrella
 * las que quiere priorizar, con una fecha interna opcional. Las marcadas van primero en el taller.
 *
 * - Cada persona tiene un límite de estrellas en uso (Ajustes → Preferencias, lo cambia el Programador).
 * - Al entregar o abandonar la orden, su estrella deja de contar y de mostrarse (no se borra).
 * - La fecha no toca la fecha estimada ni la pactada con el cliente.
 */
final class Estrellas
{
    public const CLAVE_LIMITE = 'estrellas.limite';

    public const LIMITE_POR_DEFECTO = 3;

    public const LIMITE_MAXIMO = 20;

    /** Estados en los que la orden ya no está en el taller. */
    public const FUERA_DEL_TALLER = ['entregado', 'abandonada'];

    public static function limite(): int
    {
        return max(1, min(self::LIMITE_MAXIMO, (int) Ajuste::leer(self::CLAVE_LIMITE, self::LIMITE_POR_DEFECTO)));
    }

    public static function cambiarLimite(int $limite, User $usuario): void
    {
        $anterior = self::limite();
        Ajuste::guardar(self::CLAVE_LIMITE, $limite, $usuario);
        RegistroActividad::registrar('ordenes', 'estrellas_limite', 'info', "Límite de estrellas del taller: {$anterior} → {$limite}", ['usuario' => $usuario]);
    }

    /** Estrellas de la persona sobre órdenes que siguen en el taller. */
    public static function usadas(User $usuario): int
    {
        return EsquemaEstrellas::migrada() ? self::activas()->where('orden_estrellas.user_id', $usuario->id)->count() : 0;
    }

    /** Pone la estrella (o cambia su fecha, si ya la tenía). */
    public static function poner(OrdenReparacion $orden, User $usuario, ?string $fecha): void
    {
        if (in_array($orden->estado, self::FUERA_DEL_TALLER, true)) {
            throw ValidationException::withMessages(['estrella' => 'La orden ya no está en el taller.']);
        }
        DB::transaction(function () use ($orden, $usuario, $fecha) {
            // Las estrellas de la persona, bloqueadas: dos clics a la vez no pasan el límite.
            $mias = self::activas()->where('orden_estrellas.user_id', $usuario->id)->lockForUpdate()->pluck('orden_estrellas.orden_id');
            if (! $mias->contains($orden->id) && $mias->count() >= ($limite = self::limite())) {
                throw ValidationException::withMessages(['estrella' => "Ya usaste tus {$limite} estrellas: quitá una antes de marcar otra."]);
            }
            OrdenEstrella::query()->updateOrCreate(['orden_id' => $orden->id, 'user_id' => $usuario->id], ['fecha' => $fecha]);
        });
        RegistroActividad::registrar('ordenes', 'estrella_puesta', 'info', "Estrella en {$orden->numero}".($fecha ? ' para el '.CarbonImmutable::parse($fecha)->format('d/m/Y') : ''), [
            'usuario' => $usuario, 'sujeto' => $orden,
        ]);
    }

    public static function quitar(OrdenReparacion $orden, User $usuario): void
    {
        if (OrdenEstrella::query()->where('orden_id', $orden->id)->where('user_id', $usuario->id)->delete() > 0) {
            RegistroActividad::registrar('ordenes', 'estrella_quitada', 'info', "Estrella quitada de {$orden->numero}", ['usuario' => $usuario, 'sujeto' => $orden]);
        }
    }

    /**
     * Estrellas de esas órdenes, la fecha más próxima primero (sin fecha al final).
     *
     * @param  list<int>  $ordenes
     * @return array<int, list<array{user_id: int, nombre: string, fecha: ?string, fecha_iso: ?string}>>
     */
    public static function deOrdenes(array $ordenes): array
    {
        if ($ordenes === [] || ! EsquemaEstrellas::migrada()) {
            return [];
        }
        $filas = OrdenEstrella::query()->whereIn('orden_id', $ordenes)
            ->orderByRaw('CASE WHEN fecha IS NULL THEN 1 ELSE 0 END')->orderBy('fecha')->orderBy('id')->get();
        // Los usuarios viven en la base real: se buscan aparte.
        $nombres = User::query()->whereIn('id', $filas->pluck('user_id')->unique())->pluck('name', 'id');
        $lista = [];
        foreach ($filas as $e) {
            $lista[$e->orden_id][] = [
                'user_id' => (int) $e->user_id,
                'nombre' => $nombres[$e->user_id] ?? 'Usuario',
                'fecha' => $e->fecha?->format('d/m'),
                'fecha_iso' => $e->fecha?->format('Y-m-d'),
            ];
        }

        return $lista;
    }

    /**
     * Estrellas de una orden para mostrar en un listado, sacadas del mapa de deOrdenes(): null sin la migración o con la
     * orden fuera del taller (ahí no se ponen), lista vacía si nadie la marcó.
     *
     * @param  array<int, list<array{user_id: int, nombre: string, fecha: ?string, fecha_iso: ?string}>>  $mapa
     * @return list<array{user_id: int, nombre: string, fecha: ?string, fecha_iso: ?string}>|null
     */
    public static function paraMostrar(OrdenReparacion $orden, array $mapa): ?array
    {
        return EsquemaEstrellas::migrada() && ! in_array($orden->estado, self::FUERA_DEL_TALLER, true) ? ($mapa[$orden->id] ?? []) : null;
    }

    /** Hoy, en la zona del negocio (para validar la fecha). */
    public static function hoy(): string
    {
        return now(CuentaCorriente::ZONA)->format('Y-m-d');
    }

    /** @return Builder<OrdenEstrella> */
    private static function activas(): Builder
    {
        return OrdenEstrella::query()->join('ordenes_reparacion', 'ordenes_reparacion.id', '=', 'orden_estrellas.orden_id')
            ->whereNotIn('ordenes_reparacion.estado', self::FUERA_DEL_TALLER)->select('orden_estrellas.*');
    }
}
