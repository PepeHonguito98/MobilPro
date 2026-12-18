<?php

namespace App\Support\Inventario\Cajas;

use App\Models\ArticuloInventario;
use App\Models\Marca;
use App\Support\Esquema\CodigosCaja;
use App\Support\Esquema\P01Complemento;
use App\Support\Numerador;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Asigna los códigos de caja de los módulos (ver CodigoCaja).
 *
 * - El número es del modelo principal dentro de la marca: si otro artículo del mismo modelo ya tiene número, se
 *   reusa; si no, se toma el siguiente de la marca (contador «CAJA-PRE» de la tabla numeradores, que solo avanza).
 * - Solo se numeran módulos activos con marca y modelo principal. Los demás quedan sin código para asignarlo a mano.
 * - Un código ya asignado no se recalcula: la etiqueta ya está pegada en la caja.
 * - La marca se bloquea mientras se asigna, así dos altas a la vez no reciben el mismo número.
 */
final class AsignadorCodigos
{
    /** Prefijos propuestos para las marcas del inventario; las demás usan sus primeras letras. */
    public const PREFIJOS = [
        'SAMSUNG' => 'SAM', 'MOTOROLA' => 'MOT', 'REDMI' => 'RED', 'APPLE' => 'APP', 'ZTE' => 'ZTE', 'LG' => 'LGE',
        'HONOR' => 'HON', 'VIVO' => 'VIV', 'OPPO' => 'OPP', 'HUAWEI' => 'HUA', 'TCL' => 'TCL', 'INFINIX' => 'INF',
        'NOKIA' => 'NOK', 'TECNO' => 'TEC', 'XIAOMI' => 'XIA', 'REALME' => 'RLM', 'POCO' => 'POC',
    ];

    /** Clave del contador de una marca en la tabla numeradores. */
    public static function contador(string $prefijo): string
    {
        return 'CAJA-'.$prefijo;
    }

    /** ¿Ya se numeró el inventario? Antes de eso las altas no reciben código solas (se respeta el orden por modelo). */
    public static function iniciada(): bool
    {
        return CodigosCaja::migrada() && ArticuloInventario::query()->whereNotNull('codigo_caja')->exists();
    }

    /** Lleva código: módulo activo (los repuestos sin categoría son módulos). */
    public static function lleva(ArticuloInventario $articulo): bool
    {
        $categoria = P01Complemento::migrada() ? ($articulo->categoria ?? 'modulo') : 'modulo';

        return $categoria === 'modulo' && (bool) ($articulo->activo ?? true);
    }

    /** Alta o edición: si el artículo no tiene código y ya se numeró el inventario, le asigna uno. */
    public static function asignarSiCorresponde(ArticuloInventario $articulo): ?string
    {
        if (! self::iniciada() || $articulo->codigo_caja !== null || ! self::lleva($articulo)) {
            return $articulo->codigo_caja;
        }

        return self::asignar($articulo);
    }

    /** Asigna y guarda el código del artículo; null si no tiene marca o modelo principal. */
    public static function asignar(ArticuloInventario $articulo): ?string
    {
        return DB::transaction(function () use ($articulo) {
            $principal = self::principal($articulo);
            if ($articulo->marca_id === null || $principal === null) {
                return null;
            }
            $marca = Marca::query()->lockForUpdate()->findOrFail($articulo->marca_id);
            $articulo->refresh();
            if ($articulo->codigo_caja !== null) {
                return $articulo->codigo_caja;
            }

            $prefijo = self::prefijoDe($marca);
            $numero = self::numeroDelModelo($marca->id, $principal, $prefijo)
                ?? Numerador::siguienteDe(self::contador($prefijo), self::mayorUsado($prefijo));
            $codigo = self::libre($prefijo, $numero, CodigoCaja::sufijo($articulo->calidad, (bool) $articulo->con_marco), $articulo->color);

            $articulo->forceFill(['codigo_caja' => $codigo])->save();

            return $codigo;
        });
    }

