<?php

namespace App\Support\Ordenes;

use App\Models\Falla;
use App\Models\OrdenReparacion;
use App\Models\TipoEquipo;
use App\Models\User;
use App\Support\Esquema\Etapa22;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Etapa 22: tipos de equipo y catálogo de fallas (configurables en Ajustes).
 *
 * - La orden guarda la CLAVE del tipo (texto): las órdenes anteriores no cambian y un tipo
 *   desactivado se sigue mostrando con su nombre en las órdenes que ya lo usan.
 * - Las fallas del catálogo dependen del tipo y se suman a la falla que declara el cliente
 *   (su texto se conserva tal cual). No son tipos de trabajo ni diagnóstico técnico.
 * - En una base sin la etapa 22 se usan los cuatro tipos fijos de antes y no hay catálogo.
 */
final class TiposEquipo
{
    /** Tipos que identifican el equipo por IMEI (el resto, por número de serie). */
    private const IMEI_SIN_CATALOGO = ['celular', 'tablet'];

    /** @return list<array{clave: string, nombre: string, identificacion: string, activo: bool}> */
    public static function lista(bool $soloActivos = true): array
    {
        if (! Etapa22::migrada()) {
            return collect(OrdenReparacion::TIPOS_DISPOSITIVO)->map(fn ($n, $c) => ['clave' => $c, 'nombre' => $n,
                'identificacion' => in_array($c, self::IMEI_SIN_CATALOGO, true) ? 'imei' : 'serie', 'activo' => true])->values()->all();
        }

        return TipoEquipo::query()->when($soloActivos, fn ($q) => $q->where('activo', true))->orderBy('orden')->orderBy('nombre')->get()
            ->map(fn (TipoEquipo $t) => ['clave' => $t->clave, 'nombre' => $t->nombre, 'identificacion' => $t->identificacion, 'activo' => $t->activo])->all();
    }

    /** @return list<string> claves válidas para una orden NUEVA (solo activos) */
    public static function claves(): array
    {
        return array_column(self::lista(), 'clave');
    }

    /** Nombre de un tipo (también si está desactivado o es anterior al catálogo). */
    public static function nombre(?string $clave): ?string
    {
        if ($clave === null || $clave === '') {
            return null;
        }
        if (Etapa22::migrada() && ($n = TipoEquipo::query()->where('clave', $clave)->value('nombre')) !== null) {
            return $n;
        }

        return OrdenReparacion::TIPOS_DISPOSITIVO[$clave] ?? $clave;
    }

    public static function identificacion(?string $clave): string
    {
        foreach (self::lista(false) as $t) {
            if ($t['clave'] === $clave) {
                return $t['identificacion'];
            }
        }

        return 'serie';
    }

    /**
     * Opciones para el alta: tipos activos con sus fallas activas.
     *
     * @return list<array{valor: string, texto: string, identificacion: string, fallas: list<array{valor: string, texto: string}>}>
     */
    public static function opciones(): array
    {
        $fallas = Etapa22::migrada()
            ? Falla::query()->join('tipos_equipo', 'tipos_equipo.id', '=', 'fallas.tipo_equipo_id')->where('fallas.activo', true)
                ->orderBy('fallas.orden')->orderBy('fallas.nombre')->get(['fallas.id', 'fallas.nombre', 'tipos_equipo.clave'])->groupBy('clave')
            : collect();

        return array_map(fn ($t) => ['valor' => $t['clave'], 'texto' => $t['nombre'], 'identificacion' => $t['identificacion'],
            'fallas' => ($fallas[$t['clave']] ?? collect())->map(fn ($f) => ['valor' => (string) $f->id, 'texto' => $f->nombre])->values()->all()], self::lista());
    }

    /** @return list<array{valor: string, texto: string}> fallas del catálogo elegidas en la orden (también inactivas) */
    public static function fallasDe(OrdenReparacion $orden): array
    {
        if (! Etapa22::migrada()) {
            return [];
        }

        return DB::table('orden_fallas')->join('fallas', 'fallas.id', '=', 'orden_fallas.falla_id')->where('orden_fallas.orden_id', $orden->id)
            ->orderBy('fallas.orden')->get(['fallas.id', 'fallas.nombre', 'fallas.activo'])
            ->map(fn ($f) => ['valor' => (string) $f->id, 'texto' => $f->nombre.($f->activo ? '' : ' (inactiva)')])->values()->all();
    }

