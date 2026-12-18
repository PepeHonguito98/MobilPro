<?php

namespace App\Support\Ajustes;

use App\Models\Ajuste;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Identidad visual de MobilPro. Etapa 13: logos y tres colores en la configuración central
 * (tabla ajustes, clave "apariencia"). P02: configuraciones de marca guardadas.
 *
 * Estructura del valor (sin tablas nuevas):
 *   {version, activo, perfiles: {id: {nombre, colores, logos, tamanos, actualizado}}, historial: [...]}
 * - Siempre hay un perfil activo; cambiarlo cambia la apariencia de todo el sistema.
 * - Cada logo es un logo oficial de la marca ({fuente: oficial, forma, variante}, archivos en
 *   public/marca/mobil-xpress) o una imagen subida ({fuente: archivo, ruta} en el disco privado).
 * - Los oficiales se adaptan solos al modo oscuro (color → color sobre oscuro, negro → blanco).
 *   Los comprobantes usan siempre la versión clara (se imprimen en papel blanco).
 * - El historial guarda la versión anterior de un perfil antes de cada cambio (para volver
 *   atrás). Un archivo subido se borra recién cuando ningún perfil ni versión lo usa.
 * - El formato anterior ({colores, logos: {tipo: ruta}}) se lee como el perfil
 *   «Configuración actual» y se convierte al guardar el primer cambio: no se pierde nada.
 *
 * Colores: el principal reemplaza la escala "brand" de Tailwind; secundario y acento son
 * --color-secundario y --color-acento. Con los colores originales no se inyecta nada.
 * En modo oscuro se genera una escala propia (ColorMarca) para mantener el contraste.
 */
final class Apariencia
{
    public const CLAVE = 'apariencia';

    public const COLORES_ORIGINALES = [
        'principal' => '#465fff',
        'secundario' => '#1d2939',
        'acento' => '#fb6514',
    ];

    /** Colores oficiales del manual de marca de Mobil Xpress. */
    public const COLORES_MARCA = [
        'principal' => '#0c0a60',
        'secundario' => '#022e4b',
        'acento' => '#16e976',
    ];

    public const LOGOS = [
        'menu' => 'Menú lateral expandido',
        'compacto' => 'Menú lateral contraído (ícono)',
        'comprobante' => 'Comprobantes impresos',
    ];

    /** Formas oficiales del logo (archivos public/marca/mobil-xpress/{forma}-{archivo}.svg). */
    public const FORMAS = [
        'horizontal-1' => 'Horizontal',
        'horizontal-2' => 'Horizontal con isotipo grande',
        'principal' => 'Principal',
        'vertical' => 'Vertical',
        'iso' => 'Isotipo (solo el símbolo)',
    ];

    /** Variantes oficiales: nombre, archivo para fondo claro y archivo para fondo oscuro. */
    public const VARIANTES = [
        'color' => ['Color', 'color', 'color-oscuro'],
        'monocromo' => ['Una tinta (negro / blanco)', 'negro', 'blanco'],
        'circulo-azul' => ['Sobre círculo azul', 'circulo-azul', 'circulo-azul'],
        'circulo-negro' => ['Sobre círculo negro', 'circulo-negro', 'circulo-negro'],
    ];

    /**
     * Marcas con logos oficiales (P02 + inventario/clasificaciones): archivos en
     * public/marca/{carpeta}/{forma}-{archivo}.{extension}. Variante: [nombre, archivo claro, archivo oscuro].
     * Mobil Xpress: SVG del manual de marca. La Clínica del Celular: PNG transparentes recortados
     * de la imagen de referencia (docs/p02/preparar_clinica.py).
     */
    public const MARCA_OFICIAL_PREDETERMINADA = 'mobil-xpress';

    public const MARCAS_OFICIALES = [
        'mobil-xpress' => ['nombre' => 'Mobil Xpress', 'extension' => 'svg', 'formas' => self::FORMAS, 'variantes' => self::VARIANTES],
        'la-clinica' => [
            'nombre' => 'La clínica del Celular',
            'extension' => 'png',
            'formas' => ['horizontal' => 'Horizontal', 'iso' => 'Isotipo (solo el símbolo)'],
            'variantes' => ['color' => ['Color (texto azul en fondo claro, blanco en oscuro)', 'claro', 'oscuro']],
        ],
    ];

