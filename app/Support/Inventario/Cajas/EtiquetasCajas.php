<?php

namespace App\Support\Inventario\Cajas;

use App\Models\ArticuloInventario;
use App\Models\Marca;
use App\Support\Catalogo\Normalizador;
use App\Support\Esquema\P01Complemento;
use App\Support\Inventario\NombreArticulo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Cajas del estante y sus etiquetas, calculadas con el stock de ahora (no se guardan).
 *
 * - Un código con más de PEQUENO unidades ocupa ceil(stock / CAPACIDAD) cajas: «SAM-001 · caja 1 de 3».
 * - Los códigos con 1 a PEQUENO unidades comparten caja con los que les siguen en orden, dentro de la misma marca:
 *   hasta MAXIMO_CODIGOS códigos y CAPACIDAD unidades por caja. Un código grande en el medio corta el grupo, así
 *   la caja compartida queda al lado de sus números.
 * - Los artículos sin stock o sin código no llevan caja.
 * Solo lee.
 */
final class EtiquetasCajas
{
    /** Módulos que entran en una caja. */
    public const CAPACIDAD = 10;

    /** Hasta cuántas unidades un código puede compartir caja. */
    public const PEQUENO = 3;

    /** Códigos que entran en una etiqueta. */
    public const MAXIMO_CODIGOS = 3;

    /**
     * @param  array{marca?: string, desde?: ?int, hasta?: ?int, codigos?: list<string>}  $filtros
     * @return list<array{marca: string, prefijo: string, numero: int, total: int, codigos: list<array{codigo: string, nombre: string, unidades: int}>}>
     */
    public static function cajas(array $filtros = []): array
    {
        return self::agrupar(self::articulos($filtros));
    }

    /**
     * Arma las cajas a partir de los códigos ya ordenados.
     *
     * @param  iterable<array{codigo: string, nombre: string, marca: string, stock: int}>  $filas
     * @return list<array{marca: string, prefijo: string, numero: int, total: int, codigos: list<array{codigo: string, nombre: string, unidades: int}>}>
     */
    public static function agrupar(iterable $filas): array
    {
        $cajas = [];
        $grupo = [];
        $cerrar = function () use (&$cajas, &$grupo) {
            if ($grupo !== []) {
                $cajas[] = ['marca' => $grupo[0]['marca'], 'prefijo' => self::prefijo($grupo[0]['codigo']), 'numero' => 1, 'total' => 1,
                    'codigos' => array_map(fn ($f) => ['codigo' => $f['codigo'], 'nombre' => $f['nombre'], 'unidades' => $f['stock']], $grupo)];
                $grupo = [];
            }
        };

        foreach ($filas as $f) {
            if ($f['stock'] <= 0) {
                continue;
            }
            $otraMarca = $grupo !== [] && self::prefijo($grupo[0]['codigo']) !== self::prefijo($f['codigo']);
            if ($f['stock'] > self::PEQUENO || $otraMarca) {
                $cerrar();
            }
            if ($f['stock'] > self::PEQUENO) {
                $total = (int) ceil($f['stock'] / self::CAPACIDAD);
                for ($n = 1; $n <= $total; $n++) {
                    $cajas[] = ['marca' => $f['marca'], 'prefijo' => self::prefijo($f['codigo']), 'numero' => $n, 'total' => $total, 'codigos' => [[
                        'codigo' => $f['codigo'], 'nombre' => $f['nombre'],
                        'unidades' => $n < $total ? self::CAPACIDAD : $f['stock'] - self::CAPACIDAD * ($total - 1),
                    ]]];
                }

                continue;
            }
            $unidades = array_sum(array_column($grupo, 'stock'));
            if (count($grupo) >= self::MAXIMO_CODIGOS || $unidades + $f['stock'] > self::CAPACIDAD) {
                $cerrar();
            }
            $grupo[] = $f;
        }
        $cerrar();

        return $cajas;
    }