    /**
     * Guarda las fallas del catálogo de una orden. Solo fallas activas del tipo de la orden
     * (las que ya tenía se pueden conservar aunque se hayan desactivado).
     *
     * @param  list<int|string>  $ids
     */
    public static function guardarFallas(OrdenReparacion $orden, array $ids, User $usuario, bool $historial = true): void
    {
        if (! Etapa22::migrada()) {
            return;
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (count($ids) > 10) {
            throw ValidationException::withMessages(['fallas' => 'Elegí hasta 10 fallas.']);
        }
        $actuales = DB::table('orden_fallas')->where('orden_id', $orden->id)->pluck('falla_id')->map(fn ($x) => (int) $x)->all();
        $tipoId = TipoEquipo::query()->where('clave', $orden->tipo_dispositivo)->value('id');
        $validos = Falla::query()->whereIn('id', $ids)->where('tipo_equipo_id', $tipoId)
            ->where(fn ($q) => $q->where('activo', true)->orWhereIn('id', $actuales))->pluck('id')->map(fn ($x) => (int) $x)->all();
        if (count($validos) !== count($ids)) {
            throw ValidationException::withMessages(['fallas' => 'Alguna falla elegida no corresponde a este tipo de equipo.']);
        }
        sort($validos);
        $antes = $actuales;
        sort($antes);
        if ($validos === $antes) {
            return;
        }
        $texto = fn (array $x) => $x === [] ? null : Falla::query()->whereIn('id', $x)->orderBy('orden')->pluck('nombre')->implode(', ');
        $anterior = $texto($antes);
        DB::table('orden_fallas')->where('orden_id', $orden->id)->delete();
        DB::table('orden_fallas')->insert(array_map(fn ($id) => ['orden_id' => $orden->id, 'falla_id' => $id], $validos));
        if ($historial) {
            DatosProtegidos::registrarCambio($orden, 'fallas', $anterior, $texto($validos), $usuario);
        }
    }

    // ---------------------------------------------------------------------------------
    // Administración (Ajustes)

    /** @return list<array<string, mixed>> */
    public static function paraAjustes(): array
    {
        if (! Etapa22::migrada()) {
            return [];
        }

        return TipoEquipo::query()->with('fallas')->orderBy('orden')->orderBy('nombre')->get()->map(fn (TipoEquipo $t) => [
            'id' => $t->id, 'clave' => $t->clave, 'nombre' => $t->nombre, 'identificacion' => $t->identificacion, 'activo' => $t->activo, 'orden' => (int) $t->orden,
            'ordenes' => OrdenReparacion::query()->where('tipo_dispositivo', $t->clave)->count(),
            'fallas' => $t->fallas->map(fn (Falla $f) => ['id' => $f->id, 'nombre' => $f->nombre, 'activo' => $f->activo,
                'ordenes' => DB::table('orden_fallas')->where('falla_id', $f->id)->count()])->values()->all(),
        ])->all();
    }

    public static function crearTipo(string $nombre, string $identificacion): TipoEquipo
    {
        Etapa22::exigir();
        $nombre = trim($nombre);
        $clave = mb_substr(preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(Str::ascii($nombre))), 0, 20);
        $clave = trim((string) $clave, '_');
        if ($clave === '' || TipoEquipo::query()->where('clave', $clave)->orWhereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])->exists()) {
            throw ValidationException::withMessages(['nombre' => 'Ya existe un tipo de equipo con ese nombre.']);
        }

        return TipoEquipo::create(['clave' => $clave, 'nombre' => $nombre, 'identificacion' => $identificacion, 'activo' => true,
            'orden' => ((int) TipoEquipo::query()->max('orden')) + 10]);
    }

    public static function crearFalla(TipoEquipo $tipo, string $nombre): Falla
    {
        Etapa22::exigir();
        $nombre = trim($nombre);
        if (Falla::query()->where('tipo_equipo_id', $tipo->id)->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])->exists()) {
            throw ValidationException::withMessages(['nombre' => "«{$tipo->nombre}» ya tiene esa falla."]);
        }

        return Falla::create(['tipo_equipo_id' => $tipo->id, 'nombre' => $nombre, 'activo' => true,
            'orden' => ((int) Falla::query()->where('tipo_equipo_id', $tipo->id)->max('orden')) + 10]);
    }
}