    /**
     * Identidades comerciales predeterminadas del sistema. Viven en el código: siempre están
     * disponibles (no dependen de la base ni del navegador) y no se pueden borrar ni editar.
     * Elegir una crea una configuración propia, independiente y editable, que NO se activa sola.
     */
    public const PLANTILLAS = [
        'mobil-xpress' => [
            'nombre' => 'Mobil Xpress',
            'descripcion' => 'Identidad original: logos oficiales de Mobil Xpress y sus colores.',
            'nombre_comercial' => null,
            'colores' => self::COLORES_MARCA,
            'logos' => self::LOGOS_PREDETERMINADOS,
        ],
        'la-clinica' => [
            'nombre' => 'La clínica del Celular',
            'descripcion' => 'Logo de la cruz-engranaje naranja, azul marino y naranja; nombre comercial propio.',
            'nombre_comercial' => 'La clínica del Celular',
            // Muestreados de la imagen de referencia: azul del fondo y naranja del isotipo.
            'colores' => ['principal' => '#0b2043', 'secundario' => '#0b2043', 'acento' => '#e65e11'],
            'logos' => [
                'menu' => ['fuente' => 'oficial', 'marca' => 'la-clinica', 'forma' => 'horizontal', 'variante' => 'color'],
                'compacto' => ['fuente' => 'oficial', 'marca' => 'la-clinica', 'forma' => 'iso', 'variante' => 'color'],
                'comprobante' => ['fuente' => 'oficial', 'marca' => 'la-clinica', 'forma' => 'horizontal', 'variante' => 'color'],
            ],
        ],
    ];

    /** Logo oficial que corresponde a cada lugar cuando no se eligió otro. */
    public const LOGOS_PREDETERMINADOS = [
        'menu' => ['fuente' => 'oficial', 'forma' => 'horizontal-1', 'variante' => 'color'],
        'compacto' => ['fuente' => 'oficial', 'forma' => 'iso', 'variante' => 'color'],
        'comprobante' => ['fuente' => 'oficial', 'forma' => 'horizontal-1', 'variante' => 'color'],
    ];

    /** Tamaño de cada logo, en porcentaje del tamaño base de su lugar. */
    public const TAMANO_MINIMO = 60;

    public const TAMANO_MAXIMO = 140;

    /** Versiones anteriores que se guardan por perfil. */
    public const HISTORIAL_POR_PERFIL = 12;

    public const MAXIMO_PERFILES = 20;

    /** Mezclas de la escala "brand": tono => [porcentaje del color, con qué se mezcla]. */
    public const ESCALA = [
        50 => [8, 'white'], 100 => [15, 'white'], 200 => [28, 'white'], 300 => [45, 'white'], 400 => [70, 'white'],
        600 => [88, 'black'], 700 => [76, 'black'], 800 => [62, 'black'], 900 => [50, 'black'], 950 => [32, 'black'],
    ];

    /** Escala para modo oscuro (claros ↔ oscuros espejados, como en tema-oscuro.css). */
    public const ESCALA_OSCURA = [
        50 => [32, 'var(--color-gray-50)'], 100 => [45, 'var(--color-gray-50)'], 200 => [58, 'var(--color-gray-50)'], 300 => [70, 'var(--color-gray-50)'],
        400 => [78, 'white'], 600 => [88, 'black'], 700 => [55, 'white'], 800 => [40, 'white'], 900 => [25, 'white'], 950 => [12, 'white'],
    ];

    /** Identificador del perfil que se arma con la configuración anterior a P02. */
    public const PERFIL_INICIAL = 'actual';

    // ── Lectura ──────────────────────────────────────────────────────────────

    /** Estado completo y normalizado (perfiles, activo, historial, versión). */
    public static function estado(): array
    {
        if (app()->bound('mobilpro.apariencia.estado')) {
            return app('mobilpro.apariencia.estado');
        }
        $estado = self::normalizar((array) Ajuste::leer(self::CLAVE, []));
        app()->instance('mobilpro.apariencia.estado', $estado);

        return $estado;
    }

    /**
     * Perfil activo, en el formato de siempre: colores, rutas de logos subidos y versión.
     *
     * @return array{colores: array{principal: string, secundario: string, acento: string}, logos: array<string, string>, version: int, perfil: string}
     */
    public static function leer(): array
    {
        if (app()->bound('mobilpro.apariencia')) {
            return app('mobilpro.apariencia');
        }
        $estado = self::estado();
        $perfil = $estado['perfiles'][$estado['activo']];
        $datos = [
            'colores' => $perfil['colores'],
            'logos' => collect($perfil['logos'])->filter(fn ($l) => $l['fuente'] === 'archivo')->map(fn ($l) => $l['ruta'])->all(),
            'version' => $estado['version'],
            'perfil' => $estado['activo'],
        ];
        app()->instance('mobilpro.apariencia', $datos);

        return $datos;
    }

