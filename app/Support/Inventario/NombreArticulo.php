<?php

namespace App\Support\Inventario;

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Proveedor;

/**
 * Arma el nombre visible de un artículo (módulo) a partir del CATÁLOGO de dispositivos:
 *
 *   marca del dispositivo + modelo comercial + calidad + C/M + color · proveedor preferido
 *   "SAMSUNG Galaxy A13 OLED C/M"
 *   "SAMSUNG Galaxy A13 / Galaxy A23 OLED C/M Azul · ITECNICO"
 *
 * - La marca y el modelo salen de `dispositivos` (y su `marca`), nunca de códigos técnicos.
 * - La marca se escribe una vez por grupo: si dos compatibles son de la misma marca
 *   no se repite; y no se escribe si el modelo ya la incluye ("Redmi Note 8", "POCO F4").
 * - El modelo PRINCIPAL va primero; después los compatibles adicionales.
 * - Con búsqueda, los modelos que coinciden van primero; los demás siguen visibles.
 * - Sin compatibilidades cargadas, usa la marca del catálogo (marca_id) y el texto
 *   original del artículo (solo existe en los artículos migrados).
 * - No modifica datos: los nombres del catálogo y la descripción del artículo quedan igual.
 *
 * El componente React NombreArticulo.tsx dibuja estos datos; `texto` es la misma
 * frase en texto plano (para tests, exportaciones o títulos).
 *
 * Requiere el artículo con `marcaCatalogo`, `dispositivos.marca`, `dispositivos.codigos` y `proveedores` cargados.
 */
class NombreArticulo
{
    /** Abreviatura de "con marco" en el nombre (como se escribe en el negocio). */
    public const CON_MARCO = 'C/M';

    /**
     * @return array{
     *   marca: string, mostrar_marca: bool,
     *   compatibles: list<array{id: int, marca: string, mostrar_marca: bool, modelo: string, principal: bool, coincide: bool}>,
     *   hay_busqueda: bool, calidad: ?string, con_marco: bool, color: ?string, extras: list<string>,
     *   proveedor: ?string, modelo_original: string, texto: string
     * }
     */
    public static function para(ArticuloInventario $articulo, string $busqueda = ''): array
    {
        $termino = mb_strtolower(trim($busqueda));
        $marcaArticulo = $articulo->marcaCatalogo?->nombre ?? (string) $articulo->marca;
        $original = (string) $articulo->modelo;

        $compatibles = $articulo->dispositivos
            ->map(fn (Dispositivo $d) => [
                'id' => $d->id,
                'marca' => $d->marca?->nombre ?? $marcaArticulo,
                'mostrar_marca' => false, // se calcula después de ordenar
                'modelo' => $d->modelo,
                'principal' => (bool) ($d->pivot->principal ?? false),
                'coincide' => $termino !== '' && self::coincide($d, $termino),
            ])
            ->all();

        // Primero los que coinciden; después el principal; después los de la marca del artículo;
        // después por marca y orden natural (A13 < A23 < A100).
        usort($compatibles, fn ($a, $b) => ($b['coincide'] <=> $a['coincide'])
            ?: ($b['principal'] <=> $a['principal'])
            ?: (($b['marca'] === $marcaArticulo) <=> ($a['marca'] === $marcaArticulo))
            ?: strnatcasecmp($a['marca'], $b['marca'])
            ?: strnatcasecmp($a['modelo'], $b['modelo']));

        // La marca se escribe al empezar cada grupo de marca, salvo que el modelo ya la diga.
        $anterior = null;
        foreach ($compatibles as &$c) {
            $c['mostrar_marca'] = $c['marca'] !== $anterior && ! self::empiezaCon($c['modelo'], $c['marca']);
            $anterior = $c['marca'];
        }
        unset($c);

        $preferido = $articulo->proveedores->first(fn ($p) => (bool) $p->pivot->preferido);

        // Calidad, marco y color. Sin compatibilidades se muestra el texto original, que
        // muchas veces ya los dice ("K8 C/M"): ahí no se repiten.
        $extras = array_values(array_filter([$articulo->calidad, $articulo->con_marco ? self::CON_MARCO : null, $articulo->color]));
        if ($compatibles === []) {
            $palabras = ' '.mb_strtoupper(preg_replace('/\s+/u', ' ', $original)).' ';
            $extras = array_values(array_filter($extras, fn ($e) => ! str_contains($palabras, ' '.mb_strtoupper($e).' ')));
        }

        $datos = [
            // Marca del artículo (catálogo): solo se muestra cuando todavía no tiene compatibilidades.
            'marca' => $marcaArticulo,
            'mostrar_marca' => ! self::empiezaCon($original, $marcaArticulo),
            'compatibles' => array_values($compatibles),
            'hay_busqueda' => $termino !== '',
            'calidad' => $articulo->calidad,
            'con_marco' => (bool) $articulo->con_marco,
            'color' => $articulo->color,
            'extras' => $extras,
            'proveedor' => $preferido?->nombre,
            'modelo_original' => $original,
        ];

        return $datos + ['texto' => self::texto($datos)];
    }

    /** La misma frase que dibuja NombreArticulo.tsx, en texto plano. */
    public static function texto(array $n): string
    {
        if ($n['compatibles'] === []) {
            $nombre = ($n['mostrar_marca'] ? $n['marca'].' ' : '').$n['modelo_original'];
        } else {
            $nombre = implode(' / ', array_map(
                fn ($c) => ($c['mostrar_marca'] ? $c['marca'].' ' : '').$c['modelo'],
                $n['compatibles'],
            ));
        }

        $nombre = trim($nombre.' '.implode(' ', $n['extras']));

        return $n['proveedor'] ? "{$nombre} · {$n['proveedor']}" : $nombre;
    }

    /**
     * El nombre de un artículo lleva su proveedor preferido al final («Módulo A15 OLED · Proveedor X») y así queda guardado
     * en ventas y pedidos. Para lo que ve el cliente (V2, K1) se quita.
     */
    public static function sinProveedor(string $nombre): string
    {
        foreach (Proveedor::query()->pluck('nombre')->filter() as $proveedor) {
            if (str_ends_with($nombre, " · {$proveedor}")) {
                return mb_substr($nombre, 0, mb_strlen($nombre) - mb_strlen(" · {$proveedor}"));
            }
        }

        return $nombre;
    }

    /** "Redmi Note 8" ya empieza con "REDMI"; "Galaxy A13" no empieza con "SAMSUNG"; "IPHONE 8" ya dice APPLE. */
    public static function empiezaCon(string $modelo, string $marca): bool
    {
        $modelo = mb_strtolower($modelo);

        return $marca !== '' && (str_starts_with($modelo, mb_strtolower($marca))
            || ($marca === 'APPLE' && str_starts_with($modelo, 'iphone')));
    }

    /** Coincide si el término está en el modelo comercial o en algún código técnico. */
    private static function coincide(Dispositivo $d, string $termino): bool
    {
        if (str_contains(mb_strtolower($d->modelo), $termino)) {
            return true;
        }

        return $d->codigos->contains(fn ($c) => str_contains(mb_strtolower($c->codigo), $termino));
    }
}
