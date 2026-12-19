<?php

namespace App\Support\Novedades;

use App\Models\Ajuste;
use App\Models\Auditoria;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Cuándo y a quién se muestra cada novedad del Catalogo.
 *
 * - Activación: ajuste «novedades» (base real) = {clave: {activa, activada_en, por}}. Nace desactivada.
 * - Visto: users.preferencias['novedades'][clave] = fecha en que la cerró.
 * - Pendiente: activa, no vista desde la última activación, con alguna de sus capacidades y del sector de la página.
 *   Desactivar y volver a activar la muestra otra vez a todos.
 */
final class Novedades
{
    public const AJUSTE = 'novedades';

    /** Ruta de Inicio: ahí se muestran las novedades del menú (sector «inicio»). */
    public const RUTA_INICIO = 'panel';

    /**
     * Novedades que la persona todavía no vio, para la página que abrió.
     *
     * @return list<array<string, mixed>>
     */
    public static function pendientes(?User $usuario, ?string $ruta): array
    {
        if ($usuario === null || $ruta === null) {
            return [];
        }
        $estado = self::estado();
        $vistas = $usuario->preferencias['novedades'] ?? [];

        $pendientes = array_filter(self::activasPara($usuario), function ($n) use ($estado, $vistas, $ruta) {
            $activadaEn = $estado[$n['clave']]['activada_en'] ?? null;
            $vista = $vistas[$n['clave']] ?? null;

            return self::delSector($n, $ruta) && ($vista === null || Carbon::parse($vista)->lt(Carbon::parse($activadaEn)));
        });

        return array_values(array_map(fn ($n) => self::paraFrontend($n, $n['pasos']), $pendientes));
    }

    /**
     * Todas las activas que la persona puede ver (enlace «Novedades» del menú de usuario), la más nueva primero.
     *
     * @return list<array<string, mixed>>
     */
    public static function visibles(User $usuario): array
    {
        return array_map(fn ($n) => self::paraFrontend($n, $n['pasos']), self::activasPara($usuario));
    }

    /**
     * Activas que la persona puede ver, con solo los pasos permitidos, la más nueva primero (datos del catálogo).
     *
     * @return list<array<string, mixed>>
     */
    private static function activasPara(User $usuario): array
    {
        $estado = self::estado();

        $lista = [];
        foreach (Catalogo::todas() as $n) {
            if (! ($estado[$n['clave']]['activa'] ?? false) || ! self::puede($usuario, $n['capacidades'])) {
                continue;
            }
            $n['pasos'] = array_values(array_filter($n['pasos'], fn ($p) => ! isset($p['capacidades']) || self::puede($usuario, $p['capacidades'])));
            if ($n['pasos'] !== []) {
                $lista[] = $n;
            }
        }
        usort($lista, fn ($a, $b) => strcmp($b['fecha'], $a['fecha']));

        return $lista;
    }

    /** @param  list<string>  $claves */
    public static function marcarVistas(User $usuario, array $claves): void
    {
        $validas = array_column(Catalogo::todas(), 'clave');
        $preferencias = $usuario->preferencias ?? [];
        foreach (array_intersect($claves, $validas) as $clave) {
            $preferencias['novedades'][$clave] = now()->toIso8601String();
        }
        // forceFill: «preferencias» no es asignable en masa desde formularios de perfil.
        $usuario->forceFill(['preferencias' => $preferencias])->save();
    }

    /** Activa (se muestra una vez a cada uno, de nuevo) o desactiva una novedad. */
    public static function cambiar(string $clave, bool $activa, User $usuario): void
    {
        if (! in_array($clave, array_column(Catalogo::todas(), 'clave'), true)) {
            throw new InvalidArgumentException("No existe la novedad «{$clave}».");
        }
        $estado = self::estado();
        $antes = $estado[$clave] ?? ['activa' => false];
        $estado[$clave] = $activa
            ? ['activa' => true, 'activada_en' => now()->toIso8601String(), 'por' => $usuario->name]
            : ['activa' => false, 'activada_en' => $antes['activada_en'] ?? null, 'por' => $usuario->name];
        // El ajuste y su registro, juntos (los dos viven en la base real). La entidad auditada es quien la cambia: el
        // ajuste tiene clave de texto y auditoria.entidad_id es numérica.
        DB::connection(config('database.real'))->transaction(function () use ($estado, $clave, $antes, $activa, $usuario) {
            Ajuste::guardar(self::AJUSTE, $estado, $usuario);
            Auditoria::registrar($activa ? 'novedad.activada' : 'novedad.desactivada', $usuario,
                ['novedad' => $clave] + $antes, ['novedad' => $clave] + $estado[$clave], null, $usuario);
        });
    }

    /**
     * Catálogo con su estado, para Ajustes → Novedades (todos los pasos, para la vista previa).
     *
     * @return list<array<string, mixed>>
     */
    public static function paraAjustes(): array
    {
        $estado = self::estado();
        $usuarios = User::query()->whereNotNull('preferencias')->pluck('preferencias');

        $lista = array_map(function ($n) use ($estado, $usuarios) {
            $activadaEn = $estado[$n['clave']]['activada_en'] ?? null;
            $vieron = $activadaEn === null ? 0 : $usuarios->filter(fn ($p) => isset($p['novedades'][$n['clave']])
                && ! Carbon::parse($p['novedades'][$n['clave']])->lt(Carbon::parse($activadaEn)))->count();

            return self::paraFrontend($n, $n['pasos']) + [
                'activa' => (bool) ($estado[$n['clave']]['activa'] ?? false),
                'por' => $estado[$n['clave']]['por'] ?? null,
                'vieron' => $vieron,
                'sector_texto' => $n['sector'] === 'inicio' ? 'Inicio (menú)' : implode(', ', (array) $n['sector']),
            ];
        }, Catalogo::todas());
        usort($lista, fn ($a, $b) => strcmp($b['fecha'], $a['fecha']));

        return $lista;
    }

    /** @return array<string, array{activa?: bool, activada_en?: ?string, por?: ?string}> */
    private static function estado(): array
    {
        return (array) Ajuste::leer(self::AJUSTE, []);
    }

    /** @param  array<string, mixed>  $n */
    private static function delSector(array $n, string $ruta): bool
    {
        $sectores = $n['sector'] === 'inicio' ? [self::RUTA_INICIO] : (array) $n['sector'];

        return Str::is($sectores, $ruta);
    }

    /** @param  list<string>  $capacidades */
    private static function puede(User $usuario, array $capacidades): bool
    {
        foreach ($capacidades as $capacidad) {
            if ($usuario->can($capacidad)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $n
     * @param  list<array<string, mixed>>  $pasos
     * @return array<string, mixed>
     */
    private static function paraFrontend(array $n, array $pasos): array
    {
        return [
            'clave' => $n['clave'],
            'fecha' => $n['fecha'],
            'titulo' => $n['titulo'],
            'pasos' => array_map(fn ($p) => ['imagen' => asset($p['imagen']), 'texto' => $p['texto']], $pasos),
        ];
    }
}