    public static function olvidar(): void
    {
        app()->forgetInstance('mobilpro.apariencia');
        app()->forgetInstance('mobilpro.apariencia.estado');
    }

    public static function esColor(mixed $c): bool
    {
        return is_string($c) && preg_match('/^#[0-9a-f]{6}$/', $c) === 1;
    }

    public static function existePerfil(string $id): bool
    {
        return isset(self::estado()['perfiles'][$id]);
    }

    /** Datos para el frontend (props compartidas): solo el perfil activo. */
    public static function paraFrontend(): array
    {
        $estado = self::estado();
        $perfil = $estado['perfiles'][$estado['activo']];

        return [
            'colores' => $perfil['colores'],
            'originales' => self::COLORES_ORIGINALES,
            'logos' => self::logosFrontend($estado['activo'], $perfil, $estado['version']),
            'perfil' => ['id' => $estado['activo'], 'nombre' => $perfil['nombre']],
            'nombre_comercial' => Negocio::nombreComercial(),
        ];
    }

    /**
     * Ícono de la pestaña del navegador: el logo del «Menú lateral contraído» (isotipo) de la configuración activa,
     * en su versión clara. Un logo subido se sirve solo con sesión (panel.marca.logo); sin sesión (login, páginas de
     * error) se usa el isotipo oficial de la marca de la configuración. Si la base no responde, el de Mobil Xpress.
     *
     * @return array{url: string, tipo: string}
     */
    public static function iconoNavegador(bool $conSesion): array
    {
        try {
            $estado = self::estado();
            $perfil = $estado['perfiles'][$estado['activo']];
            $logo = self::logosFrontend($estado['activo'], $perfil, $estado['version'])['compacto'];
            if ($logo['fuente'] === 'oficial' || $conSesion) {
                return ['url' => $logo['claro'], 'tipo' => self::tipoImagen($logo['claro'], $perfil['logos']['compacto']['ruta'] ?? null)];
            }
            $marca = $perfil['plantilla'] === 'la-clinica' ? 'la-clinica' : self::MARCA_OFICIAL_PREDETERMINADA;
        } catch (\Throwable) {
            $marca = self::MARCA_OFICIAL_PREDETERMINADA;
        }
        $url = self::urlOficial('iso', self::MARCAS_OFICIALES[$marca]['variantes']['color'][1], $marca);

        return ['url' => $url, 'tipo' => self::tipoImagen($url)];
    }

    /** MIME por la extensión (de la URL o, en un logo subido, de su archivo). */
    private static function tipoImagen(string $url, ?string $ruta = null): string
    {
        return match (strtolower(pathinfo((string) parse_url($ruta ?? $url, PHP_URL_PATH), PATHINFO_EXTENSION))) {
            'svg' => 'image/svg+xml',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'image/png',
        };
    }

    /** Nombre comercial propio de la configuración activa (null: se usa el de Ajustes → Negocio). */
    public static function nombreComercialActivo(): ?string
    {
        $estado = self::estado();

        return $estado['perfiles'][$estado['activo']]['nombre_comercial'] ?? null;
    }

    /** Todo lo que necesita la pantalla de Ajustes → Apariencia. */
    public static function paraAjustes(): array
    {
        $estado = self::estado();

        return self::paraFrontend() + [
            'descripciones_logos' => self::LOGOS,
            'marca' => self::COLORES_MARCA,
            'formas' => self::FORMAS,
            'variantes' => collect(self::VARIANTES)->map(fn ($v) => $v[0])->all(),
            'oficiales' => self::catalogoOficial(),
            'marcas_oficiales' => self::catalogoMarcas(),
            'plantillas' => collect(self::PLANTILLAS)->map(fn ($pl) => $pl['nombre'])->all(),
            // Catálogo completo para las tarjetas «Identidades predeterminadas» (siempre las dos).
            'catalogo_plantillas' => self::catalogoPlantillas($estado),
            'nombre_comercial_negocio' => Negocio::leer()['nombre_comercial'],
            'predeterminados' => self::LOGOS_PREDETERMINADOS,
            'tamano' => ['minimo' => self::TAMANO_MINIMO, 'maximo' => self::TAMANO_MAXIMO],
            'activo' => $estado['activo'],
            'perfiles' => collect($estado['perfiles'])->map(fn ($p, $id) => [
                'id' => $id,
                'nombre' => $p['nombre'],
                'colores' => $p['colores'],
                'nombre_comercial' => $p['nombre_comercial'],
                'plantilla' => $p['plantilla'],
                'logos' => self::logosFrontend($id, $p, $estado['version']),
                'actualizado' => $p['actualizado'],
                'activo' => $id === $estado['activo'],
                'historial' => collect($estado['historial'])->where('perfil', $id)->sortByDesc('fecha')->values()
                    ->map(fn ($h) => ['id' => $h['id'], 'fecha' => $h['fecha'], 'usuario' => $h['usuario'], 'motivo' => $h['motivo'],
                        'colores' => $h['datos']['colores']])->all(),
            ])->values()->all(),
        ];
    }

