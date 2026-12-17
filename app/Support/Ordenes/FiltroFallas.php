<?php

namespace App\Support\Ordenes;

use App\Models\Falla;
use App\Models\TipoTrabajo;
use App\Support\Esquema\Etapa22;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Filtro «Fallas y trabajos» de Órdenes y del Taller: casillas de las fallas del catálogo y de los tipos de trabajo.
 * Deja las órdenes que tengan alguna de las marcadas, de cualquiera de los dos grupos.
 *
 * El catálogo repite la misma falla en cada tipo de equipo: acá es una sola casilla (por nombre) y vale por todas.
 * En la dirección van los números separados por coma (`fallas=3,8&trabajos=2`); lo que no existe se ignora.
 */
final readonly class FiltroFallas
{
    /**
     * @param  list<int>  $fallas  casillas marcadas (una por nombre)
     * @param  list<int>  $trabajos
     */
    private function __construct(private array $fallas, private array $trabajos) {}

    public static function desde(Request $request): self
    {
        $grupos = self::grupos();

        return new self(
            // Cada falla se lleva a su casilla, aunque la dirección traiga la de otro tipo de equipo.
            collect(self::numeros($request->query('fallas')))
                ->map(fn (int $id) => $grupos->search(fn (Collection $g) => $g->contains('id', $id)))
                ->filter(fn ($clave) => $clave !== false)->map(fn ($clave) => (int) $grupos[$clave]->min('id'))->unique()->sort()->values()->all(),
            // «tipo» es el filtro anterior, de un solo trabajo: los enlaces guardados siguen sirviendo.
            TipoTrabajo::query()->whereIn('id', self::numeros($request->query('trabajos') ?? $request->query('tipo')))
                ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );
    }

    /** @return array{fallas: string, trabajos: string} para la dirección y la pantalla ('' = sin marcar) */
    public function valores(): array
    {
        return ['fallas' => implode(',', $this->fallas), 'trabajos' => implode(',', $this->trabajos)];
    }

    /**
     * @template T of Builder
     *
     * @param  T  $q
     * @return T
     */
    public function aplicar(Builder $q): Builder
    {
        if ($this->fallas === [] && $this->trabajos === []) {
            return $q;
        }
        $ids = self::grupos()->filter(fn (Collection $g) => in_array((int) $g->min('id'), $this->fallas, true))->flatten()->pluck('id')->all();

        return $q->where(function (Builder $w) use ($ids) {
            if ($ids !== []) {
                $w->orWhereIn('ordenes_reparacion.id', DB::table('orden_fallas')->whereIn('falla_id', $ids)->select('orden_id'));
            }
            if ($this->trabajos !== []) {
                $w->orWhereIn('ordenes_reparacion.id', DB::table('orden_tipo_trabajo')->whereIn('tipo_trabajo_id', $this->trabajos)->select('orden_id'));
            }
        });
    }

    /**
     * Casillas para elegir. Lo desactivado en Ajustes solo aparece si alguna orden lo usa.
     *
     * @return array{fallas: list<array{valor: string, texto: string}>, trabajos: list<array{valor: string, texto: string}>}
     */
    public static function opciones(): array
    {
        $grupos = self::grupos();
        $usadas = $grupos->isEmpty() ? collect() : DB::table('orden_fallas')->distinct()->pluck('falla_id');

        return [
            'fallas' => $grupos->filter(fn (Collection $g) => $g->contains('activo', true) || $g->pluck('id')->intersect($usadas)->isNotEmpty())->map(fn (Collection $g) => [
                'valor' => (string) $g->min('id'),
                'texto' => $g->first()->nombre.($g->contains('activo', true) ? '' : ' (inactiva)'),
            ])->values()->all(),
            'trabajos' => TipoTrabajo::query()->where(fn (Builder $q) => $q->where('activo', true)->orWhereHas('ordenes'))
                ->orderBy('orden')->orderBy('nombre')->get(['id', 'nombre', 'activo'])
                ->map(fn (TipoTrabajo $t) => ['valor' => (string) $t->id, 'texto' => $t->nombre.($t->activo ? '' : ' (inactivo)')])->values()->all(),
        ];
    }

    /** @return Collection<string, Collection<int, Falla>> fallas del catálogo con el mismo nombre, por orden alfabético */
    private static function grupos(): Collection
    {
        return Etapa22::migrada()
            ? Falla::query()->orderBy('id')->get(['id', 'nombre', 'activo'])->toBase()
                ->groupBy(fn (Falla $f) => Str::lower(Str::ascii(trim($f->nombre))))->sortKeys()
            : collect();
    }

    /** @return list<int> */
    private static function numeros(mixed $valor): array
    {
        return is_string($valor)
            ? collect(explode(',', $valor))->filter(fn (string $v) => preg_match('/^\d{1,9}$/', $v) === 1)->map(fn (string $v) => (int) $v)->unique()->values()->all()
            : [];
    }
}