    /**
     * Base del código que le correspondería (prefijo y número, sin sufijo), sin asignar nada: la del código que ya
     * tiene, la de su modelo o la próxima de la marca. Para el botón «Usar sugerido» del formulario.
     */
    public static function base(ArticuloInventario $articulo): ?string
    {
        if (($partes = CodigoCaja::partes($articulo->codigo_caja)) !== null) {
            return CodigoCaja::formato($partes['prefijo'], $partes['numero']);
        }
        $principal = self::principal($articulo);
        $marca = $articulo->marca_id ? Marca::find($articulo->marca_id) : null;
        if ($principal === null || $marca === null) {
            return null;
        }
        $prefijo = $marca->prefijo_caja ?? self::proponerPrefijo($marca);
        $numero = self::numeroDelModelo($marca->id, $principal, $prefijo)
            ?? max(self::mayorUsado($prefijo), (int) DB::table('numeradores')->where('clave', self::contador($prefijo))->value('ultimo')) + 1;

        return CodigoCaja::formato($prefijo, $numero);
    }

    /**
     * Numera todos los módulos activos sin código: por marca y, dentro de la marca, por modelo en orden natural
     * (A01, A02, A10, A100). Las variantes de un modelo comparten su número. Devuelve lo asignado y lo que quedó sin
     * numerar. Se llama dentro de una transacción (el comando la deshace con --dry-run).
     *
     * @param  array<string, string>  $prefijos  marca => prefijo elegido (solo para marcas sin códigos todavía)
     * @return array{asignados: list<array{id: int, marca: string, modelo: string, codigo: string, stock: int}>, sin_modelo: list<array{id: int, marca: string, texto: string}>}
     */
    public static function numerarTodo(array $prefijos = []): array
    {
        foreach ($prefijos as $nombre => $prefijo) {
            self::fijarPrefijo(Marca::where('nombre', Marca::normalizar($nombre))->firstOrFail(), $prefijo);
        }

        $articulos = ArticuloInventario::query()
            ->whereNull('codigo_caja')
            ->where('activo', true)
            ->when(P01Complemento::migrada(), fn ($q) => $q->where('categoria', 'modulo'))
            ->with(['marcaCatalogo:id,nombre', 'dispositivos' => fn ($q) => $q->select('dispositivos.id', 'dispositivos.modelo')])
            ->get();

        $sinModelo = [];
        $conModelo = new Collection;
        foreach ($articulos as $a) {
            $principal = $a->dispositivos->first(fn ($d) => (bool) $d->pivot->principal);
            if ($a->marca_id === null || $principal === null) {
                $sinModelo[] = ['id' => $a->id, 'marca' => $a->marcaCatalogo?->nombre ?? (string) $a->marca, 'texto' => trim($a->marca.' '.$a->modelo)];

                continue;
            }
            $conModelo->push(['articulo' => $a, 'marca' => $a->marcaCatalogo->nombre, 'modelo' => $principal->modelo]);
        }

        // Marca, modelo (orden natural), variante (sin sufijo, M, O, OM…) y color.
        $ordenados = $conModelo->sort(fn ($x, $y) => strcmp($x['marca'], $y['marca'])
            ?: strnatcasecmp($x['modelo'], $y['modelo'])
            ?: strcmp(self::ordenVariante($x['articulo']), self::ordenVariante($y['articulo']))
            ?: strcmp((string) $x['articulo']->color, (string) $y['articulo']->color)
            ?: $x['articulo']->id <=> $y['articulo']->id);

        $asignados = [];
        foreach ($ordenados as $fila) {
            $codigo = self::asignar($fila['articulo']);
            $asignados[] = ['id' => $fila['articulo']->id, 'marca' => $fila['marca'], 'modelo' => $fila['modelo'],
                'codigo' => (string) $codigo, 'stock' => (int) $fila['articulo']->stock];
        }

        return ['asignados' => $asignados, 'sin_modelo' => $sinModelo];
    }

    /** Prefijo de la marca; si no tiene, le asigna el propuesto (único). */
    public static function prefijoDe(Marca $marca): string
    {
        if ($marca->prefijo_caja === null) {
            $marca->forceFill(['prefijo_caja' => self::proponerPrefijo($marca)])->save();
        }

        return $marca->prefijo_caja;
    }