    /**
     * Plantillas con su vista previa (logos, colores, nombre) y las configuraciones
     * guardadas que se crearon desde cada una.
     *
     * @return list<array<string, mixed>>
     */
    private static function catalogoPlantillas(array $estado): array
    {
        return collect(self::PLANTILLAS)->map(function (array $pl, string $clave) use ($estado) {
            $perfil = self::normalizarPerfil($pl, $pl['nombre']);
            $logos = collect(self::logosFrontend('', $perfil, $estado['version']))->map(fn ($l) => ['claro' => $l['claro'], 'oscuro' => $l['oscuro']]);

            return [
                'clave' => $clave,
                'nombre' => $pl['nombre'],
                'descripcion' => $pl['descripcion'],
                'nombre_comercial' => $pl['nombre_comercial'],
                'colores' => $perfil['colores'],
                'logo_menu' => $logos['menu'],
                'logo_compacto' => $logos['compacto'],
                'creadas' => collect($estado['perfiles'])->filter(fn ($p) => $p['plantilla'] === $clave)
                    ->map(fn ($p, $id) => ['id' => $id, 'nombre' => $p['nombre'], 'activo' => $id === $estado['activo']])->values()->all(),
            ];
        })->values()->all();
    }

    /** Catálogo de logos oficiales: forma → variante → URLs claro/oscuro. */
    public static function catalogoOficial(): array
    {
        return collect(self::FORMAS)->map(fn ($_, $forma) => collect(self::VARIANTES)->map(fn ($v) => [
            'claro' => self::urlOficial($forma, $v[1]),
            'oscuro' => self::urlOficial($forma, $v[2]),
        ])->all())->all();
    }

    /** Catálogo completo por marca: nombre, formas, variantes y URLs claro/oscuro. */
    public static function catalogoMarcas(): array
    {
        return collect(self::MARCAS_OFICIALES)->map(fn ($m, $marca) => [
            'nombre' => $m['nombre'],
            'formas' => $m['formas'],
            'variantes' => collect($m['variantes'])->map(fn ($v) => $v[0])->all(),
            'urls' => collect($m['formas'])->map(fn ($_, $forma) => collect($m['variantes'])->map(fn ($v) => [
                'claro' => self::urlOficial($forma, $v[1], $marca),
                'oscuro' => self::urlOficial($forma, $v[2], $marca),
            ])->all())->all(),
        ])->all();
    }

    public static function urlOficial(string $forma, string $archivo, string $marca = self::MARCA_OFICIAL_PREDETERMINADA): string
    {
        $extension = self::MARCAS_OFICIALES[$marca]['extension'];

        return asset("marca/{$marca}/{$forma}-{$archivo}.{$extension}");
    }

    public static function esLogoOficial(string $marca, string $forma, string $variante): bool
    {
        return isset(self::MARCAS_OFICIALES[$marca]['formas'][$forma], self::MARCAS_OFICIALES[$marca]['variantes'][$variante]);
    }

    /** URL del logo (versión clara) del perfil activo: nunca vacía. */
    public static function logoUrl(string $tipo): ?string
    {
        $logo = self::paraFrontend()['logos'][$tipo] ?? null;

        return $logo['claro'] ?? null;
    }

    /** Tamaño elegido para el logo del perfil activo (porcentaje). */
    public static function logoTamano(string $tipo): int
    {
        $estado = self::estado();

        return $estado['perfiles'][$estado['activo']]['tamanos'][$tipo] ?? 100;
    }

    /** Ruta en el disco privado del logo subido (perfil activo u otro), o null. */
    public static function rutaLogo(string $tipo, ?string $perfil = null): ?string
    {
        $estado = self::estado();
        $logo = $estado['perfiles'][$perfil ?? $estado['activo']]['logos'][$tipo] ?? null;

        return ($logo['fuente'] ?? null) === 'archivo' ? $logo['ruta'] : null;
    }

