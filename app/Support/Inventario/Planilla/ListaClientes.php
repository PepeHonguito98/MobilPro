<?php

namespace App\Support\Inventario\Planilla;

use App\Models\ArticuloInventario;
use App\Models\EquipoVenta;
use App\Support\Clientes\Dinero;
use App\Support\Inventario\NombreArticulo;
use Illuminate\Support\Collection;

/**
 * Listas de precios y disponibilidad para CLIENTES (las planillas de Google). Solo lectura.
 *
 * Cada fila es [detalle, precio, disponibilidad]: nunca salen cantidades, costos, proveedores, observaciones ni datos de
 * clientes. El precio es null cuando no está cargado («CONSULTAR»).
 *
 * Hay un renglón por MODELO: un repuesto que sirve para cuatro equipos ocupa cuatro, cada uno debajo de su marca. Si varios
 * repuestos dan el mismo renglón queda uno solo: el disponible más caro (decisión del propietario).
 *
 * @phpstan-type Fila array{string, ?string, string}
 * @phpstan-type Hoja array{titulo: string, grupos: list<array{marca: ?string, filas: list<Fila>}>}
 */
final class ListaClientes
{
    public const DISPONIBLE = 'DISPONIBLE';

    public const SIN_STOCK = 'SIN STOCK';

    public const CONSULTAR = 'CONSULTAR';

    /** Hoja de cada categoría de repuesto (las mismas de la lista que se llevaba a mano). */
    private const HOJAS_REPUESTOS = ['modulo' => 'Módulos', 'glass' => 'Glass', 'bateria' => 'Baterías', 'subplaca' => 'Subplacas', 'tapa' => 'Tapas',
        'refaccionado' => 'Refaccionados'];

    private const HOJA_LIBRES = 'Insumos, accesorios y otros';

    /** Orden de las marcas; las que no están van después, por orden alfabético. */
    private const MARCAS = ['SAMSUNG', 'MOTOROLA', 'XIAOMI', 'REDMI', 'POCO', 'IPHONE', 'HUAWEI', 'LG', 'TCL', 'REALME', 'OPPO', 'HONOR', 'VIVO',
        'TECNO', 'ZTE', 'NOKIA', 'INFINIX'];

    /** Orden de las familias dentro de la marca (el resto va después, en orden natural). «#» = empieza con número. */
    private const FAMILIAS = ['SAMSUNG' => ['A', 'M', 'S', 'NOTE', 'J'], 'MOTOROLA' => ['E', 'G', 'EDGE', 'ONE', 'RAZR'], 'REDMI' => ['#', 'NOTE', 'A']];

    /** Marcas que se siguen escribiendo en el detalle aunque ya estén en el título («REDMI 9A», «IPHONE 11»). */
    private const MARCA_EN_DETALLE = ['XIAOMI', 'REDMI', 'POCO', 'IPHONE', 'REALME'];

    private const SIN_MARCA = 'OTRAS MARCAS';

    /** @return array{equipos: array<string, Hoja>, repuestos: array<string, Hoja>} hojas de cada documento */
    public static function documentos(): array
    {
        $articulos = ArticuloInventario::query()->where('activo', true)
            ->with(['marcaCatalogo:id,nombre', 'dispositivos.marca:id,nombre', 'dispositivos.codigos', 'proveedores'])
            ->orderBy('id')->get()
            ->groupBy(fn (ArticuloInventario $a) => ArticuloInventario::esLibre($a->categoria) ? 'libres' : ($a->categoria ?? 'modulo'));

        $repuestos = [];
        foreach (self::HOJAS_REPUESTOS as $categoria => $hoja) {
            $repuestos[$hoja] = self::hoja($hoja, self::porMarca($articulos->get($categoria, collect())->toBase()->flatMap(self::repuesto(...))));
        }
        $libres = $articulos->get('libres', collect())->toBase()->map(self::libre(...));
        $repuestos[self::HOJA_LIBRES] = self::hoja(self::HOJA_LIBRES, $libres->isEmpty() ? [] : [['marca' => null, 'filas' => self::ordenar(self::sinRepetir($libres))]]);

        $equipos = EquipoVenta::query()->with('dispositivo.marca')->orderBy('id')->get()->toBase()->map(self::equipo(...));

        return ['equipos' => ['Equipos' => self::hoja('Equipos', self::porMarca($equipos))], 'repuestos' => $repuestos];
    }

    /**
     * @param  list<array{marca: ?string, filas: list<Fila>}>  $grupos
     * @return Hoja
     */
    private static function hoja(string $nombre, array $grupos): array
    {
        return ['titulo' => 'LISTA DE '.mb_strtoupper($nombre), 'grupos' => $grupos];
    }

    /**
     * @param  Collection<int, array{marca: string, fila: Fila}>  $productos
     * @return list<array{marca: string, filas: list<Fila>}>
     */
    private static function porMarca(Collection $productos): array
    {
        $orden = array_flip(self::MARCAS);
        $lugar = fn (string $m) => $m === self::SIN_MARCA ? PHP_INT_MAX : ($orden[$m] ?? count($orden));

        return $productos->groupBy('marca')
            ->sortKeysUsing(fn ($x, $y) => ($lugar((string) $x) <=> $lugar((string) $y)) ?: strnatcasecmp((string) $x, (string) $y))
            ->map(fn (Collection $g, $marca) => ['marca' => (string) $marca, 'filas' => self::ordenar(self::sinRepetir($g->pluck('fila')), (string) $marca)])
            ->values()->all();
    }

