<?php

namespace App\Models;

use App\Support\Catalogo\IdentidadEquipo;
use App\Support\Catalogo\Normalizador;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Celular del catálogo. El modelo comercial es lo que se muestra;
 * los códigos técnicos (dispositivo_codigos) solo sirven para identificarlo y buscarlo.
 *
 * Columnas de trazabilidad (migración 2026_12_03_120000):
 * - clave: nombre normalizado para detectar duplicados ("Galaxy A13" y "A13" → "a13").
 * - fuente / fuente_ref / fecha_fuente: de dónde salió (google_play, wikipedia; NULL = carga manual).
 * - importacion_id: lote de catalogo_importaciones que lo creó (para poder revertir).
 * - verificado_at: cuándo lo revisó una persona (por ahora no se usa).
 *
 * Año de lanzamiento (migración 2026_12_03_130000, comando catalogo:anios):
 * - anio_lanzamiento: año del lanzamiento comercial; NULL = sin dato confiable ("Unknown").
 * - anio_fuente: de dónde salió (ej. "wikipedia:Samsung Galaxy A13#rev=123").
 * - anio_verificado_at: cuándo se verificó contra las fuentes.
 * El año es del modelo comercial, no de cada código técnico.
 */
class Dispositivo extends Model
{
    protected $table = 'dispositivos';