    /** @return array<string, array{fuente: string, forma: ?string, variante: ?string, claro: string, oscuro: string, tamano: int}> */
    private static function logosFrontend(string $id, array $perfil, int $version): array
    {
        $estado = self::estado();

        return collect(self::LOGOS)->map(function ($_, $tipo) use ($id, $perfil, $version, $estado) {
            $logo = $perfil['logos'][$tipo];
            if ($logo['fuente'] === 'archivo') {
                $parametros = ['tipo' => $tipo, 'v' => $version] + ($id === $estado['activo'] ? [] : ['perfil' => $id]);
                $url = route('panel.marca.logo', $parametros);
                [$claro, $oscuro] = [$url, $url];
            } else {
                $marca = $logo['marca'] ?? self::MARCA_OFICIAL_PREDETERMINADA;
                $variante = self::MARCAS_OFICIALES[$marca]['variantes'][$logo['variante']];
                [$claro, $oscuro] = [self::urlOficial($logo['forma'], $variante[1], $marca), self::urlOficial($logo['forma'], $variante[2], $marca)];
            }

            return [
                'fuente' => $logo['fuente'],
                'marca' => $logo['fuente'] === 'oficial' ? ($logo['marca'] ?? self::MARCA_OFICIAL_PREDETERMINADA) : null,
                'forma' => $logo['forma'] ?? null,
                'variante' => $logo['variante'] ?? null,
                'claro' => $claro,
                // Los comprobantes se imprimen sobre blanco: siempre la versión clara.
                'oscuro' => $tipo === 'comprobante' ? $claro : $oscuro,
                'tamano' => $perfil['tamanos'][$tipo],
            ];
        })->all();
    }

    // ── Estilos ──────────────────────────────────────────────────────────────

    /**
     * Variables para modo claro y oscuro. Solo cambia lo que difiere de los originales.
     *
     * @param  array{principal: string, secundario: string, acento: string}  $c
     * @return array{claro: array<string, string>, oscuro: array<string, string>}
     */
    public static function variables(array $c): array
    {
        $claro = [];
        $oscuro = [];
        if ($c['principal'] !== self::COLORES_ORIGINALES['principal']) {
            $claro['--color-brand-500'] = $c['principal'];
            foreach (self::ESCALA as $tono => [$porcentaje, $con]) {
                $claro["--color-brand-{$tono}"] = "color-mix(in oklab, {$c['principal']} {$porcentaje}%, {$con})";
            }
            $p = ColorMarca::principalOscuro($c['principal']);
            $oscuro['--color-brand-500'] = $p;
            foreach (self::ESCALA_OSCURA as $tono => [$porcentaje, $con]) {
                $oscuro["--color-brand-{$tono}"] = "color-mix(in oklab, {$p} {$porcentaje}%, {$con})";
            }
        }
        if ($c['secundario'] !== self::COLORES_ORIGINALES['secundario']) {
            $claro['--color-secundario'] = $c['secundario'];
        }
        if ($c['acento'] !== self::COLORES_ORIGINALES['acento']) {
            $claro['--color-acento'] = $c['acento'];
            $claro['--color-acento-texto'] = ColorMarca::textoLegible($c['acento'], '#ffffff');
            $oscuro['--color-acento-texto'] = ColorMarca::textoLegible($c['acento'], ColorMarca::SUPERFICIE_OSCURA);
        }

        return ['claro' => $claro, 'oscuro' => $oscuro];
    }

    /** Hoja de estilo del tema (sin la etiqueta), o vacío con los colores originales. */
    public static function css(?array $colores = null): string
    {
        $v = self::variables($colores ?? self::leer()['colores']);
        $bloque = fn (array $vars) => collect($vars)->map(fn ($valor, $k) => "{$k}:{$valor}")->implode(';');
        $css = $v['claro'] === [] ? '' : ':root{'.$bloque($v['claro']).'}';
        // html.dark le gana a la regla .dark de tema-oscuro.css sin depender del orden.
        $css .= $v['oscuro'] === [] ? '' : 'html.dark{'.$bloque($v['oscuro']).'}';

        return $css;
    }

    /** Bloque <style> para el <head> (los valores ya están validados como #rrggbb). */
    public static function estilo(): string
    {
        $css = self::css();

        return $css === '' ? '' : '<style id="mobilpro-tema">'.$css.'</style>';
    }

    // ── Cambios en un perfil ────────────────────────────────────────────────

    /** @param  array{principal: string, secundario: string, acento: string}  $colores */
    public static function guardarColores(array $colores, User $usuario, ?string $perfil = null): void
    {
        self::cambiarPerfil($perfil, $usuario, 'Colores', function (array $p) use ($colores) {
            $p['colores'] = collect(self::COLORES_ORIGINALES)->map(fn ($original, $clave) => mb_strtolower($colores[$clave] ?? $original))->all();

            return $p;
        });
    }