    /**
     * Un solo renglón por detalle: primero el que tiene precio, después el disponible y después el más caro.
     *
     * @param  Collection<int, Fila>  $filas
     * @return Collection<int, Fila>
     */
    private static function sinRepetir(Collection $filas): Collection
    {
        $lugar = [self::DISPONIBLE => 0, self::CONSULTAR => 1, self::SIN_STOCK => 2];

        return $filas->groupBy(0)->map(fn (Collection $g) => $g->sort(fn (array $x, array $y) => (($x[1] === null) <=> ($y[1] === null))
            ?: ($lugar[$x[2]] <=> $lugar[$y[2]])
            ?: bccomp($y[1] ?? '0', $x[1] ?? '0', 2))->first())->values();
    }

    /**
     * @param  Collection<int, Fila>  $filas
     * @return list<Fila>
     */
    private static function ordenar(Collection $filas, string $marca = ''): array
    {
        return $filas->map(fn (array $f) => [self::lugar($f[0], $marca), $f])
            ->sort(fn (array $x, array $y) => ($x[0][0] <=> $y[0][0]) ?: strnatcasecmp($x[0][1], $y[0][1]) ?: strnatcasecmp($x[1][0], $y[1][0]))
            ->pluck(1)->values()->all();
    }

    /**
     * Familia y texto comparable: «GALAXY A05S», «A05S» y «MOTO G(10)», «G10» ordenan igual escritos de cualquier forma.
     *
     * @return array{int, string}
     */
    private static function lugar(string $detalle, string $marca): array
    {
        $texto = (string) preg_replace(['/^(GALAXY|MOTO|REDMI) /', '/[^\p{L}\p{N}+]+/u', '/(?<!\d)0+(?=\d)/'], ['', ' ', ''], $detalle);
        $texto = (string) preg_replace('/^(\p{L}+) (?=\d)/u', '$1', $texto);
        $familia = preg_match('/^\p{L}+/u', $texto, $m) ? $m[0] : '#';
        $familias = self::FAMILIAS[$marca] ?? null;
        if ($familias === null) {
            return [0, $texto];
        }
        $lugar = array_search($familia, $familias, true);

        return [$lugar === false ? count($familias) : $lugar, $texto];
    }

    /**
     * Un renglón por modelo compatible; sin compatibilidades cargadas, los modelos que dice el texto.
     *
     * @return list<array{marca: string, fila: Fila}>
     */
    private static function repuesto(ArticuloInventario $a): array
    {
        $nombre = NombreArticulo::para($a);
        $propia = self::marca($nombre['marca']);
        $modelos = $nombre['compatibles'] !== []
            ? array_map(fn (array $c) => [self::marca($c['marca']), mb_strtoupper($c['modelo'])], $nombre['compatibles'])
            : array_map(fn (string $m) => [self::marcaDelTexto($m) ?? $propia, $m], ModelosDelTexto::separar($nombre['modelo_original']));

        return array_map(fn (array $m) => [
            'marca' => $m[0],
            'fila' => self::fila(trim(self::sinMarca($m[1], $m[0]).' '.implode(' ', $nombre['extras'])), $a->getRawOriginal('precio_venta'), $a->stock),
        ], $modelos);
    }

    /** «REDMI 14C/POCO C75»: el segundo va debajo de POCO. */
    private static function marcaDelTexto(string $modelo): ?string
    {
        $primera = strtok($modelo, ' ');

        return in_array($primera, self::MARCAS, true) ? $primera : null;
    }

    /** La marca ya está en el título del grupo: «LG K42» → «K42». */
    private static function sinMarca(string $modelo, string $marca): string
    {
        return in_array($marca, self::MARCA_EN_DETALLE, true) ? $modelo : (preg_replace('/^'.preg_quote($marca, '/').'\s+/u', '', $modelo) ?? $modelo);
    }

    /** @return Fila */
    private static function libre(ArticuloInventario $a): array
    {
        return self::fila(NombreArticulo::texto(['proveedor' => null] + NombreArticulo::para($a)), $a->getRawOriginal('precio_venta'), $a->stock);
    }

    /** @return array{marca: string, fila: Fila} */
    private static function equipo(EquipoVenta $e): array
    {
        $memoria = implode(' / ', array_map(fn (int $gb) => "{$gb} GB", array_filter([$e->ram_gb, $e->almacenamiento_gb])));
        $marca = self::marca($e->dispositivo->marca->nombre);
        $detalle = implode(' · ', array_filter([self::sinMarca(mb_strtoupper($e->dispositivo->modelo), $marca), $memoria, (string) $e->condicion]));

        return ['marca' => $marca, 'fila' => self::fila($detalle, $e->getRawOriginal('precio_venta'), $e->stock)];
    }

    /** En el negocio se dice «IPHONE», no «APPLE». */
    private static function marca(string $marca): string
    {
        $marca = mb_strtoupper(trim($marca));

        return match ($marca) {
            '' => self::SIN_MARCA,
            'APPLE' => 'IPHONE',
            default => $marca,
        };
    }

    /**
     * Stock sin cargar (equipos) no es «sin stock»: se consulta.
     *
     * @return Fila
     */
    private static function fila(string $detalle, mixed $precio, ?int $stock): array
    {
        $precio = $precio === null ? null : Dinero::normalizar((string) $precio);

        return [
            mb_strtoupper($detalle),
            $precio !== null && Dinero::esPositivo($precio) ? $precio : null,
            match (true) {
                $stock === null => self::CONSULTAR,
                $stock > 0 => self::DISPONIBLE,
                default => self::SIN_STOCK,
            },
        ];
    }
}
