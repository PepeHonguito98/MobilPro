<?php

namespace App\Console\Commands;

use App\Support\Catalogo\Csv;
use App\Support\Catalogo\VerificadorRespaldo;
use App\Support\Equipos\ImportadorEquipos;
use App\Support\Inventario\IntegridadInventario;
use App\Support\Inventario\SimulacionTerminada;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Carga inicial del inventario comercial de equipos desde la lista del propietario.
 *
 *   php artisan equipos:importar --dry-run
 *   php artisan equipos:importar --confirmar --respaldo=RUTA.dump
 *
 * El archivo va en storage/app/private/equipos/lista-propietario.csv (o --archivo=).
 * Reglas en App\Support\Equipos\ImportadorEquipos. No crea modelos ni marcas: los
 * modelos que no están en el catálogo quedan en "modelos-a-crear.csv" para aprobar.
 * Nunca toca módulos, compatibilidades, dispositivos ni códigos (lo audita).
 *
 * Reportes en storage/app/private/equipos/carga-inicial/ (o .../simulacion/ con --dry-run).
 */
#[Signature('equipos:importar
    {--dry-run : Simula y genera los reportes sin guardar nada}
    {--confirmar : Guarda los equipos}
    {--respaldo= : Archivo pg_dump (-Fc) hecho justo antes}
    {--archivo=equipos/lista-propietario.csv : CSV en storage/app/private}
    {--resoluciones=database/data/etapa-10/resolucion-modelos.csv : Resolución revisada de modelos (opcional)}')]