    public static function restaurarColores(User $usuario, ?string $perfil = null): void
    {
        self::cambiarPerfil($perfil, $usuario, 'Colores predeterminados', function (array $p) {
            $p['colores'] = self::COLORES_ORIGINALES;

            return $p;
        });
    }

    public static function guardarLogo(string $tipo, UploadedFile $archivo, User $usuario, ?string $perfil = null): void
    {
        $extension = match ($archivo->getMimeType()) {
            'image/png' => 'png', 'image/webp' => 'webp', default => 'jpg',
        };
        $ruta = $archivo->storeAs('marca', $tipo.'-'.Str::random(24).'.'.$extension, 'local');
        self::cambiarPerfil($perfil, $usuario, 'Logo subido: '.mb_strtolower(self::LOGOS[$tipo]), function (array $p) use ($tipo, $ruta) {
            $p['logos'][$tipo] = ['fuente' => 'archivo', 'ruta' => $ruta];

            return $p;
        });
    }

    public static function elegirLogoOficial(string $tipo, string $forma, string $variante, User $usuario, ?string $perfil = null, string $marca = self::MARCA_OFICIAL_PREDETERMINADA): void
    {
        self::cambiarPerfil($perfil, $usuario, 'Logo oficial: '.mb_strtolower(self::LOGOS[$tipo]), function (array $p) use ($tipo, $forma, $variante, $marca) {
            $p['logos'][$tipo] = ['fuente' => 'oficial', 'marca' => $marca, 'forma' => $forma, 'variante' => $variante];

            return $p;
        });
    }

    /** Vuelve al logo predeterminado del lugar (el oficial recomendado). */
    public static function quitarLogo(string $tipo, User $usuario, ?string $perfil = null): void
    {
        self::cambiarPerfil($perfil, $usuario, 'Logo predeterminado: '.mb_strtolower(self::LOGOS[$tipo]), function (array $p) use ($tipo) {
            $p['logos'][$tipo] = self::LOGOS_PREDETERMINADOS[$tipo];
            $p['tamanos'][$tipo] = 100;

            return $p;
        });
    }

    public static function guardarTamano(string $tipo, int $tamano, User $usuario, ?string $perfil = null): void
    {
        self::cambiarPerfil($perfil, $usuario, 'Tamaño del logo: '.mb_strtolower(self::LOGOS[$tipo]), function (array $p) use ($tipo, $tamano) {
            $p['tamanos'][$tipo] = max(self::TAMANO_MINIMO, min(self::TAMANO_MAXIMO, $tamano));

            return $p;
        });
    }

    /** Nombre comercial propio de una configuración (vacío: se usa el de Ajustes → Negocio). */
    public static function guardarNombreComercial(?string $nombre, User $usuario, ?string $perfil = null): void
    {
        self::cambiarPerfil($perfil, $usuario, 'Nombre comercial', function (array $p) use ($nombre) {
            $p['nombre_comercial'] = $nombre;

            return $p;
        });
    }

    /** Vuelve un perfil a una versión anterior (la actual queda en el historial). */
    public static function restaurarVersion(string $version, User $usuario): string
    {
        $estado = self::estado();
        $entrada = collect($estado['historial'])->firstWhere('id', $version);
        abort_if($entrada === null || ! isset($estado['perfiles'][$entrada['perfil']]), 404);
        self::cambiarPerfil($entrada['perfil'], $usuario, 'Versión restaurada', fn (array $p) => array_merge($p, $entrada['datos']));

        return $entrada['perfil'];
    }

    // ── Perfiles ─────────────────────────────────────────────────────────────

    /** Crea un perfil con los valores predeterminados, copiando otro o desde una plantilla. Devuelve su id. */
    public static function crearPerfil(string $nombre, User $usuario, ?string $copiarDe = null, ?string $plantilla = null): string
    {
        $estado = self::estado();
        abort_if(count($estado['perfiles']) >= self::MAXIMO_PERFILES, 422, 'Se alcanzó el máximo de configuraciones guardadas.');
        $base = match (true) {
            $copiarDe !== null => $estado['perfiles'][$copiarDe] ?? abort(404),
            $plantilla !== null => self::normalizarPerfil(self::PLANTILLAS[$plantilla] ?? abort(404), $nombre),
            default => self::perfilVacio($nombre),
        };
        $id = 'p'.Str::lower(Str::random(10));
        // Copia independiente: los valores se copian (no quedan enlazados a la plantilla ni al original)
        // y la configuración activa no cambia. Se recuerda de qué plantilla salió solo para mostrarlo;
        // una copia de otra configuración no la hereda.
        $estado['perfiles'][$id] = array_merge($base, [
            'nombre' => $nombre,
            'plantilla' => $copiarDe === null ? $plantilla : null,
            'actualizado' => now()->toIso8601String(),
        ]);
        self::escribir($estado, $usuario);

        return $id;
    }

