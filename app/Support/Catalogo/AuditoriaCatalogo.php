<?php

namespace App\Support\Catalogo;

use App\Support\Inventario\IntegridadInventario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Foto" de los datos que una actualización del catálogo NO debe tocar.
 *
 * Se toma antes y después de escribir; si algo difiere, la operación se revierte.
 * Cada tabla se resume en cantidad de filas + SHA-256 de su contenido ordenado por id.
 *
 * Incluye:
 * - artículos (huella de IntegridadInventario: precio, stock, descripción, etc.);
 * - compatibilidades (articulo_dispositivo) y proveedores (proveedores, articulo_proveedor);
 * - códigos técnicos (dispositivo_codigos, todas sus columnas);
 * - dispositivos SIN las columnas de año (marca, modelo, clave, fuente, activo…),
 *   o sea: lo único que puede cambiar en un dispositivo es su año;
 * - marcas;
 * - duplicados: modelos repetidos por marca (nombre o clave), que deben ser 0.
 */
class AuditoriaCatalogo
{
    /** Columnas de año: son las únicas que catalogo:anios puede modificar. */
    public const COLUMNAS_ANIO = ['anio_lanzamiento', 'anio_fuente', 'anio_verificado_at'];

    /**
     * @param  list<string>  $columnasLibres  columnas de `dispositivos` que la operación SÍ puede cambiar
     *                                        (catalogo:anios → las de año; inventario:sincronizar-activos → activo).
     * @return array<string, mixed>
     */
    public static function instantanea(array $columnasLibres = self::COLUMNAS_ANIO): array
    {
        $huella = IntegridadInventario::huella();

        $columnasDispositivo = array_values(array_diff(Schema::getColumnListing('dispositivos'), $columnasLibres));
        sort($columnasDispositivo);

        return [
            'articulos' => $huella,
            'articulo_dispositivo' => self::tabla('articulo_dispositivo', ['articulo_inventario_id', 'dispositivo_id'], ['articulo_inventario_id', 'dispositivo_id']),
            'proveedores' => self::tabla('proveedores', ['*'], ['id']),
            'articulo_proveedor' => self::tabla('articulo_proveedor', ['*'], ['id']),
            'dispositivo_codigos' => self::tabla('dispositivo_codigos', ['*'], ['id']),
            'dispositivos' => self::tabla('dispositivos', $columnasDispositivo, ['id']),
            'marcas' => self::tabla('marcas', ['*'], ['id']),
            'duplicados' => self::duplicados(),
        ];
    }

    /**
     * Compara dos instantáneas y devuelve las diferencias (vacío = todo igual).
     *
     * @return list<string>
     */
    public static function diferencias(array $antes, array $despues): array
    {
        $diferencias = [];
        foreach ($antes as $clave => $valor) {
            if (($despues[$clave] ?? null) !== $valor) {
                $diferencias[] = "cambió {$clave}: ".json_encode($valor).' → '.json_encode($despues[$clave] ?? null);
            }
        }

        return $diferencias;
    }

    /** @return array{filas: int, sha256: string} */
    private static function tabla(string $tabla, array $columnas, array $orden): array
    {
        $contexto = hash_init('sha256');
        $filas = 0;

        $consulta = DB::table($tabla)->select($columnas);
        foreach ($orden as $columna) {
            $consulta->orderBy($columna);
        }

        // cursor(): recorre de a una fila sin cargar toda la tabla en memoria.
        foreach ($consulta->cursor() as $fila) {
            $fila = (array) $fila;
            ksort($fila);
            hash_update($contexto, json_encode(array_map(fn ($v) => $v === null ? null : (string) $v, $fila))."\n");
            $filas++;
        }

        return ['filas' => $filas, 'sha256' => hash_final($contexto)];
    }

    /** @return array{por_nombre: int, por_clave: int} grupos de dispositivos repetidos en la misma marca */
    public static function duplicados(): array
    {
        return [
            'por_nombre' => DB::table('dispositivos')
                ->selectRaw('marca_id, LOWER(modelo) AS m')->groupBy('marca_id', DB::raw('LOWER(modelo)'))
                ->havingRaw('COUNT(*) > 1')->get()->count(),
            'por_clave' => DB::table('dispositivos')->whereNotNull('clave')
                ->select('marca_id', 'clave')->groupBy('marca_id', 'clave')
                ->havingRaw('COUNT(*) > 1')->get()->count(),
        ];
    }
}
