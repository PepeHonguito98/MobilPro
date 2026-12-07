<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Configuración central del sistema (clave → valor JSON). Vive siempre en la base
 * real, aunque el usuario esté en modo simulación. Ver App\Support\Ajustes\Apariencia.
 */
class Ajuste extends Model
{
    protected $table = 'ajustes';

    protected $primaryKey = 'clave';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['valor' => 'array'];
    }

    public function getConnectionName(): ?string
    {
        return config('database.real');
    }

    public static function leer(string $clave, mixed $porDefecto = null): mixed
    {
        return static::query()->find($clave)?->valor ?? $porDefecto;
    }

    public static function guardar(string $clave, mixed $valor, ?User $usuario = null): void
    {
        static::query()->updateOrCreate(['clave' => $clave], ['valor' => $valor, 'updated_by' => $usuario?->id]);
    }
}
