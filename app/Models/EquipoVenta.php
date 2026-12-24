<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Equipo para la venta (inventario comercial, etapa 10).
 *
 * Variante comercial de un modelo del catálogo técnico: el mismo dispositivo
 * puede tener varias (128 GB / 256 GB, nuevo / usado…). Marca y modelo salen
 * del dispositivo. Independiente de los módulos (articulos_inventario).
 *
 * stock NULL = sin cargar (estado gris); stock 0 = sin unidades (rojo).
 *
 * @property int $id
 * @property int $dispositivo_id
 * @property string|null $condicion
 * @property int|null $ram_gb
 * @property int|null $almacenamiento_gb
 * @property string|null $precio_venta
 * @property int|null $stock
 * @property int|null $stock_minimo
 */
class EquipoVenta extends Model
{
    protected $table = 'equipos_venta';

    public const CONDICIONES = ['nuevo', 'usado'];

    protected $fillable = [
        'dispositivo_id',
        'condicion',
        'ram_gb',
        'almacenamiento_gb',
        'precio_venta',
        'stock',
        'stock_minimo',
        'estado_fisico',
        'bateria_porcentaje',
        'accesorios',
        'descripcion',
        'observaciones',
        'requiere_revision',
        'motivo_revision',
        'proveedor_id',
    ];

    protected function casts(): array
    {
        return [
            'ram_gb' => 'integer',
            'almacenamiento_gb' => 'integer',
            'precio_venta' => 'decimal:2',
            'stock' => 'integer',
            'stock_minimo' => 'integer',
            'bateria_porcentaje' => 'integer',
            'requiere_revision' => 'boolean',
        ];
    }

    public function dispositivo(): BelongsTo
    {
        return $this->belongsTo(Dispositivo::class);
    }

    /** Proveedor del equipo (migración 2027_01_24_100000; opcional). */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    /**
     * Estado del stock (mismas reglas que Módulos, más "sin cargar"):
     * sin_cargar = stock NULL · sin_stock = 0 · bajo = 1..mínimo · disponible = más que el mínimo.
     */
    public function estadoStock(): string
    {
        if ($this->stock === null) {
            return 'sin_cargar';
        }
        if ($this->stock === 0) {
            return 'sin_stock';
        }

        return $this->stock <= (int) $this->stock_minimo ? 'bajo' : 'disponible';
    }

    /** Filtro por estado del stock (las mismas reglas que estadoStock()). */
    public function scopeEstadoStock(Builder $q, string $estado): Builder
    {
        return match ($estado) {
            'sin_cargar' => $q->whereNull('stock'),
            'sin_stock' => $q->where('stock', 0),
            'bajo' => $q->where('stock', '>', 0)->whereRaw('stock <= COALESCE(stock_minimo, 0)'),
            'disponible' => $q->whereRaw('stock > COALESCE(stock_minimo, 0)'),
            default => $q,
        };
    }

    /**
     * Otra variante igual del mismo modelo (para no duplicar un producto comercial):
     * mismo dispositivo, condición, almacenamiento y RAM. Los usados no se comparan,
     * porque cada unidad puede ser distinta (estado físico, batería).
     */
    public static function varianteExistente(int $dispositivoId, ?string $condicion, ?int $almacenamiento, ?int $ram, ?int $excepto = null): ?self
    {
        if ($condicion === 'usado') {
            return null;
        }

        return self::query()
            ->where('dispositivo_id', $dispositivoId)
            ->when($condicion === null, fn ($q) => $q->whereNull('condicion'), fn ($q) => $q->where('condicion', $condicion))
            ->when($almacenamiento === null, fn ($q) => $q->whereNull('almacenamiento_gb'), fn ($q) => $q->where('almacenamiento_gb', $almacenamiento))
            ->when($ram === null, fn ($q) => $q->whereNull('ram_gb'), fn ($q) => $q->where('ram_gb', $ram))
            ->when($excepto, fn ($q) => $q->whereKeyNot($excepto))
            ->first();
    }
}