    public static function renombrarPerfil(string $id, string $nombre, User $usuario): void
    {
        $estado = self::estado();
        abort_unless(isset($estado['perfiles'][$id]), 404);
        $estado['perfiles'][$id]['nombre'] = $nombre;
        self::escribir($estado, $usuario);
    }

    public static function activarPerfil(string $id, User $usuario): void
    {
        $estado = self::estado();
        abort_unless(isset($estado['perfiles'][$id]), 404);
        $estado['activo'] = $id;
        self::escribir($estado, $usuario);
    }

    /** Elimina un perfil que no esté activo (con su historial). */
    public static function eliminarPerfil(string $id, User $usuario): void
    {
        $estado = self::estado();
        abort_unless(isset($estado['perfiles'][$id]), 404);
        abort_if($id === $estado['activo'], 422, 'No se puede eliminar la configuración activa: primero activá otra.');
        unset($estado['perfiles'][$id]);
        $estado['historial'] = array_values(array_filter($estado['historial'], fn ($h) => $h['perfil'] !== $id));
        self::escribir($estado, $usuario);
    }

    public static function nombreEnUso(string $nombre, ?string $salvo = null): bool
    {
        return collect(self::estado()['perfiles'])->contains(fn ($p, $id) => $id !== $salvo && mb_strtolower(trim($p['nombre'])) === mb_strtolower(trim($nombre)));
    }

    // ── Internos ─────────────────────────────────────────────────────────────

    private static function cambiarPerfil(?string $id, User $usuario, string $motivo, callable $cambio): void
    {
        $estado = self::estado();
        $id ??= $estado['activo'];
        abort_unless(isset($estado['perfiles'][$id]), 404);
        $anterior = $estado['perfiles'][$id];
        $nuevo = self::normalizarPerfil($cambio($anterior), $anterior['nombre']);
        $datos = fn (array $p) => ['colores' => $p['colores'], 'logos' => $p['logos'], 'tamanos' => $p['tamanos'], 'nombre_comercial' => $p['nombre_comercial']];
        if ($datos($nuevo) === $datos($anterior)) {
            return;
        }
        $estado['historial'][] = [
            'id' => 'h'.Str::lower(Str::random(10)),
            'perfil' => $id,
            'fecha' => now()->toIso8601String(),
            'usuario' => $usuario->name,
            'motivo' => $motivo,
            'datos' => $datos($anterior),
        ];
        $nuevo['actualizado'] = now()->toIso8601String();
        $estado['perfiles'][$id] = $nuevo;
        self::escribir($estado, $usuario);
    }

    private static function escribir(array $estado, User $usuario): void
    {
        $antes = self::archivosUsados(self::estado());
        // Historial acotado por perfil (se descartan las versiones más viejas).
        $estado['historial'] = collect($estado['historial'])->groupBy('perfil')
            ->flatMap(fn ($h) => $h->sortBy('fecha')->slice(-self::HISTORIAL_POR_PERFIL))
            ->sortBy('fecha')->values()->all();
        $estado['version']++;
        Ajuste::guardar(self::CLAVE, $estado, $usuario);
        self::olvidar();
        // Se borran solo los archivos subidos que ya nadie usa (ni perfiles ni versiones guardadas).
        foreach (array_diff($antes, self::archivosUsados($estado)) as $ruta) {
            if (str_starts_with($ruta, 'marca/')) {
                Storage::disk('local')->delete($ruta);
            }
        }
    }

    /** @return list<string> */
    private static function archivosUsados(array $estado): array
    {
        $logos = collect($estado['perfiles'])->flatMap(fn ($p) => array_values($p['logos']))
            ->merge(collect($estado['historial'])->flatMap(fn ($h) => array_values($h['datos']['logos'])));

        return $logos->filter(fn ($l) => ($l['fuente'] ?? null) === 'archivo')->pluck('ruta')->unique()->values()->all();
    }

    private static function perfilVacio(string $nombre): array
    {
        return [
            'nombre' => $nombre,
            'colores' => self::COLORES_ORIGINALES,
            'logos' => self::LOGOS_PREDETERMINADOS,
            'tamanos' => array_fill_keys(array_keys(self::LOGOS), 100),
            'nombre_comercial' => null,
            'plantilla' => null,
            'actualizado' => null,
        ];
    }

