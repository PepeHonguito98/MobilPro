<?php

namespace App\Support\Demo;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Fotografías ilustrativas de la demo (etapa 14).
 *
 * - Son fotos libres de Wikimedia Commons; la lista, con autor y licencia de cada una,
 *   está en database/data/etapa-14/fotos-demo.json. `php artisan demo:fotos` las baja
 *   (miniaturas de 480 px) a storage/app/private/demo-fotos, que no va a Git.
 * - Solo se muestran con el modo simulación activo: la base real nunca tiene fotos
 *   ficticias, y en la demo no se guarda nada en las tablas (la foto se elige por marca).
 * - Son ilustrativas: no muestran el estado real de ningún equipo y se marcan así.
 */
final class FotosDemo
{
    public const MANIFIESTO = 'database/data/etapa-14/fotos-demo.json';

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $lista = null;

    public static function carpeta(): string
    {
        return storage_path('app/private/demo-fotos');
    }

    /** @return array<int, array<string, mixed>> */
    public static function manifiesto(): array
    {
        if (self::$lista === null) {
            $ruta = base_path(self::MANIFIESTO);
            self::$lista = File::exists($ruta) ? (json_decode(File::get($ruta), true)['fotos'] ?? []) : [];
        }

        return self::$lista;
    }

    /** Fotos ya descargadas. @return array<int, array<string, mixed>> */
    public static function disponibles(): array
    {
        return array_values(array_filter(self::manifiesto(), fn ($f) => File::exists(self::carpeta().'/'.$f['archivo'])));
    }

    /**
     * Foto para un producto de la demo, o null fuera del modo simulación o con el simulador de personas retirado.
     *
     * @param  'equipo'|'modulo'  $tipo
     * @return array{url: string, credito: string}|null
     */
    public static function para(string $tipo, ?string $marca, int $id): ?array
    {
        // Con el simulador retirado la demo muestra lo mismo que la real: solo las fotos cargadas en cada artículo.
        if (! ModoDemo::activo() || ! config('simulacion.personas')) {
            return null;
        }
        $fotos = array_values(array_filter(self::disponibles(), fn ($f) => $f['tipo'] === $tipo));
        if ($fotos === []) {
            return null;
        }
        $marca = Str::upper(trim((string) $marca));
        $deMarca = array_values(array_filter($fotos, fn ($f) => ! empty($f['marca']) && Str::upper($f['marca']) === $marca));
        $genericas = array_values(array_filter($fotos, fn ($f) => empty($f['marca'])));
        $opciones = $deMarca ?: ($genericas ?: $fotos);
        $foto = $opciones[$id % count($opciones)];

        return [
            'url' => route('panel.fotos-demo', $foto['archivo']),
            'credito' => trim(($foto['autor'] ?? '').' — '.($foto['licencia'] ?? '').' (Wikimedia Commons)', ' —'),
        ];
    }

    /** Archivo servible: solo los del manifiesto. */
    public static function ruta(string $archivo): ?string
    {
        foreach (self::manifiesto() as $f) {
            if ($f['archivo'] === $archivo) {
                $ruta = self::carpeta().'/'.$archivo;

                return File::exists($ruta) ? $ruta : null;
            }
        }

        return null;
    }
}
