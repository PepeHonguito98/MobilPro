<?php

namespace App\Support\Avatar;

use App\Models\AvatarIntervencion;
use App\Models\OrdenReparacion;
use App\Models\User;
use App\Models\Venta;
use App\Support\Demo\Entorno;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * MODO AVATAR: facultad extraordinaria del rol Programador para intervenir cualquier orden o
 * venta. No es una capacidad asignable: se controla acá, con el rol verdadero, y se activa con un
 * interruptor en las preferencias de cada Programador.
 */
final class ModoAvatar
{
    public const MODULOS = ['orden' => OrdenReparacion::class, 'venta' => Venta::class];

    /** @var array<string, bool> */
    private static array $cache = [];

    public static function puede(?User $usuario): bool
    {
        return Entorno::puedeCambiar($usuario);
    }

    public static function encendido(?User $usuario): bool
    {
        return self::puede($usuario) && (bool) ($usuario->preferencias['avatar'] ?? false);
    }

    /** Encendido y con la base en uso actualizada. */
    public static function activo(?User $usuario): bool
    {
        return self::encendido($usuario) && self::migrada();
    }

    /** ¿La base en uso tiene la migración 2026_12_22_100000? Sin ella todo funciona como antes. */
    public static function migrada(?string $conexion = null): bool
    {
        $conexion ??= DB::getDefaultConnection();
        $clave = $conexion.'|'.DB::connection($conexion)->getDatabaseName();

        return self::$cache[$clave] ??= DB::connection($conexion)->getSchemaBuilder()->hasTable('avatar_intervenciones');
    }

    public static function olvidar(): void
    {
        self::$cache = [];
    }

    /** Orden o venta, también si está en la papelera. */
    public static function base(string $modulo, int $id): OrdenReparacion|Venta
    {
        $clase = self::MODULOS[$modulo] ?? abort(404);

        return $clase::query()->withoutGlobalScope(Papelera::ALCANCE)->findOrFail($id);
    }

    /** La misma fila, bloqueada; si está en la papelera no se opera (404). */
    public static function bloquear(OrdenReparacion|Venta $base): OrdenReparacion|Venta
    {
        return $base::query()->lockForUpdate()->findOrFail($base->getKey());
    }

    public static function modulo(OrdenReparacion|Venta $base): string
    {
        return $base->getMorphClass();
    }

    /**
     * @param  array<string, mixed>|null  $anterior
     * @param  array<string, mixed>|null  $nuevo
     */
    public static function registrar(OrdenReparacion|Venta $base, string $operacion, ?string $campo, ?array $anterior, ?array $nuevo, Intervencion $i, ?Model $registro = null, ?string $entidad = null): AvatarIntervencion
    {
        return AvatarIntervencion::create([
            'lote' => $i->lote,
            'user_id' => $i->usuario->id,
            'usuario' => $i->usuario->name,
            'entorno' => Entorno::actual(),
            'modulo' => self::modulo($base),
            'modulo_id' => $base->getKey(),
            'referencia' => $base->numero,
            'operacion' => $operacion,
            'entidad' => $entidad ?? self::modulo($base),
            'registro_id' => ($registro ?? $base)->getKey(),
            'campo' => $campo,
            'anterior' => $anterior,
            'nuevo' => $nuevo,
            'motivo' => $i->motivo,
            'recupera_id' => $i->recuperaId,
            'created_at' => now(),
        ]);
    }
}
