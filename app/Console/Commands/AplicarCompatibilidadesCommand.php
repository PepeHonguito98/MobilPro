<?php

namespace App\Console\Commands;

use App\Models\ArticuloInventario;
use App\Models\Dispositivo;
use App\Models\Marca;
use App\Support\Catalogo\Normalizador;
use App\Support\Inventario\IntegridadInventario;
use App\Support\Inventario\SimulacionTerminada;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Aplica la propuesta revisada (CSV de inventario:proponer-compatibilidades).
 *
 * - Solo procesa filas con estado "auto".
 * - Busca cada modelo en el catálogo importado por su CLAVE normalizada
 *   ("A13" del inventario = "Galaxy A13" del catálogo, ambos "a13"), y si no
 *   existe lo crea (con su clave). Así no se duplican dispositivos del catálogo.
 * - La marca del inventario se traduce a la del catálogo (IPHONE → APPLE).
 * - Vincula las compatibilidades encontradas o creadas.
 * - Escribe únicamente con_marco, color y calidad en el artículo.
 * - NO toca modelo, descripción, precio, stock, mínimo ni en camino.
 * - NO vincula proveedores (proveedor_detectado es solo informativo).
 * - Todo en una transacción; si la huella de los datos originales cambia, se deshace.
 * - Es idempotente: ejecutarlo dos veces no duplica nada.
 */
#[Signature('inventario:aplicar-compatibilidades
    {archivo=migracion/propuesta-compatibilidades.csv : Ruta dentro de storage/app/private}
    {--dry-run : Simula todo y deshace los cambios al final}')]
