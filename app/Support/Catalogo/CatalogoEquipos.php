<?php

namespace App\Support\Catalogo;

use App\Models\Dispositivo;
use App\Models\Marca;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * P01 v3 — Carga del catálogo de tablets, laptops y televisores
 * (database/data/p01v3/catalogo-equipos.json), con la forma:
 * {"fuente": "...", "categorias": {"tablet": [{"marca": "Apple", "modelos": ["iPad …"], "fuentes": ["https://…"]}], …}}.
 *
 * - La marca se busca sin distinguir mayúsculas ni espacios (Marca::normalizar, y «iPhone» → APPLE como
 *   en el inventario); si no existe se crea. Nunca se duplica.
 * - El modelo se busca por (marca, clave) y por nombre sin mayúsculas: si ya existe solo se completa su
 *   tipo_equipo cuando estaba vacío (nada más se toca). Si no, se crea con fuente «p01v3-catalogo» y la
 *   primera URL como referencia, inactivo (activo = algún módulo lo usa, como todo el catálogo).
 * - revertir() borra solo los creados por esta carga que nada usa (órdenes, compatibilidades, equipos a la venta).
 *
 * Solo usa consultas directas (se llama desde la migración).
 */
final class CatalogoEquipos
{
    public const FUENTE = 'p01v3-catalogo';

    public const RUTA = 'data/p01v3/catalogo-equipos.json';

    /** @return array{marcas: int, creados: int, completados: int, sin_cambios: int} */
    public static function cargar(?string $ruta = null, ?ConnectionInterface $db = null): array
    {
        $db ??= DB::connection();
        $ruta ??= database_path(self::RUTA);
        $totales = ['marcas' => 0, 'creados' => 0, 'completados' => 0, 'sin_cambios' => 0];
        if (! is_file($ruta)) {
            return $totales;
        }
        $datos = json_decode((string) file_get_contents($ruta), true);
        if (! is_array($datos) || ! is_array($datos['categorias'] ?? null)) {
            return $totales;
        }

        // Marcas existentes por nombre normalizado (sin distinguir mayúsculas).
        $marcas = [];
        foreach ($db->table('marcas')->get(['id', 'nombre']) as $m) {
            $marcas[self::nombreMarca($m->nombre)] ??= (int) $m->id;
        }
        $ahora = now();

        foreach ($datos['categorias'] as $tipo => $grupos) {
            if (! is_string($tipo) || ! preg_match('/^[a-z_]{1,20}$/', $tipo) || ! is_array($grupos)) {
                continue;
            }
            foreach ($grupos as $g) {
                $nombre = self::nombreMarca((string) ($g['marca'] ?? ''));
                if ($nombre === '' || ! is_array($g['modelos'] ?? null)) {
                    continue;
                }
                if (! isset($marcas[$nombre])) {
                    $marcas[$nombre] = (int) $db->table('marcas')->insertGetId(['nombre' => mb_substr($nombre, 0, 100), 'created_at' => $ahora, 'updated_at' => $ahora]);
                    $totales['marcas']++;
                }
                $marcaId = $marcas[$nombre];
                $fuenteRef = collect($g['fuentes'] ?? [])->first(fn ($u) => is_string($u) && trim($u) !== '');
                $existentes = $db->table('dispositivos')->where('marca_id', $marcaId)->get(['id', 'modelo', 'clave', 'tipo_equipo']);
                $porClave = $existentes->filter(fn ($d) => $d->clave !== null)->keyBy('clave');
                $porModelo = $existentes->keyBy(fn ($d) => mb_strtolower($d->modelo));

                foreach ($g['modelos'] as $modelo) {
                    $modelo = Dispositivo::normalizarModelo((string) $modelo);
                    $clave = $modelo === '' ? '' : Dispositivo::claveDe($nombre, $modelo);
                    if ($clave === '' || mb_strlen($modelo) > 150) {
                        continue;
                    }
                    $actual = $porClave->get($clave) ?? $porModelo->get(mb_strtolower($modelo));
                    if ($actual !== null) {
                        if ($actual->tipo_equipo === null) {
                            $db->table('dispositivos')->where('id', $actual->id)->update(['tipo_equipo' => $tipo, 'updated_at' => $ahora]);
                            $actual->tipo_equipo = $tipo;
                            $totales['completados']++;
                        } else {
                            $totales['sin_cambios']++;
                        }

                        continue;
                    }
                    $id = $db->table('dispositivos')->insertGetId([
                        'marca_id' => $marcaId, 'modelo' => $modelo, 'clave' => $clave, 'activo' => false, 'tipo_equipo' => $tipo,
                        'fuente' => self::FUENTE, 'fuente_ref' => $fuenteRef !== null ? mb_substr(trim($fuenteRef), 0, 100) : null,
                        'created_at' => $ahora, 'updated_at' => $ahora,
                    ]);
                    $nuevo = (object) ['id' => $id, 'modelo' => $modelo, 'clave' => $clave, 'tipo_equipo' => $tipo];
                    $porClave->put($clave, $nuevo);
                    $porModelo->put(mb_strtolower($modelo), $nuevo);
                    $totales['creados']++;
                }
            }
        }

        return $totales;
    }

    /** Borra los dispositivos creados por la carga que nada usa. Devuelve cuántos borró. */
    public static function revertir(?ConnectionInterface $db = null): int
    {
        $db ??= DB::connection();
        $esquema = $db->getSchemaBuilder();
        $q = $db->table('dispositivos')->where('fuente', self::FUENTE);
        foreach (['ordenes_reparacion', 'articulo_dispositivo', 'equipos_venta'] as $tabla) {
            if ($esquema->hasTable($tabla) && $esquema->hasColumn($tabla, 'dispositivo_id')) {
                $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from($tabla)->whereColumn("{$tabla}.dispositivo_id", 'dispositivos.id'));
            }
        }
        $ids = $q->pluck('id')->all();
        foreach (array_chunk($ids, 500) as $parte) {
            $db->table('dispositivo_codigos')->whereIn('dispositivo_id', $parte)->delete();
            $db->table('dispositivos')->whereIn('id', $parte)->delete();
        }

        return count($ids);
    }

    private static function nombreMarca(string $nombre): string
    {
        return Normalizador::marcaDeInventario(Marca::normalizar($nombre));
    }
}
