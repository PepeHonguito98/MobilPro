<?php

namespace App\Models;

use App\Support\Esquema\StockProveedores;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

/**
 * Artículo (módulo) del inventario.
 *
 * Marca y modelos salen del CATÁLOGO, por relaciones (etapa 8):
 * - marca_id → marcas: marca del artículo (marcaCatalogo).
 * - dispositivos: compatibilidades (articulo_dispositivo). Una de ellas es el
 *   modelo PRINCIPAL (pivot `principal`); las demás son compatibles adicionales.
 *   Cada relación guarda su `origen` (formulario, nombre, descripcion, equivalencia)
 *   y el `lote_id` de la carga masiva que la creó (NULL = formulario).
 * - proveedores: varios proveedores, cada uno con su coste en USDT.
 *
 * Las columnas de texto `marca` y `modelo` son el TEXTO ORIGINAL de los 489
 * artículos migrados: no se usan como fuente de datos ni se editan (las protege
 * la huella de integridad). Los artículos nuevos las dejan en NULL.
 */
class ArticuloInventario extends Model
{
    protected $table = 'articulos_inventario';

    /** Únicas calidades de módulo admitidas. */
    public const CALIDADES = ['ORIGINAL', 'OLED', 'INCELL'];

    /**
     * Complemento P01: categorías del inventario, todas en esta misma tabla (sin catálogos aparte).
     * «modulo» es la de siempre (pantallas): todos los artículos anteriores quedan en ella.
     */
    public const CATEGORIAS = [
        'modulo' => 'Módulos',
        'glass' => 'Hojas de glass',
        'bateria' => 'Baterías',
        'subplaca' => 'Subplacas',
        'tapa' => 'Tapas',
        // I2: repuestos que el local reparó para vender (marca y modelo, como los demás repuestos).
        'refaccionado' => 'Refaccionados',
        // Clasificaciones comerciales (sin datos previos: se usan desde el formulario).
        'insumo' => 'Insumos',
        'accesorio' => 'Accesorios',
        'otro' => 'Otros',
    ];

    /** Nombre en singular, para la etiqueta del buscador y de la ficha. */
    public const CATEGORIA_SINGULAR = [
        'modulo' => 'Módulo',
        'glass' => 'Glass',
        'bateria' => 'Batería',
        'subplaca' => 'Subplaca',
        'tapa' => 'Tapa',
        'refaccionado' => 'Refaccionado',
        'insumo' => 'Insumo',
        'accesorio' => 'Accesorio',
        'otro' => 'Otro',
    ];

    /**
     * Clasificación comercial del inventario: cada una agrupa categorías de esta tabla.
     * «Equipos» no está acá: son los equipos a la venta (tabla equipos_venta, otra página).
     * Repuestos conserva sus cinco categorías como subclasificación.
     */
    public const CLASIFICACIONES = [
        'repuestos' => ['texto' => 'Repuestos', 'categorias' => ['modulo', 'glass', 'bateria', 'subplaca', 'tapa', 'refaccionado']],
        'insumos' => ['texto' => 'Insumos', 'categorias' => ['insumo']],
        'accesorios' => ['texto' => 'Accesorios', 'categorias' => ['accesorio']],
        'otros' => ['texto' => 'Otros', 'categorias' => ['otro']],
    ];

    /**
     * Categorías de artículos «libres»: nombre escrito a mano (se guarda en `modelo`),
     * marca y compatibilidades opcionales. Los repuestos siguen exigiendo marca y modelo.
     */
    public const CATEGORIAS_LIBRES = ['insumo', 'accesorio', 'otro'];

    public static function clasificacionDe(?string $categoria): string
    {
        foreach (self::CLASIFICACIONES as $clave => $c) {
            if (in_array($categoria ?? 'modulo', $c['categorias'], true)) {
                return $clave;
            }
        }

        return 'repuestos';
    }

    public static function esLibre(?string $categoria): bool
    {
        return in_array($categoria, self::CATEGORIAS_LIBRES, true);
    }

