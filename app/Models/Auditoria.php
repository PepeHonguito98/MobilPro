<?php

namespace App\Models;

use App\Support\Demo\Entorno;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use LogicException;

/**
 * Auditoría de operaciones sensibles (etapa 16A): quién, qué, valor anterior y nuevo,
 * motivo y desde qué IP. Solo se agregan filas; no se modifican ni se borran. Vive en la
 * base real (lo hecho en DEMO o PRUEBA lleva la marca «entorno»).
 *
 * Nunca se guardan contraseñas, tokens ni credenciales de equipos.
 */
class Auditoria extends Model
{
    public const ACCIONES = [
        'usuario.crear' => 'Creó la cuenta',
        'usuario.editar' => 'Editó los datos',
        'usuario.rol' => 'Cambió el rol',
        'usuario.permiso' => 'Cambió un permiso individual',
        'usuario.desactivar' => 'Desactivó la cuenta',
        'usuario.activar' => 'Activó la cuenta',
        'usuario.sesiones' => 'Cerró las sesiones',
        'usuario.invitacion' => 'Envió el enlace para elegir contraseña',
        // Etapa 22: nivel de autoridad individual y cambios de órdenes en una base sin la etapa 22.
        'usuario.nivel' => 'Ajustó el nivel de autoridad',
        'orden.cambio' => 'Cambió un dato de la orden',
        // Reseteo selectivo de datos (Administración → Reseteo de datos) y registro público.
        'datos.reseteo' => 'Reseteó datos (clientes, órdenes o ventas)',
        'usuario.registro' => 'Se registró desde el formulario público',
        'entorno.cambio' => 'Cambió el entorno de trabajo',
        'entorno.sistema' => 'Cambió la base de datos de todo el sistema',
        'entorno.copia' => 'Copió la base real a PRUEBA',
        'local.cerrado' => 'Cerró el local (solo socios y programadores)',
        'local.abierto' => 'Abrió el local',
        'avatar.modo' => 'Encendió o apagó el MODO AVATAR',
        'config.vistas' => 'Cambió las vistas por rol',
        'config.notificaciones' => 'Cambió las notificaciones por rol',
        'inventario.importar' => 'Importó un artículo al inventario',
        'usuario.eliminado' => 'Eliminó la cuenta (MODO AVATAR)',
    ];

    public const UPDATED_AT = null;

    protected $table = 'auditoria';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['antes' => 'array', 'despues' => 'array', 'created_at' => 'datetime'];
    }

    public function getConnectionName(): ?string
    {
        return config('database.real');
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('La auditoría no se modifica.'));
        static::deleting(fn () => throw new LogicException('La auditoría no se borra.'));
    }

    /**
     * @param  array<string, mixed>|null  $antes
     * @param  array<string, mixed>|null  $despues
     */
    public static function registrar(string $accion, Model $entidad, ?array $antes = null, ?array $despues = null, ?string $motivo = null, ?User $actor = null): self
    {
        $actor ??= Auth::user();
        // Vive en la real, así que lo hecho en DEMO o PRUEBA queda identificado.
        if (Entorno::dePrueba()) {
            $despues = ($despues ?? []) + ['entorno' => Entorno::actual()];
        }

        return self::query()->create([
            'actor_id' => $actor?->id,
            'actor' => $actor?->name ?? 'Consola',
            'accion' => $accion,
            'entidad_tipo' => $entidad->getMorphClass(),
            'entidad_id' => $entidad->getKey(),
            'antes' => $antes,
            'despues' => $despues,
            'motivo' => $motivo,
            'ip' => app()->runningInConsole() ? null : request()->ip(),
            'created_at' => now(),
        ]);
    }

    public function actorUsuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