    // "activo" no es asignable: lo calcula sincronizarActivos() (ver booted()).
    // P01 v3: tipo_equipo (tablet, laptop, televisor…); NULL = se infiere del nombre (IdentidadEquipo::tipo).
    protected $fillable = ['marca_id', 'modelo', 'clave', 'observaciones', 'tipo_equipo'];

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'anio_lanzamiento' => 'integer',
            'anio_verificado_at' => 'datetime',
        ];
    }

    /**
     * REGLA: `activo` = el dispositivo es compatibilidad de al menos un módulo
     * (tiene una fila en articulo_dispositivo). No se elige a mano: se calcula.
     *
     * - Al crearse un dispositivo (a mano, por importación o por cualquier otro camino)
     *   todavía no tiene compatibilidades → nace inactivo.
     * - Cada lugar que agrega o quita compatibilidades llama a sincronizarActivos()
     *   (formulario de artículo, inventario:aplicar-compatibilidades…).
     * - inventario:sincronizar-activos recalcula todo el catálogo.
     * - Última barrera: si se intenta guardar un `activo` que contradice la regla,
     *   el modelo lo impide.
     */
    protected static function booted(): void
    {
        static::creating(function (self $d) {
            $d->activo = false;
        });

        static::updating(function (self $d) {
            if ($d->isDirty('activo') && $d->activo !== $d->enUso()) {
                throw new \LogicException("El estado activo del dispositivo {$d->id} es automático: solo está activo si algún módulo lo usa.");
            }
        });
    }

    /** ¿Algún artículo del inventario lo tiene como compatibilidad? */
    public function enUso(): bool
    {
        return $this->exists && $this->articulos()->exists();
    }

    /**
     * Pone `activo` según la regla: true si tiene alguna compatibilidad, false si no.
     * Solo cambia `activo` (y su updated_at); nunca otra columna ni otro registro.
     *
     * @param  list<int>|null  $ids  limitar a estos dispositivos (null = todo el catálogo)
     * @return array{activados: int, desactivados: int}
     */
    public static function sincronizarActivos(?array $ids = null): array
    {
        if ($ids === []) {
            return ['activados' => 0, 'desactivados' => 0];
        }
        $usado = fn ($q) => $q->selectRaw('1')->from('articulo_dispositivo')
            ->whereColumn('articulo_dispositivo.dispositivo_id', 'dispositivos.id');
        $base = fn () => self::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids));

        return [
            'activados' => $base()->where('activo', false)->whereExists($usado)
                ->update(['activo' => true, 'updated_at' => now()]),
            'desactivados' => $base()->where('activo', true)->whereNotExists($usado)
                ->update(['activo' => false, 'updated_at' => now()]),
        ];
    }

    /** Quita espacios de más. Se respeta cómo lo escribe el usuario (ej. "Galaxy A13"). */
    public static function normalizarModelo(string $modelo): string
    {
        return preg_replace('/\s+/u', ' ', trim($modelo));
    }

    /** Busca un dispositivo de la marca sin distinguir mayúsculas (evita duplicados). */
    public static function deMarcaYModelo(int $marcaId, string $modelo): ?self
    {
        return self::where('marca_id', $marcaId)
            ->whereRaw('LOWER(modelo) = ?', [mb_strtolower(self::normalizarModelo($modelo))])
            ->first();
    }

    /**
     * Nombre para mostrar «marca modelo» sin repetir la marca: el catálogo importado guarda
     * muchos modelos con su nombre comercial completo («Motorola Defy 2», «HONOR 70»), y
     * anteponer la marca los mostraba dos veces. Solo afecta lo que se muestra: el modelo
     * guardado, las claves y las búsquedas no cambian. Misma regla en resources/js/lib/nombreEquipo.ts.
     */
    public static function nombreVisible(?string $marca, ?string $modelo): string
    {
        $marca = trim((string) $marca);
        $modelo = trim(preg_replace('/\s+/u', ' ', (string) $modelo));
        if ($marca === '') {
            return $modelo;
        }
        // La marca ya está al principio del modelo (como palabra completa, sin distinguir mayúsculas).
        if ($modelo !== '' && preg_match('/^'.preg_quote($marca, '/').'(\s|$)/iu', $modelo)) {
            return $modelo;
        }

        return trim($marca.' '.$modelo);
    }

    /** P01 v3: tipo efectivo: el cargado en el catálogo o, si no tiene, el que dice su nombre. */
    public function tipoEfectivo(): string
    {
        return $this->tipo_equipo ?? IdentidadEquipo::tipo($this->modelo);
    }

    public function nombreCompleto(): string
    {
        return self::nombreVisible($this->marca?->nombre, $this->modelo);
    }

    /**
     * Clave de duplicados de un modelo dentro de su marca, con las mismas reglas
     * que usa la importación del catálogo (ver App\Support\Catalogo\Normalizador::clave).
     * Ejemplo: claveDe('SAMSUNG', 'Galaxy A13') === claveDe('SAMSUNG', 'A13') === 'a13'.
     */
    public static function claveDe(string $marca, string $modelo): string
    {
        return Normalizador::clave(Normalizador::marcaDeInventario(Marca::normalizar($marca)), $modelo);
    }

    /** Dispositivo de la marca con esa clave (o sea, el "mismo modelo" escrito distinto). */
    public static function deMarcaYClave(int $marcaId, string $clave): ?self
    {
        return self::where('marca_id', $marcaId)->where('clave', $clave)->first();
    }

    public function marca(): BelongsTo
    {
        return $this->belongsTo(Marca::class);
    }

    public function codigos(): HasMany
    {
        return $this->hasMany(DispositivoCodigo::class)->orderBy('codigo');
    }

    public function articulos(): BelongsToMany
    {
        return $this->belongsToMany(ArticuloInventario::class, 'articulo_dispositivo')->withTimestamps();
    }

    /**
     * Busca por modelo comercial, por marca + modelo ("samsung a13") o por código
     * técnico (sin distinguir mayúsculas).
     */
    public function scopeBuscar(Builder $q, string $texto): Builder
    {
        $like = Normalizador::contiene(trim($texto));

        return $q->where(fn ($q) => $q
            ->whereRaw(Normalizador::columna('dispositivos.modelo').' LIKE ? ESCAPE \'!\'', [$like])
            ->orWhereRaw(Normalizador::columna("(SELECT marcas.nombre FROM marcas WHERE marcas.id = dispositivos.marca_id) || ' ' || dispositivos.modelo")." LIKE ? ESCAPE '!'", [$like])
            // "samsung a13" también encuentra "Galaxy A13" (clave normalizada: "a13").
            ->orWhereRaw(Normalizador::columna("(SELECT marcas.nombre FROM marcas WHERE marcas.id = dispositivos.marca_id) || ' ' || COALESCE(dispositivos.clave, '')")." LIKE ? ESCAPE '!'", [$like])
            ->orWhereHas('codigos', fn ($c) => $c->whereRaw(Normalizador::columna('codigo').' LIKE ? ESCAPE \'!\'', [$like])));
    }

    /**
     * Prioridad de la búsqueda: primero los que coinciden por modelo comercial ("A13" →
     * Galaxy A13), después por marca + modelo, y al final los encontrados solo por código
     * técnico (ej. "A1303" de un iPhone viejo). Solo ordena; no filtra.
     */
    public function scopeOrdenRelevancia(Builder $q, string $texto): Builder
    {
        $like = Normalizador::contiene(trim($texto));

        return $q->orderByRaw(
            'CASE WHEN '.Normalizador::columna('dispositivos.modelo')." LIKE ? ESCAPE '!' THEN 0
                WHEN ".Normalizador::columna("(SELECT marcas.nombre FROM marcas WHERE marcas.id = dispositivos.marca_id) || ' ' || dispositivos.modelo")." LIKE ? ESCAPE '!'
                    OR ".Normalizador::columna("(SELECT marcas.nombre FROM marcas WHERE marcas.id = dispositivos.marca_id) || ' ' || COALESCE(dispositivos.clave, '')")." LIKE ? ESCAPE '!' THEN 1
                ELSE 2 END",
            [$like, $like, $like],
        );
    }
}