    protected $fillable = [
        'categoria',
        'marca_id',
        'marca',
        'modelo',
        'codigo',
        'descripcion',
        'precio_venta',
        'stock',
        'stock_minimo',
        'en_camino',
        'activo',
        'con_marco',
        'color',
        'calidad',
        'codigo_caja',
    ];

    protected function casts(): array
    {
        return [
            'precio_venta' => 'decimal:2',
            'stock' => 'integer',
            'stock_minimo' => 'integer',
            'en_camino' => 'integer',
            'activo' => 'boolean',
            'con_marco' => 'boolean',
        ];
    }

    /** Negro (o vacío) se guarda como NULL; el resto con la primera letra en mayúscula. */
    public static function normalizarColor(?string $color): ?string
    {
        $color = trim((string) $color);

        if ($color === '' || mb_strtolower($color) === 'negro') {
            return null;
        }

        return mb_convert_case($color, MB_CASE_TITLE);
    }

    protected function color(): Attribute
    {
        return Attribute::make(set: fn (?string $valor) => self::normalizarColor($valor));
    }

    /** Marca del catálogo (el texto original queda en la columna `marca`). */
    public function marcaCatalogo(): BelongsTo
    {
        return $this->belongsTo(Marca::class, 'marca_id');
    }

    /** Compatibilidades: dispositivos del catálogo (el principal primero). */
    public function dispositivos(): BelongsToMany
    {
        return $this->belongsToMany(Dispositivo::class, 'articulo_dispositivo')
            ->withPivot(['principal', 'origen', 'lote_id'])
            ->withTimestamps();
    }

    /**
     * Guarda las compatibilidades del artículo: el modelo principal + los adicionales.
     *
     * - No duplica (la clave primaria lo impide y la lista se depura antes).
     * - Las relaciones que ya existían conservan su origen y lote; solo cambia `principal`.
     * - Mantiene la regla de dispositivos activos (Dispositivo::sincronizarActivos)
     *   para los dispositivos agregados y quitados.
     *
     * @param  list<int>  $ids  todos los dispositivos compatibles (incluido o no el principal)
     * @return array{attached: list<int>, detached: list<int>, updated: list<int>}
     */
    public function guardarCompatibilidades(?int $principalId, array $ids, string $origen = 'formulario', ?int $loteId = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $principalId ? [$principalId, ...$ids] : $ids)));
        $actuales = $this->dispositivos()->get()->mapWithKeys(fn ($d) => [$d->id => (bool) $d->pivot->principal])->all();

        $agregar = array_values(array_diff($ids, array_keys($actuales)));
        $quitar = array_values(array_diff(array_keys($actuales), $ids));

        $cambioPrincipal = [];
        foreach (array_intersect(array_keys($actuales), $ids) as $id) {
            if ($actuales[$id] !== ($id === $principalId)) {
                $cambioPrincipal[] = $id;
            }
        }

        DB::transaction(function () use ($agregar, $quitar, $cambioPrincipal, $principalId, $origen, $loteId) {
            if ($quitar !== []) {
                $this->dispositivos()->detach($quitar);
            }
            foreach ($cambioPrincipal as $id) {
                $this->dispositivos()->updateExistingPivot($id, ['principal' => $id === $principalId]);
            }
            if ($agregar !== []) {
                $this->dispositivos()->attach(collect($agregar)->mapWithKeys(fn ($id) => [$id => [
                    'principal' => $id === $principalId, 'origen' => $origen, 'lote_id' => $loteId,
                ]])->all());
            }
            Dispositivo::sincronizarActivos([...$agregar, ...$quitar]);
        });
        $this->unsetRelation('dispositivos');

        return ['attached' => $agregar, 'detached' => $quitar, 'updated' => $cambioPrincipal];
    }

    public function proveedores(): BelongsToMany
    {
        return $this->belongsToMany(Proveedor::class, 'articulo_proveedor')
            // precio_venta por proveedor solo existe con la migración de stock por proveedor.
            ->withPivot(['coste_usdt', 'referencia', 'observaciones', 'preferido', ...(StockProveedores::migrada() ? ['precio_venta'] : [])])
            ->withTimestamps();
    }
}