#[Description('Carga inicial de equipos para la venta desde la lista del propietario (stock sin cargar)')]
class ImportarEquiposCommand extends Command
{
    public function handle(ImportadorEquipos $importador, VerificadorRespaldo $verificador): int
    {
        $simular = (bool) $this->option('dry-run');
        if (! $simular) {
            if (! $this->option('confirmar')) {
                $this->error('Usá --dry-run para simular, o --confirmar --respaldo=RUTA para guardar.');

                return self::FAILURE;
            }
            if (($problemas = $verificador->verificar($this->option('respaldo'))) !== []) {
                foreach ($problemas as $p) {
                    $this->error($p);
                }

                return self::FAILURE;
            }
        }

        $archivo = (string) $this->option('archivo');
        if (! Storage::exists($archivo)) {
            $this->error("No está la lista: storage/app/private/{$archivo}. Columnas: ".implode(';', ImportadorEquipos::COLUMNAS));

            return self::FAILURE;
        }

        $filas = Csv::leer($archivo);
        $antes = $this->huella();
        try {
            $plan = $importador->planificar($filas, $this->resoluciones());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $ids = [];

        try {
            DB::transaction(function () use ($importador, $plan, $archivo, $antes, $simular, &$ids) {
                $ids = $importador->aplicar($plan, 'lista-propietario:'.basename($archivo));
                if ($this->huella() !== $antes) {
                    throw new \RuntimeException('Auditoría: cambiaron módulos, compatibilidades, dispositivos o códigos. Se deshizo todo.');
                }
                if ($simular) {
                    throw new SimulacionTerminada;
                }
            });
        } catch (SimulacionTerminada) {
            // Simulación: la transacción se deshizo.
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $carpeta = 'equipos/carga-inicial'.($simular ? '/simulacion' : '');
        $this->reportes($carpeta, $plan, $simular ? [] : $ids, count($filas));

        $this->table(['Resultado', 'Cantidad'], [
            ['Filas de la lista', count($filas)],
            [$simular ? 'Equipos a crear' : 'Equipos creados', count($plan['crear'])],
            ['…de ellos, a revisar', collect($plan['crear'])->where('requiere_revision', true)->count()],
            ['Ya existían (no se repiten)', count($plan['existentes'])],
            ['Repetidos en la lista (unificados)', count($plan['duplicados'])],
            ['Modelos a crear (no cargados)', count($plan['modelos_a_crear'])],
            ['Filas con errores', count($plan['errores'])],
        ]);
        $this->info(($simular ? 'Simulación: no se guardó nada. ' : '')."Reportes en storage/app/private/{$carpeta}/");

        return self::SUCCESS;
    }

    /** Resolución de modelos (CSV ";" con encabezado), si el archivo existe. */
    private function resoluciones(): array
    {
        $ruta = base_path((string) $this->option('resoluciones'));
        if (! is_file($ruta)) {
            return [];
        }
        $lineas = preg_split('/\R/', preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($ruta)));
        $columnas = str_getcsv(array_shift($lineas), ';', '"', '');

        return collect($lineas)->filter(fn ($l) => trim($l) !== '')
            ->map(fn ($l) => array_combine($columnas, str_getcsv($l, ';', '"', '')))->values()->all();
    }

    /** Módulos, compatibilidades, dispositivos y códigos: no deben cambiar. */
    private function huella(): string
    {
        return hash('sha256', implode('|', [
            json_encode(IntegridadInventario::huella()),
            DB::table('articulo_dispositivo')->orderBy('articulo_inventario_id')->orderBy('dispositivo_id')
                ->get(['articulo_inventario_id', 'dispositivo_id', 'principal'])->toJson(),
            DB::table('dispositivos')->orderBy('id')->get(['id', 'marca_id', 'modelo', 'clave', 'anio_lanzamiento', 'activo'])->toJson(),
            DB::table('dispositivo_codigos')->orderBy('id')->get(['id', 'dispositivo_id', 'codigo'])->toJson(),
            DB::table('marcas')->orderBy('id')->get(['id', 'nombre'])->toJson(),
        ]));
    }

    private function reportes(string $carpeta, array $plan, array $ids, int $filas): void
    {
        $variante = fn ($r) => ImportadorEquipos::textoVariante($r);
        Csv::escribir("{$carpeta}/equipos.csv",
            ['linea', 'equipo_id', 'marca', 'modelo_catalogo', 'dispositivo_id', 'regla', 'texto_lista', 'variante', 'precio_lista', 'precio_venta', 'stock', 'bateria', 'accesorios', 'observaciones', 'a_revisar', 'motivo'],
            collect($plan['crear'])->values()->map(fn ($r, $i) => [$r['linea'], $ids[$i] ?? '', $r['marca'], $r['modelo'], $r['dispositivo_id'], $r['regla'],
                $r['texto_lista'], $variante($r), $r['precio_lista'], $r['precio_venta'] ?? 'A definir', 'sin cargar',
                $r['bateria_porcentaje'] === null ? '' : "{$r['bateria_porcentaje']} %", $r['accesorios'] ?? '', $r['observaciones'] ?? '',
                $r['requiere_revision'] ? 'sí' : 'no', $r['motivo_revision'] ?? '']));
        Csv::escribir("{$carpeta}/modelos-a-crear.csv", ['linea', 'marca', 'modelo_lista', 'precio', 'accion', 'propuesta', 'candidatos', 'justificacion'],
            array_map(fn ($r) => [$r['linea'], $r['marca'], $r['modelo'], $r['precio'], $r['accion'], $r['propuesta'], $r['candidatos'], $r['motivo']], $plan['modelos_a_crear']));
        Csv::escribir("{$carpeta}/duplicados.csv", ['linea', 'igual_a_linea', 'marca', 'modelo', 'variante', 'precio', 'precio_primero', 'mismo_precio'],
            array_map(fn ($r) => array_values($r), $plan['duplicados']));
        Csv::escribir("{$carpeta}/errores.csv", ['linea', 'motivo', 'fila'], array_map(fn ($r) => array_values($r), $plan['errores']));
        Csv::escribir("{$carpeta}/ya-existian.csv", ['linea', 'equipo_id', 'marca', 'modelo', 'variante'],
            array_map(fn ($r) => [$r['linea'], $r['equipo_id'], $r['marca'], $r['modelo'], $variante($r)], $plan['existentes']));

        Storage::put("{$carpeta}/informe.md", implode("\n", [
            '# Carga inicial de equipos para la venta',
            '',
            '- Fecha: '.now()->format('d/m/Y H:i'),
            "- Filas de la lista: {$filas}",
            '- Equipos '.($ids === [] ? 'a crear' : 'creados').': '.count($plan['crear']).' (stock y mínimo sin cargar)',
            '- A revisar: '.collect($plan['crear'])->where('requiere_revision', true)->count(),
            '- Ya existían: '.count($plan['existentes']),
            '- Repetidos unificados: '.count($plan['duplicados']),
            '- Modelos a crear (no cargados): '.count($plan['modelos_a_crear']),
            '- Errores: '.count($plan['errores']),
            '',
        ]));
    }
}
