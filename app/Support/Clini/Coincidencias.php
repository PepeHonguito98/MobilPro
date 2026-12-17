<?php

namespace App\Support\Clini;

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Support\Catalogo\Normalizador;
use App\Support\Inventario\ImportadorHerramientas;
use Illuminate\Support\Collection;

/**
 * A qué artículo del inventario corresponde cada renglón leído. Lo decide el sistema, no la IA.
 *
 * - encontrado: un solo artículo posible y todo lo que se puede comparar coincide.
 * - dudoso: hay artículos posibles, pero son varios o falta un dato (calidad, marco, color, marca): elige la persona.
 * - nuevo: ninguno. Si el modelo existe con otra calidad o color, se ofrece igual como sugerencia.
 */
final class Coincidencias
{
    private const MAX_CANDIDATOS = 8;

    /**
     * @param  list<array<string, mixed>>  $renglones
     * @return list<array{coincidencia: string, articulo_id: ?int, candidatos: list<int>}>
     */
    public static function buscar(array $renglones): array
    {
        $articulos = ArticuloInventario::query()->where('activo', true)->with('marcaCatalogo', 'dispositivos.marca')->orderBy('id')->get();

        return array_map(fn (array $r) => self::de($r, $articulos), $renglones);
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array{coincidencia: string, articulo_id: ?int, candidatos: list<int>}
     */
    private static function de(array $r, Collection $articulos): array
    {
        $posibles = $distintos = [];
        $seguros = 0;
        foreach ($articulos as $a) {
            if ($r['categoria'] !== null && $r['categoria'] !== ($a->getAttribute('categoria') ?? 'modulo')) {
                continue;
            }
            $producto = self::mismoProducto($r, $a);
            if ($producto === null) {
                continue;
            }
            $variante = self::variante($r, $a);
            if ($variante === 'distinta') {
                $distintos[] = $a->id;

                continue;
            }
            $posibles[] = $a->id;
            $seguros += $producto === 'seguro' && $variante === 'igual' ? 1 : 0;
        }
        if ($posibles === []) {
            return ['coincidencia' => 'nuevo', 'articulo_id' => null, 'candidatos' => array_slice($distintos, 0, self::MAX_CANDIDATOS)];
        }
        $unico = count($posibles) === 1 && $seguros === 1;

        return ['coincidencia' => $unico ? 'encontrado' : 'dudoso', 'articulo_id' => $unico ? $posibles[0] : null,
            'candidatos' => array_slice($posibles, 0, self::MAX_CANDIDATOS)];
    }

    /**
     * «seguro», «parecido» o null si es otro producto. Un «A15» nunca es un «A15 5G».
     *
     * @param  array<string, mixed>  $r
     */
    private static function mismoProducto(array $r, ArticuloInventario $a): ?string
    {
        if ($r['modelo'] === null) {
            return match (ImportadorHerramientas::parecido((string) ($r['nombre'] ?? $r['texto']), (string) $a->modelo)) {
                'exacto' => 'seguro', 'similar' => 'parecido', default => null,
            };
        }
        $marca = $r['marca'] === null ? null : mb_strtoupper($r['marca']);
        $equipos = $a->dispositivos->isEmpty()
            ? [[mb_strtoupper((string) ($a->marcaCatalogo?->nombre ?? $a->marca)), (string) $a->modelo]]
            : $a->dispositivos->map(fn (Dispositivo $d) => [mb_strtoupper((string) $d->marca?->nombre), $d->modelo])->all();
        $mejor = null;
        foreach ($equipos as [$suMarca, $suModelo]) {
            $clave = Normalizador::clave($suMarca, $suModelo);
            if ($clave === '' || $clave !== Normalizador::clave($suMarca, $r['modelo'])) {
                continue;
            }
            if ($marca === $suMarca) {
                return 'seguro';
            }
            // Sin marca escrita, o con otra («Xiaomi Note 8» y «Redmi Note 8»): lo decide la persona.
            $mejor = 'parecido';
        }

        return $mejor;
    }

    /**
     * «igual», «falta» (algo está escrito en un solo lado) o «distinta» (calidad o color contradictorios).
     *
     * @param  array<string, mixed>  $r
     */
    private static function variante(array $r, ArticuloInventario $a): string
    {
        $res = 'igual';
        foreach ([[$r['calidad'], $a->calidad], [ArticuloInventario::normalizarColor($r['color']), $a->color]] as [$leido, $suyo]) {
            $leido = $leido ?: null;
            $suyo = $suyo ?: null;
            if ($leido === $suyo) {
                continue;
            }
            if ($leido !== null && $suyo !== null) {
                return 'distinta';
            }
            $res = 'falta';
        }

        return (bool) $r['con_marco'] === (bool) $a->con_marco ? $res : 'falta';
    }
}