#[Description('Aplica la propuesta revisada de compatibilidades, marco, color y calidad')]
class AplicarCompatibilidadesCommand extends Command
{
    public function handle(): int
    {
        // 1) Leer el CSV revisado y tomar la huella de los datos originales.
        $archivo = $this->argument('archivo');
        if (! Storage::exists($archivo)) {
            $this->error("No existe el archivo: {$archivo}");

            return self::FAILURE;
        }

        $filas = $this->leerCsv(Storage::path($archivo));
        $antes = IntegridadInventario::huella();
        $resumen = ['aplicados' => 0, 'pendientes' => 0, 'vinculos' => 0, 'dispositivos_nuevos' => 0, 'activados' => 0, 'errores' => []];

        // 2) Todo dentro de una transacción: si algo falla (o es --dry-run) no queda nada a medias.
        try {
            DB::transaction(function () use ($filas, $antes, &$resumen) {
                foreach ($filas as $n => $fila) {
                    if (($fila['estado'] ?? '') !== 'auto') {
                        $resumen['pendientes']++;

                        continue;
                    }

                    $articulo = ArticuloInventario::find((int) $fila['articulo_id']);
                    if (! $articulo) {
                        $resumen['errores'][] = "Fila {$n}: no existe el artículo {$fila['articulo_id']}";

                        continue;
                    }

                    $calidad = trim($fila['calidad'] ?? '') ?: null;
                    if ($calidad !== null && ! in_array($calidad, ArticuloInventario::CALIDADES, true)) {
                        $resumen['errores'][] = "Fila {$n}: calidad no admitida '{$calidad}'";

                        continue;
                    }

                    // Propuesta REVISADA (inventario:revisar-compatibilidades): trae los ids exactos
                    // del catálogo, cada uno en su marca real. Se usan tal cual y NUNCA se crean
                    // dispositivos; si algún id no existe, la fila se rechaza.
                    if (array_key_exists('dispositivo_ids', $fila)) {
                        $ids = array_values(array_unique(array_filter(array_map('intval', explode('|', $fila['dispositivo_ids'])))));
                        if ($ids === [] || Dispositivo::whereIn('id', $ids)->count() !== count($ids)) {
                            $resumen['errores'][] = "Fila {$n}: artículo {$articulo->id} sin dispositivos válidos del catálogo";

                            continue;
                        }
                        $modelos = [];
                    } else {
                        $modelos = array_values(array_filter(array_map('trim', explode('|', $fila['dispositivos_propuestos'] ?? ''))));
                        if ($modelos === []) {
                            $resumen['errores'][] = "Fila {$n}: artículo {$articulo->id} sin dispositivos";

                            continue;
                        }
                        $ids = [];
                    }

                    // Propuesta ORIGINAL: la marca del dispositivo es la del artículo (no la del CSV),
                    // expresada como en el catálogo: IPHONE → APPLE, el resto igual.
                    $marca = Marca::obtenerOCrear(Normalizador::marcaDeInventario($articulo->marca));
                    foreach ($modelos as $modelo) {
                        // Primero el mismo modelo del catálogo (misma clave), después por nombre exacto.
                        $clave = Dispositivo::claveDe($marca->nombre, $modelo);
                        $dispositivo = Dispositivo::deMarcaYClave($marca->id, $clave)
                            ?? Dispositivo::deMarcaYModelo($marca->id, $modelo);
                        if (! $dispositivo) {
                            $dispositivo = Dispositivo::create([
                                'marca_id' => $marca->id,
                                'modelo' => Dispositivo::normalizarModelo($modelo),
                                'clave' => $clave,
                            ]);
                            $resumen['dispositivos_nuevos']++;
                        }
                        $ids[] = $dispositivo->id;
                    }

                    $cambios = $articulo->dispositivos()->syncWithoutDetaching($ids);
                    $resumen['vinculos'] += count($cambios['attached']);
                    // Activo = usado por algún módulo.
                    $resumen['activados'] += Dispositivo::sincronizarActivos($ids)['activados'];

                    // Solo las tres columnas nuevas.
                    DB::table('articulos_inventario')->where('id', $articulo->id)->update([
                        'con_marco' => in_array(mb_strtolower(trim($fila['con_marco'] ?? '')), ['si', 'sí', '1', 'true'], true),
                        'color' => ArticuloInventario::normalizarColor($fila['color'] ?? null),
                        'calidad' => $calidad,
                    ]);

                    $resumen['aplicados']++;
                }

                // 3) Control final: los datos originales de los artículos no pueden haber cambiado.
                $despues = IntegridadInventario::huella();
                if ($antes !== $despues) {
                    throw new RuntimeException('La huella de los datos originales cambió. Se deshacen todos los cambios.');
                }

                if ($this->option('dry-run')) {
                    throw new SimulacionTerminada;
                }
            });
        } catch (SimulacionTerminada) {
            $this->warn('SIMULACIÓN (--dry-run): no se guardó ningún cambio.');
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Concepto', 'Cantidad'], [
            ['Artículos aplicados', $resumen['aplicados']],
            ['Filas pendientes (no aplicadas)', $resumen['pendientes']],
            ['Dispositivos inactivos activados', $resumen['activados']],
            ['Dispositivos creados', $resumen['dispositivos_nuevos']],
            ['Compatibilidades nuevas', $resumen['vinculos']],
            ['Errores', count($resumen['errores'])],
        ]);
        foreach ($resumen['errores'] as $error) {
            $this->line("  - {$error}");
        }
        $this->info("Artículos en inventario: {$antes['total']} (datos originales sin cambios).");

        return $resumen['errores'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Lee el CSV de la propuesta (tal como lo deja Excel) y devuelve las filas
     * indexadas por número de línea, para poder citar la línea en los errores.
     *
     * @return list<array<string, string>>
     */
    private function leerCsv(string $ruta): array
    {
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($ruta));
        $lineas = fopen('php://temp', 'w+');
        fwrite($lineas, $contenido);
        rewind($lineas);

        // Excel en español guarda con ";"; se acepta también ",".
        $primera = fgets($lineas);
        $separador = substr_count($primera, ';') >= substr_count($primera, ',') ? ';' : ',';
        rewind($lineas);

        $encabezado = array_map('trim', fgetcsv($lineas, null, $separador));
        $filas = [];
        $numero = 1;
        while (($datos = fgetcsv($lineas, null, $separador)) !== false) {
            $numero++;
            if ($datos === [null]) {
                continue;
            }
            $filas[$numero] = array_combine($encabezado, array_pad($datos, count($encabezado), ''));
        }
        fclose($lineas);

        return $filas;
    }
}