    /** Cambia el prefijo de una marca que todavía no tiene códigos asignados. */
    public static function fijarPrefijo(Marca $marca, string $prefijo): void
    {
        $prefijo = mb_strtoupper(trim($prefijo));
        if (preg_match('/^[A-Z0-9]{2,5}$/', $prefijo) !== 1) {
            throw new InvalidArgumentException("El prefijo «{$prefijo}» debe tener de 2 a 5 letras o números.");
        }
        if (Marca::where('prefijo_caja', $prefijo)->whereKeyNot($marca->id)->exists()) {
            throw new InvalidArgumentException("El prefijo «{$prefijo}» ya es de otra marca.");
        }
        if ($marca->prefijo_caja !== null && $marca->prefijo_caja !== $prefijo
            && ArticuloInventario::where('codigo_caja', 'like', $marca->prefijo_caja.'-%')->exists()) {
            throw new InvalidArgumentException("{$marca->nombre} ya tiene códigos con «{$marca->prefijo_caja}»: no se cambia.");
        }
        $marca->forceFill(['prefijo_caja' => $prefijo])->save();
    }

    /** El de la lista, o las primeras letras del nombre; si ya es de otra marca, se busca otro. */
    public static function proponerPrefijo(Marca $marca): string
    {
        $letras = preg_replace('/[^A-Z0-9]/', '', Str::ascii(mb_strtoupper($marca->nombre)));
        $candidatos = array_filter([
            self::PREFIJOS[$marca->nombre] ?? null,
            substr($letras, 0, 3),
            substr($letras, 0, 2).substr($letras, -1),
            substr($letras, 0, 4),
        ], fn ($c) => $c !== null && strlen($c) >= 2);
        foreach ([...$candidatos, ...array_map(fn ($n) => substr($letras, 0, 2).$n, range(1, 9))] as $candidato) {
            if (! Marca::where('prefijo_caja', $candidato)->whereKeyNot($marca->id)->exists()) {
                return $candidato;
            }
        }

        throw new InvalidArgumentException("No se encontró un prefijo libre para {$marca->nombre}.");
    }

    /** Mayor número usado con ese prefijo en los artículos (0 si ninguno). */
    public static function mayorUsado(string $prefijo): int
    {
        return ArticuloInventario::query()->where('codigo_caja', 'like', $prefijo.'-%')->pluck('codigo_caja')
            ->map(fn ($c) => CodigoCaja::partes($c))
            ->filter(fn ($p) => $p !== null && $p['prefijo'] === $prefijo)
            ->max('numero') ?? 0;
    }

    /** Número que ya tiene ese modelo (otro artículo de la marca con el mismo principal), si tiene. */
    private static function numeroDelModelo(int $marcaId, int $dispositivoId, string $prefijo): ?int
    {
        $codigo = ArticuloInventario::query()
            ->where('marca_id', $marcaId)
            ->where('codigo_caja', 'like', $prefijo.'-%')
            ->whereHas('dispositivos', fn ($q) => $q->whereKey($dispositivoId)->where('articulo_dispositivo.principal', true))
            ->orderBy('codigo_caja')
            ->value('codigo_caja');

        return CodigoCaja::partes($codigo)['numero'] ?? null;
    }

    /** Código que no esté usado: con el color si hace falta, y si no alcanza, con una letra (A, B…). */
    private static function libre(string $prefijo, int $numero, string $sufijo, ?string $color): string
    {
        $extraColor = substr(preg_replace('/[^A-Z]/', '', Str::ascii(mb_strtoupper((string) $color))), 0, 3);
        foreach (array_unique(['', $extraColor, ...range('A', 'Z')]) as $extra) {
            $codigo = CodigoCaja::formato($prefijo, $numero, $sufijo, $extra);
            if (! ArticuloInventario::where('codigo_caja', $codigo)->exists()) {
                return $codigo;
            }
        }

        throw new InvalidArgumentException("No hay códigos libres para {$prefijo}-{$numero}.");
    }

    private static function principal(ArticuloInventario $articulo): ?int
    {
        $id = $articulo->dispositivos()->wherePivot('principal', true)->value('dispositivos.id');

        return $id !== null ? (int) $id : null;
    }

    private static function ordenVariante(ArticuloInventario $a): string
    {
        return CodigoCaja::claveOrden(CodigoCaja::formato('XX', 1, CodigoCaja::sufijo($a->calidad, (bool) $a->con_marco)));
    }
}