    /** Valor guardado (formato nuevo o el anterior a P02) → estado completo y válido. */
    private static function normalizar(array $valor): array
    {
        $version = (int) ($valor['version'] ?? 0);
        if (! isset($valor['perfiles']) || ! is_array($valor['perfiles']) || $valor['perfiles'] === []) {
            // Formato anterior: la configuración que había pasa a ser «Configuración actual».
            $legado = [
                'colores' => (array) ($valor['colores'] ?? []),
                'logos' => collect((array) ($valor['logos'] ?? []))->filter(fn ($r) => is_string($r))
                    ->map(fn ($r) => ['fuente' => 'archivo', 'ruta' => $r])->all(),
            ];

            return [
                'version' => $version,
                'activo' => self::PERFIL_INICIAL,
                'perfiles' => [self::PERFIL_INICIAL => self::normalizarPerfil($legado, 'Configuración actual')],
                'historial' => [],
            ];
        }
        $perfiles = collect($valor['perfiles'])->filter(fn ($p, $id) => is_array($p) && is_string($id))
            ->map(fn ($p) => self::normalizarPerfil($p, (string) ($p['nombre'] ?? 'Sin nombre')))->all();
        $activo = isset($perfiles[$valor['activo'] ?? '']) ? $valor['activo'] : array_key_first($perfiles);
        $historial = collect((array) ($valor['historial'] ?? []))
            ->filter(fn ($h) => is_array($h) && isset($h['id'], $h['perfil'], $h['fecha'], $h['datos']) && isset($perfiles[$h['perfil']]))
            ->map(fn ($h) => array_merge($h, [
                'usuario' => (string) ($h['usuario'] ?? ''),
                'motivo' => (string) ($h['motivo'] ?? ''),
                'datos' => array_intersect_key(self::normalizarPerfil((array) $h['datos'], ''), array_flip(['colores', 'logos', 'tamanos', 'nombre_comercial'])),
            ]))->values()->all();

        return ['version' => $version, 'activo' => $activo, 'perfiles' => $perfiles, 'historial' => $historial];
    }

    private static function normalizarPerfil(array $p, string $nombre): array
    {
        $colores = array_merge(self::COLORES_ORIGINALES, array_filter((array) ($p['colores'] ?? []), fn ($c) => self::esColor($c)));
        $logos = [];
        $tamanos = [];
        foreach (array_keys(self::LOGOS) as $tipo) {
            $logo = $p['logos'][$tipo] ?? null;
            $logos[$tipo] = match (true) {
                is_array($logo) && ($logo['fuente'] ?? null) === 'archivo' && is_string($logo['ruta'] ?? null) => ['fuente' => 'archivo', 'ruta' => $logo['ruta']],
                is_array($logo) && ($logo['fuente'] ?? null) === 'oficial'
                    && self::esLogoOficial($marca = (string) ($logo['marca'] ?? self::MARCA_OFICIAL_PREDETERMINADA), (string) ($logo['forma'] ?? ''), (string) ($logo['variante'] ?? '')) => ['fuente' => 'oficial']
                    // La marca predeterminada no se escribe (mismo formato que antes de haber varias marcas).
                    + ($marca === self::MARCA_OFICIAL_PREDETERMINADA ? [] : ['marca' => $marca])
                    + ['forma' => $logo['forma'], 'variante' => $logo['variante']],
                default => self::LOGOS_PREDETERMINADOS[$tipo],
            };
            $tamano = $p['tamanos'][$tipo] ?? 100;
            $tamanos[$tipo] = is_int($tamano) ? max(self::TAMANO_MINIMO, min(self::TAMANO_MAXIMO, $tamano)) : 100;
        }

        return [
            'nombre' => trim($nombre) === '' ? 'Sin nombre' : $nombre,
            'colores' => $colores,
            'logos' => $logos,
            'tamanos' => $tamanos,
            'nombre_comercial' => is_string($p['nombre_comercial'] ?? null) && trim($p['nombre_comercial']) !== '' ? mb_substr(trim($p['nombre_comercial']), 0, 80) : null,
            // Plantilla de origen (solo informativa); null en las configuraciones anteriores.
            'plantilla' => is_string($p['plantilla'] ?? null) && isset(self::PLANTILLAS[$p['plantilla']]) ? $p['plantilla'] : null,
            'actualizado' => is_string($p['actualizado'] ?? null) ? $p['actualizado'] : null,
        ];
    }
}
