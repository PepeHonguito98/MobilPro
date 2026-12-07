<?php

namespace App\Support\Ajustes;

use App\Models\Ajuste;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Identidad visual de MobilPro (etapa 13): logos y tres colores, guardados en la
 * configuración central (tabla ajustes, clave "apariencia").
 *
 * Colores:
 * - Principal: reemplaza la escala "brand" de Tailwind (botones, enlaces, elementos
 *   activos y seleccionados). Se generan los 11 tonos con color-mix(), igual que en la
 *   vista previa (resources/js/lib/tema.ts): un solo criterio en los dos lados.
 * - Secundario y acento: variables --color-secundario y --color-acento (admin.css).
 * - Los colores de estado (éxito, advertencia, error, información) no se tocan.
 * Con los valores originales no se inyecta nada: el diseño queda exactamente igual.
 *
 * Logos: PNG, JPG o WebP (sin SVG, que puede llevar código), hasta 1 MB y entre 16 y
 * 2000 px por lado. Se guardan en el disco privado y se sirven con sesión iniciada.
 */
final class Apariencia
{
    public const CLAVE = 'apariencia';

    public const COLORES_ORIGINALES = [
        'principal' => '#465fff',
        'secundario' => '#1d2939',
        'acento' => '#fb6514',
    ];

    public const LOGOS = [
        'menu' => 'Menú lateral expandido',
        'compacto' => 'Menú lateral contraído (ícono)',
        'comprobante' => 'Comprobantes impresos',
    ];

    /** Mezclas de la escala "brand": tono => [porcentaje del color, con qué se mezcla]. */
    public const ESCALA = [
        50 => [8, 'white'], 100 => [15, 'white'], 200 => [28, 'white'], 300 => [45, 'white'], 400 => [70, 'white'],
        600 => [88, 'black'], 700 => [76, 'black'], 800 => [62, 'black'], 900 => [50, 'black'], 950 => [32, 'black'],
    ];

    /** @return array{colores: array{principal: string, secundario: string, acento: string}, logos: array<string, string>, version: int} */
    public static function leer(): array
    {
        // Se lee una vez por pedido (la instancia vive en el contenedor del pedido).
        if (app()->bound('mobilpro.apariencia')) {
            return app('mobilpro.apariencia');
        }
        $valor = (array) Ajuste::leer(self::CLAVE, []);
        $datos = [
            'colores' => array_merge(self::COLORES_ORIGINALES, array_filter((array) ($valor['colores'] ?? []), fn ($c) => self::esColor($c))),
            'logos' => array_filter((array) ($valor['logos'] ?? []), fn ($r, $t) => isset(self::LOGOS[$t]) && is_string($r), ARRAY_FILTER_USE_BOTH),
            'version' => (int) ($valor['version'] ?? 0),
        ];
        app()->instance('mobilpro.apariencia', $datos);

        return $datos;
    }

    public static function olvidar(): void
    {
        app()->forgetInstance('mobilpro.apariencia');
    }

    public static function esColor(mixed $c): bool
    {
        return is_string($c) && preg_match('/^#[0-9a-f]{6}$/', $c) === 1;
    }

    /** Datos para el frontend (props compartidas). */
    public static function paraFrontend(): array
    {
        $a = self::leer();

        return [
            'colores' => $a['colores'],
            'originales' => self::COLORES_ORIGINALES,
            'logos' => collect(array_keys(self::LOGOS))->mapWithKeys(fn ($t) => [$t => self::logoUrl($t)])->all(),
        ];
    }

    public static function logoUrl(string $tipo): ?string
    {
        $a = self::leer();

        return isset($a['logos'][$tipo]) ? route('panel.marca.logo', ['tipo' => $tipo, 'v' => $a['version']]) : null;
    }

    public static function rutaLogo(string $tipo): ?string
    {
        return self::leer()['logos'][$tipo] ?? null;
    }

    /** Variables CSS para los colores elegidos (vacío si son los originales). */
    public static function variablesCss(): array
    {
        $c = self::leer()['colores'];
        $vars = [];
        if ($c['principal'] !== self::COLORES_ORIGINALES['principal']) {
            $vars['--color-brand-500'] = $c['principal'];
            foreach (self::ESCALA as $tono => [$porcentaje, $con]) {
                $vars["--color-brand-{$tono}"] = "color-mix(in oklab, {$c['principal']} {$porcentaje}%, {$con})";
            }
        }
        if ($c['secundario'] !== self::COLORES_ORIGINALES['secundario']) {
            $vars['--color-secundario'] = $c['secundario'];
        }
        if ($c['acento'] !== self::COLORES_ORIGINALES['acento']) {
            $vars['--color-acento'] = $c['acento'];
        }

        return $vars;
    }

    /** Bloque <style> para el <head> (los valores ya están validados como #rrggbb). */
    public static function estilo(): string
    {
        $vars = self::variablesCss();
        if ($vars === []) {
            return '';
        }

        return '<style id="mobilpro-tema">:root{'.collect($vars)->map(fn ($v, $k) => "{$k}:{$v}")->implode(';').'}</style>';
    }

    /** @param  array{principal: string, secundario: string, acento: string}  $colores */
    public static function guardarColores(array $colores, User $usuario): void
    {
        $valor = (array) Ajuste::leer(self::CLAVE, []);
        $valor['colores'] = collect(self::COLORES_ORIGINALES)->map(fn ($original, $clave) => mb_strtolower($colores[$clave] ?? $original))->all();
        $valor['version'] = (int) ($valor['version'] ?? 0) + 1;
        Ajuste::guardar(self::CLAVE, $valor, $usuario);
        self::olvidar();
    }

    public static function restaurarColores(User $usuario): void
    {
        $valor = (array) Ajuste::leer(self::CLAVE, []);
        unset($valor['colores']);
        $valor['version'] = (int) ($valor['version'] ?? 0) + 1;
        Ajuste::guardar(self::CLAVE, $valor, $usuario);
        self::olvidar();
    }

    public static function guardarLogo(string $tipo, UploadedFile $archivo, User $usuario): void
    {
        $valor = (array) Ajuste::leer(self::CLAVE, []);
        $anterior = $valor['logos'][$tipo] ?? null;
        $extension = match ($archivo->getMimeType()) {
            'image/png' => 'png', 'image/webp' => 'webp', default => 'jpg',
        };
        $ruta = $archivo->storeAs('marca', $tipo.'-'.Str::random(24).'.'.$extension, 'local');
        $valor['logos'] = array_merge((array) ($valor['logos'] ?? []), [$tipo => $ruta]);
        $valor['version'] = (int) ($valor['version'] ?? 0) + 1;
        Ajuste::guardar(self::CLAVE, $valor, $usuario);
        if (is_string($anterior) && str_starts_with($anterior, 'marca/')) {
            Storage::disk('local')->delete($anterior);
        }
        self::olvidar();
    }

    public static function quitarLogo(string $tipo, User $usuario): void
    {
        $valor = (array) Ajuste::leer(self::CLAVE, []);
        $anterior = $valor['logos'][$tipo] ?? null;
        unset($valor['logos'][$tipo]);
        $valor['version'] = (int) ($valor['version'] ?? 0) + 1;
        Ajuste::guardar(self::CLAVE, $valor, $usuario);
        if (is_string($anterior) && str_starts_with($anterior, 'marca/')) {
            Storage::disk('local')->delete($anterior);
        }
        self::olvidar();
    }
}