    /**
     * Módulos con código y stock, en el orden del estante.
     *
     * @param  array{marca?: string, desde?: ?int, hasta?: ?int, codigos?: list<string>}  $filtros
     * @return Collection<int, array{id: int, codigo: string, nombre: string, marca: string, stock: int}>
     */
    public static function articulos(array $filtros): Collection
    {
        $prefijo = ($filtros['marca'] ?? '') !== '' ? Marca::where('nombre', $filtros['marca'])->value('prefijo_caja') : null;
        $codigos = array_values(array_filter(array_map(fn ($c) => CodigoCaja::normalizar($c), $filtros['codigos'] ?? [])));

        return self::modulos()
            ->where('stock', '>', 0)
            ->when(($filtros['marca'] ?? '') !== '', fn ($q) => $q->where('codigo_caja', 'like', ($prefijo ?? '-').'-%'))
            ->when($codigos !== [], fn ($q) => $q->where(function ($q) use ($codigos) {
                foreach ($codigos as $c) {
                    // «SAM-001» trae todas sus variantes; «SAM-001/M», solo esa.
                    $q->orWhere('codigo_caja', $c)->orWhere('codigo_caja', 'like', $c.'/%')->orWhere('codigo_caja', 'like', $c.'-%');
                }
            }))
            ->get()
            ->map(fn (ArticuloInventario $a) => self::fila($a))
            ->filter(function ($f) use ($filtros) {
                $numero = CodigoCaja::partes($f['codigo'])['numero'] ?? null;

                return $numero === null || ((($filtros['desde'] ?? null) === null || $numero >= $filtros['desde'])
                    && (($filtros['hasta'] ?? null) === null || $numero <= $filtros['hasta']));
            })
            ->sortBy(fn ($f) => CodigoCaja::claveOrden($f['codigo']))
            ->values();
    }

    /**
     * Elegir artículos a mano: módulos activos con código, con o sin stock, por código de caja o por nombre (marca o
     * modelo del catálogo). Los primeros 20, en el orden del estante.
     *
     * @return list<array{id: int, codigo: string, nombre: string, marca: string, stock: int}>
     */
    public static function buscar(string $texto): array
    {
        $texto = trim($texto);
        if (mb_strlen($texto) < 2) {
            return [];
        }
        $like = Normalizador::contiene($texto);

        return self::modulos()
            ->where(fn ($q) => $q
                ->whereRaw(Normalizador::columna('codigo_caja').' LIKE ? ESCAPE \'!\'', [$like])
                ->orWhereHas('marcaCatalogo', fn ($m) => $m->whereRaw(Normalizador::columna('nombre').' LIKE ? ESCAPE \'!\'', [$like]))
                ->orWhereHas('dispositivos', fn ($d) => $d->whereRaw(Normalizador::columna('dispositivos.modelo').' LIKE ? ESCAPE \'!\'', [$like]))
                ->orWhereHas('dispositivos', fn ($d) => $d->whereHas('marca', fn ($m) => $m
                    ->whereRaw(Normalizador::columna("marcas.nombre || ' ' || dispositivos.modelo")." LIKE ? ESCAPE '!'", [$like]))))
            ->get()
            ->sortBy(fn ($a) => CodigoCaja::claveOrden((string) $a->codigo_caja))
            ->take(20)
            ->map(fn (ArticuloInventario $a) => self::fila($a))
            ->values()
            ->all();
    }

    /**
     * Un artículo para la lista a mano (botón «Imprimir etiqueta» de la ficha); null si no tiene código o no es un módulo activo.
     *
     * @return array{id: int, codigo: string, nombre: string, marca: string, stock: int}|null
     */
    public static function articulo(int $id): ?array
    {
        $a = self::modulos()->find($id);

        return $a ? self::fila($a) : null;
    }

    /**
     * Datos de un artículo para su etiqueta (el nombre no lleva proveedor).
     *
     * @return array{id: int, codigo: string, nombre: string, marca: string, stock: int}
     */
    public static function fila(ArticuloInventario $a): array
    {
        $a->setRelation('proveedores', new Collection);

        return [
            'id' => $a->id,
            'codigo' => (string) $a->codigo_caja,
            'nombre' => NombreArticulo::para($a)['texto'],
            'marca' => $a->marcaCatalogo?->nombre ?? (string) $a->marca,
            'stock' => (int) $a->stock,
        ];
    }

    /** Módulos activos con código de caja, con lo que necesita el nombre. */
    private static function modulos(): Builder
    {
        return ArticuloInventario::query()
            ->whereNotNull('codigo_caja')
            ->where('activo', true)
            ->when(P01Complemento::migrada(), fn ($q) => $q->where('categoria', 'modulo'))
            ->with([
                'marcaCatalogo:id,nombre',
                'dispositivos' => fn ($q) => $q->select('dispositivos.id', 'dispositivos.modelo', 'dispositivos.marca_id'),
                'dispositivos.marca:id,nombre',
                'dispositivos.codigos' => fn ($q) => $q->select('id', 'dispositivo_id', 'codigo', 'tipo'),
            ]);
    }

    private static function prefijo(string $codigo): string
    {
        return CodigoCaja::partes($codigo)['prefijo'] ?? $codigo;
    }
}
